<?php

use App\Enums\CustomerTierEnum;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\CommissionLedger;
use App\Models\Customer;
use App\Models\LoyaltyConfig;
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

uses(RefreshDatabase::class);

/**
 * Task 285 — the super admin and the branch manager edit an invoice that has a partial refund: the
 * refund's effect on points, spend and commission stays as it was.
 *
 * The invoice: 10 × 11.50 = 115 including VAT, its net 100 ⇒ 100 points.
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

    // A service invoice the employee creates as due and the branch manager then approves, so its
    // commission and points are written.
    $this->approvedServiceInvoice = function (?int $customerId): ServiceInvoice {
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
            'customer_id' => $customerId,
            'lines' => [['branch_service_id' => $service->id, 'qty' => 10, 'unit_price' => 11.5, 'discount_pct' => 0]],
        ])->assertRedirect();
        $invoice = ServiceInvoice::sole();
        $this->actingAs($this->admin)->patch(route('invoices.service.pay', payable($invoice)))->assertRedirect();

        return $invoice;
    };
});

function editRefunded(ProductInvoice|ServiceInvoice $invoice, float $unitPrice = 11.5, array $overrides = [])
{
    $isProduct = $invoice instanceof ProductInvoice;
    $line = $invoice->lines()->first();

    return test()->actingAs(test()->admin)->put(route($isProduct ? 'pos.product.update' : 'pos.service.update', $invoice), [
        'payment_method_id' => test()->cash,
        'customer_id' => $invoice->customer_id,
        'lines' => [[
            ...($isProduct ? ['product_id' => $line->product_id] : ['branch_service_id' => $line->branch_service_id]),
            'qty' => 10, 'unit_price' => $unitPrice, 'discount_pct' => 0,
        ]],
        ...$overrides,
    ]);
}

/** [points, spend] in the customer's account. */
function loyaltyOf(Customer $customer): array
{
    return [(int) account($customer)->points_balance, (float) account($customer)->cumulative_spend];
}

it('leaves everything as it was when a half-refunded invoice is saved unchanged', function (string $type) {
    if ($type === 'service') {
        // The service invoice alone in the customer's account: the zero limit exposes subtracting
        // the spend twice.
        $this->customer = Customer::factory()->create([
            'branch_id' => $this->branch->id, 'customer_type' => 'individual', 'agent_id' => null,
            'points_balance' => 0, 'cumulative_spend' => 0, 'tier' => CustomerTierEnum::None,
        ]);
        $this->invoice = ($this->approvedServiceInvoice)($this->customer->id);
    }

    $refund = ($this->makeRefund)($this->invoice->fresh(), 57.50);
    $commission = round((float) CommissionLedger::sum('amount'), 2);
    $stock = (float) $this->product->fresh()->current_stock;
    expect(loyaltyOf($this->customer))->toBe([50, 57.5]);

    // Twice: the second edit reverses what the first wrote.
    foreach ([1, 2] as $ignored) {
        editRefunded($this->invoice->fresh())->assertSessionHasNoErrors()->assertRedirect();

        expect(loyaltyOf($this->customer))->toBe([50, 57.5])
            ->and(round((float) CommissionLedger::sum('amount'), 2))->toBe($commission)
            ->and((float) $this->product->fresh()->current_stock)->toBe($stock);
    }

    // Doubling: 230 of which 57.50 was refunded ⇒ 200 points of which a quarter is withdrawn.
    editRefunded($this->invoice->fresh(), 23)->assertSessionHasNoErrors();
    expect(loyaltyOf($this->customer))->toBe([150, 172.5]);

    // And undoing the refund after the edit gives back the whole remainder.
    $this->delete(route('refunds.destroy', $refund), ['reason' => 'خطأ'])->assertSessionHasNoErrors();
    expect(loyaltyOf($this->customer))->toBe([200, 230.0]);
})->with(['product', 'service']);

it('claws the points back when the refund comes after an edit', function () {
    editRefunded($this->invoice)->assertSessionHasNoErrors();
    ($this->makeRefund)($this->invoice->fresh(), 57.50);

    expect(loyaltyOf($this->customer))->toBe([50, 57.5]);
});

it('keeps the redeemed points right through a partial refund and an edit', function () {
    account($this->customer)->update(['points_balance' => 1000]);
    LoyaltyConfig::query()->update(['redemption_rate' => 100, 'min_redemption_points' => 100]);
    editRefunded($this->invoice, 11.5, ['redeem_points' => 200])->assertSessionHasNoErrors();
    $total = (float) $this->invoice->fresh()->total_amount;
    expect($this->invoice->fresh()->points_redeemed)->toBe(200);

    ($this->makeRefund)($this->invoice->fresh(), round($total / 2, 2));
    $after = loyaltyOf($this->customer);

    editRefunded($this->invoice->fresh(), 11.5, ['redeem_points' => 200])->assertSessionHasNoErrors();
    expect(loyaltyOf($this->customer))->toBe($after);

    // Without redemption: the two hundred come back whole, once, and only the refund's share of the
    // earned points remains.
    editRefunded($this->invoice->fresh())->assertSessionHasNoErrors();
    $fraction = round($total / 2, 2) / 115;
    // 1000 is a manually corrected balance that includes the invoice's hundred points.
    expect(loyaltyOf($this->customer)[0])->toBe(900 + 100 - (int) floor(100 * $fraction));
});

it('takes nothing from a customer the edit put in place of a refunded one', function () {
    ($this->makeRefund)($this->invoice, 57.50);
    $corporate = Customer::factory()->create(['branch_id' => $this->branch->id, 'customer_type' => 'corporate', 'agent_id' => null, 'points_balance' => 0, 'cumulative_spend' => 500]);

    editRefunded($this->invoice->fresh(), 11.5, ['customer_id' => $corporate->id])->assertSessionHasNoErrors();

    expect(loyaltyOf($this->customer))->toBe([0, 0.0])
        ->and((float) account($corporate)->cumulative_spend)->toBe(500.0);
});

it('refuses a total that does not exceed what was refunded', function () {
    ($this->makeRefund)($this->invoice, 57.50);

    editRefunded($this->invoice->fresh(), 5.75)->assertSessionHasErrors('lines');

    expect((float) $this->invoice->fresh()->total_amount)->toBe(115.0)
        ->and(loyaltyOf($this->customer))->toBe([50, 57.5]);
});

it('refuses an invoice whose refund put the stock back', function () {
    ($this->makeRefund)($this->invoice, 57.50, true);
    $movements = StockMovement::count();

    editRefunded($this->invoice->fresh(), 23)->assertSessionHasErrors('lines');

    expect(StockMovement::count())->toBe($movements)
        ->and((float) $this->invoice->fresh()->total_amount)->toBe(115.0);
});

it('opens to the admins only, and never on a fully returned invoice', function () {
    $service = ($this->approvedServiceInvoice)(null);
    ($this->makeRefund)($service->fresh(), 57.50);
    ($this->makeRefund)($this->invoice, 57.50);

    $this->actingAs($this->admin)->get(route('invoices.index'))
        ->assertInertia(fn ($page) => $page->where('items.data.0.canEdit', true)->where('items.data.1.canEdit', true));
    $this->get(route('pos.product.edit', $this->invoice))->assertOk();
    $this->get(route('pos.service.edit', $service))->assertOk();

    $this->actingAs($this->accountant)->get(route('pos.product.edit', $this->invoice))->assertForbidden();
    $this->actingAs($this->employee)->get(route('pos.service.edit', $service))->assertForbidden();

    ($this->makeRefund)($this->invoice->fresh(), 57.50);
    $this->actingAs($this->admin)->get(route('pos.product.edit', $this->invoice))->assertForbidden();
});
