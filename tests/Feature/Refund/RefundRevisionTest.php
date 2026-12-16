<?php

use App\Enums\CustomerTierEnum;
use App\Enums\InvoiceStatusEnum;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\CommissionLedger;
use App\Models\Customer;
use App\Models\LoyaltyConfig;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductInvoice;
use App\Models\ProductUnit;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\ServiceTemplate;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

/**
 * عاجل (16/12/2026) — مدير النظام ومدير الفرع يعدّلان مرتجعاً أو يتراجعان عنه،
 * فتتبعه الحالة والمخزون والنقاط والعمولة، ويُكتب في سجلّ العمليات بسببه.
 *
 * الفاتورة: 10 × 11.50 = 115 شاملة الضريبة، صافيها 100 ⇒ 100 نقطة.
 */
beforeEach(function () {
    $this->withoutVite();
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);
    LoyaltyConfig::factory()->create(['branch_id' => $this->branch->id, 'earning_rate' => 1]);

    $this->accountant = User::factory()->create(['branch_id' => $this->branch->id]);
    $this->accountant->addRole(Roles::ACCOUNTANT->value);
    $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
    $this->employee->addRole(Roles::EMPLOYEE->value);
    $this->admin = User::factory()->create();
    $this->admin->addRole(Roles::BRANCH_ADMIN->value);
    $this->branch->update(['owner_id' => $this->admin->id]);

    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id,
        'category_id' => ProductCategory::factory()->create()->id,
        'unit_id' => ProductUnit::factory()->create()->id,
        'selling_price' => 10.00,
        'cost_price' => 6.00,
        'current_stock' => 0,
    ]);
    StockMovement::factory()->create([
        'product_id' => $this->product->id,
        'branch_id' => $this->branch->id,
        'type' => 'opening_stock',
        'qty' => 500,
        'created_by' => $this->accountant->id,
    ]);

    $this->customer = Customer::factory()->create([
        'branch_id' => $this->branch->id,
        'customer_type' => 'individual',
        'agent_id' => null,
        'points_balance' => 0,
        'cumulative_spend' => 0,
        'tier' => CustomerTierEnum::None,
    ]);

    $this->cash = paymentMethodId();

    $this->actingAs($this->accountant)->post(route('pos.product.store'), [
        'payment_method_id' => $this->cash,
        'status' => 'paid',
        'customer_id' => $this->customer->id,
        'lines' => [['product_id' => $this->product->id, 'qty' => 10, 'unit_price' => 11.5, 'discount_pct' => 0]],
    ])->assertRedirect();
    $this->invoice = ProductInvoice::sole();

    $this->makeRefund = function (ProductInvoice|ServiceInvoice $invoice, float $amount, bool $reverseStock = false): Refund {
        $this->actingAs($this->admin)->post(route('refunds.store'), [
            'source_type' => $invoice instanceof ProductInvoice ? 'product' : 'service',
            'invoice_id' => $invoice->id,
            'payment_method_id' => $this->cash,
            'amount' => $amount,
            'reverse_stock' => $reverseStock,
            'reason' => 'مرتجع',
        ])->assertSessionHasNoErrors();

        return Refund::latest('id')->firstOrFail();
    };
});

it('undoes a full refund: invoice paid again, stock re-drawn, points and spend back, one log row with the reason', function () {
    $refund = ($this->makeRefund)($this->invoice, 115.00, true);

    expect($this->invoice->fresh()->status)->toBe(InvoiceStatusEnum::RETURNED)
        ->and((float) $this->product->fresh()->current_stock)->toBe(500.0)
        ->and(account($this->customer)->points_balance)->toBe(0);

    $this->actingAs($this->admin)
        ->delete(route('refunds.destroy', $refund), ['reason' => 'سُجّل بالخطأ'])
        ->assertSessionHasNoErrors();

    expect(Refund::withTrashed()->find($refund->id)->trashed())->toBeTrue()
        ->and($this->invoice->fresh()->status)->toBe(InvoiceStatusEnum::PAID)
        ->and((float) $this->product->fresh()->current_stock)->toBe(490.0)
        ->and(account($this->customer)->points_balance)->toBe(100)
        ->and((float) account($this->customer)->cumulative_spend)->toBe(115.00);

    $log = Activity::where('description', 'refund undone')->sole();
    expect($log->causer_id)->toBe($this->admin->id)
        ->and($log->subject_id)->toBe($this->invoice->id)
        ->and($log->properties['reason'])->toBe('سُجّل بالخطأ')
        ->and((float) $log->properties['old']['amount'])->toBe(115.0)
        ->and($log->properties['attributes']['amount'])->toBeNull()
        ->and($log->properties['old']['status'])->toBe('returned')
        ->and($log->properties['attributes']['status'])->toBe('paid');

    // لا صفوف مكرّرة من التسجيل التلقائي بلا سبب.
    expect(Activity::where('subject_type', Refund::class)->where('description', 'deleted')->exists())->toBeFalse();

    // مرتجعٌ جديد بعد التراجع يسحب نصيبه كاملاً — صفوف التراجع لا تُقرأ سحباً سابقاً.
    ($this->makeRefund)($this->invoice, 57.50);
    expect(account($this->customer)->points_balance)->toBe(50);
});

it('edits the amount both ways and the method: the invoice, points and spend follow', function () {
    $network = PaymentMethod::factory()->create(['name' => 'شبكة'])->id;
    $refund = ($this->makeRefund)($this->invoice, 115.00);

    $this->actingAs($this->admin)->patch(route('refunds.update', $refund), [
        'amount' => 57.50,
        'payment_method_id' => $network,
        'reason' => 'المرتجع الصحيح نصف الفاتورة',
    ])->assertSessionHasNoErrors();

    expect((float) $refund->fresh()->amount)->toBe(57.5)
        ->and($refund->fresh()->payment_method_id)->toBe($network)
        ->and($this->invoice->fresh()->status)->toBe(InvoiceStatusEnum::PAID)
        ->and(account($this->customer)->points_balance)->toBe(50)
        ->and((float) account($this->customer)->cumulative_spend)->toBe(57.50);

    $log = Activity::where('description', 'refund updated')->sole();
    expect($log->properties['old']['payment_method_id'])->toBe($this->cash)
        ->and($log->properties['attributes']['payment_method_id'])->toBe($network)
        ->and($log->properties['reason'])->toBe('المرتجع الصحيح نصف الفاتورة');

    // ثم زيادةً إلى كامل المحصَّل: مرتجعة من جديد، والنقاط تُسحب.
    $this->actingAs($this->admin)->patch(route('refunds.update', $refund), [
        'amount' => 115.00,
        'payment_method_id' => $network,
        'reason' => 'العميل أعاد الباقي',
    ])->assertSessionHasNoErrors();

    expect($this->invoice->fresh()->status)->toBe(InvoiceStatusEnum::RETURNED)
        ->and(account($this->customer)->points_balance)->toBe(0)
        ->and((float) account($this->customer)->cumulative_spend)->toBe(0.00);
});

it('refuses an amount above what was collected', function () {
    $first = ($this->makeRefund)($this->invoice, 50.00);
    ($this->makeRefund)($this->invoice, 20.00);

    $this->actingAs($this->admin)->patch(route('refunds.update', $first), [
        'amount' => 100.00,
        'payment_method_id' => $this->cash,
        'reason' => 'تجاوز',
    ])->assertSessionHasErrors('amount');

    expect((float) $first->fresh()->amount)->toBe(50.0);
});

it('is for the super admin and the branch admin only', function () {
    $refund = ($this->makeRefund)($this->invoice, 50.00);

    $this->actingAs($this->accountant)
        ->patch(route('refunds.update', $refund), ['amount' => 40, 'payment_method_id' => $this->cash, 'reason' => 'x'])
        ->assertForbidden();
    $this->actingAs($this->accountant)
        ->delete(route('refunds.destroy', $refund), ['reason' => 'x'])
        ->assertForbidden();

    expect(Refund::find($refund->id))->not->toBeNull();
});

it('brings the employee commission back with the refund', function () {
    $template = ServiceTemplate::factory()->create();
    BranchService::create([
        'branch_id' => $this->branch->id,
        'service_template_id' => $template->id,
        'base_commission_pct' => 10,
        'max_discount_pct' => 20,
        'is_active' => true,
    ]);
    $service = BranchService::where('service_template_id', $template->id)->firstOrFail();
    UserService::create(['user_id' => $this->employee->id, 'branch_service_id' => $service->id, 'commission_override_pct' => 10]);

    $this->actingAs($this->employee)->post(route('pos.service.store'), [
        'status' => 'due',
        'payment_method_id' => $this->cash,
        'lines' => [['branch_service_id' => $service->id, 'qty' => 10, 'unit_price' => 11.5, 'discount_pct' => 0]],
    ])->assertRedirect();
    $invoice = ServiceInvoice::sole();
    $this->actingAs($this->admin)->patch(route('invoices.service.pay', payable($invoice)))->assertRedirect();

    $full = round((float) CommissionLedger::sum('amount'), 2);
    expect($full)->toBeGreaterThan(0.0);

    $refund = ($this->makeRefund)($invoice->fresh(), 115.00);
    expect(round((float) CommissionLedger::sum('amount'), 2))->toBe(0.0);

    $this->actingAs($this->admin)->patch(route('refunds.update', $refund), [
        'amount' => 57.50,
        'payment_method_id' => $this->cash,
        'reason' => 'نصف',
    ])->assertSessionHasNoErrors();
    expect(round((float) CommissionLedger::sum('amount'), 2))->toBe(round($full / 2, 2));

    $this->actingAs($this->admin)->delete(route('refunds.destroy', $refund), ['reason' => 'خطأ'])->assertSessionHasNoErrors();
    expect(round((float) CommissionLedger::sum('amount'), 2))->toBe($full)
        ->and($invoice->fresh()->status)->toBe(InvoiceStatusEnum::PAID);
});

it('undoes an approved employee return of a service invoice', function () {
    $template = ServiceTemplate::factory()->create();
    BranchService::create([
        'branch_id' => $this->branch->id,
        'service_template_id' => $template->id,
        'base_commission_pct' => 10,
        'max_discount_pct' => 20,
        'is_active' => true,
    ]);
    $service = BranchService::where('service_template_id', $template->id)->firstOrFail();
    UserService::create(['user_id' => $this->employee->id, 'branch_service_id' => $service->id, 'commission_override_pct' => 10]);

    $this->actingAs($this->employee)->post(route('pos.service.store'), [
        'status' => 'due',
        'payment_method_id' => $this->cash,
        'customer_id' => $this->customer->id,
        'lines' => [['branch_service_id' => $service->id, 'qty' => 10, 'unit_price' => 11.5, 'discount_pct' => 0]],
    ])->assertRedirect();
    $invoice = ServiceInvoice::sole();
    $this->actingAs($this->admin)->patch(route('invoices.service.pay', payable($invoice)))->assertRedirect();
    $full = round((float) CommissionLedger::sum('amount'), 2);
    $points = account($this->customer)->points_balance;

    returnServiceInvoice($invoice, ['reason' => 'العميل ألغى الطلب']);
    expect($invoice->fresh()->status)->toBe(InvoiceStatusEnum::RETURNED);

    $refund = Refund::where('invoice_type', ServiceInvoice::class)->sole();
    $this->actingAs($this->admin)->delete(route('refunds.destroy', $refund), ['reason' => 'الاسترجاع بالخطأ'])->assertSessionHasNoErrors();

    expect($invoice->fresh()->status)->toBe(InvoiceStatusEnum::PAID)
        ->and($invoice->fresh()->return_reason)->toBeNull()
        ->and(round((float) CommissionLedger::sum('amount'), 2))->toBe($full)
        ->and(account($this->customer)->points_balance)->toBe($points);
});
