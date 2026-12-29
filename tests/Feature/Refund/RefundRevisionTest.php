<?php

use App\Actions\Incentive\RecalculateIncentivePlanAction;
use App\Actions\Report\ExcludeReturnedCommission;
use App\Actions\ServiceInvoice\MarkServiceInvoicePaidAction;
use App\Actions\System\BackupDatabaseAction;
use App\Enums\CustomerTierEnum;
use App\Enums\IncentivePlanStatusEnum;
use App\Enums\InvoiceStatusEnum;
use App\Enums\Roles;
use App\Http\Requests\Refund\StoreRefundRequest;
use App\Models\Agent;
use App\Models\AgentCommissionEntry;
use App\Models\AgentPayment;
use App\Models\BonusPayment;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\CommissionLedger;
use App\Models\CommissionPayment;
use App\Models\Customer;
use App\Models\IncentivePlan;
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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

/**
 * Urgent (16/12/2026) — the super admin and the branch manager edit a refund or undo it, so the
 * status, stock, points and commission follow it, and it is written in the operations log with its
 * reason.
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

    // No duplicate rows from automatic logging without a reason.
    expect(Activity::where('subject_type', Refund::class)->where('description', 'deleted')->exists())->toBeFalse();

    // A new refund after the undo withdraws its full share — the undo's rows are not read as an
    // earlier withdrawal.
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

    // Then an increase to everything collected: returned again, and the points are withdrawn.
    $this->actingAs($this->admin)->patch(route('refunds.update', $refund), [
        'amount' => 115.00,
        'payment_method_id' => $network,
        'reason' => 'العميل أعاد الباقي',
    ])->assertSessionHasNoErrors();

    expect($this->invoice->fresh()->status)->toBe(InvoiceStatusEnum::RETURNED)
        ->and(account($this->customer)->points_balance)->toBe(0)
        ->and((float) account($this->customer)->cumulative_spend)->toBe(0.00);
});

it('shows the transfer proof and the reason of an edit on the invoice page (task 301)', function () {
    Storage::fake('local');
    $refund = ($this->makeRefund)($this->invoice, 57.50);

    // The proof alone, on a method that does not require one.
    $this->actingAs($this->admin)->patch(route('refunds.update', $refund), [
        'amount' => 57.50,
        'payment_method_id' => $this->cash,
        'reason' => 'إرفاق إيصال التحويل',
        'receipts' => [UploadedFile::fake()->image('transfer.jpg')],
    ])->assertSessionHasNoErrors();

    $this->get(route('invoices.show', ['type' => 'product', 'id' => $this->invoice->id]))
        ->assertInertia(fn ($page) => $page
            ->count('invoice.refunds.0.receipts', 1)
            ->count('invoice.refunds.0.revisions', 1)
            ->where('invoice.refunds.0.revisions.0.reason', 'إرفاق إيصال التحويل')
            ->where('invoice.refunds.0.revisions.0.userName', $this->admin->name));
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
    $invoice = ($this->approvedServiceInvoice)(null);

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
    $invoice = ($this->approvedServiceInvoice)($this->customer->id);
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

/**
 * Task 283 — a service invoice of 115 from 25/11 with a commission of 10 for the employee and 10
 * for the agent, settled at sale or in two payments (25/11 and 2/12), with both ledgers written as
 * approval writes them.
 */
function novemberInvoice(bool $installments = false): ServiceInvoice
{
    test()->travelTo('2026-11-25 12:00:00');
    $invoice = ServiceInvoice::create([
        'invoice_number' => 'SINV-283', 'branch_id' => test()->branch->id, 'user_id' => test()->employee->id,
        'subtotal' => 115, 'vat_pct' => 15, 'vat_amount' => 15, 'total_amount' => 115, 'employee_commission' => 10,
        'status' => 'paid', 'paid_at' => $installments ? '2026-12-02 12:00:00' : now(),
    ]);
    $invoice->lines()->create([
        'service_name' => 'خدمة', 'qty' => 1, 'unit_price' => 115, 'discount_pct' => 0, 'subtotal' => 115,
        'commission_pct' => 10, 'commission_amount' => 10,
    ]);
    $invoice->invoiceAgents()->create([
        'agent_id' => Agent::factory()->create(['branch_id' => test()->branch->id])->id,
        'discount_mode' => 'rebate', 'discount_type' => 'percentage', 'rate' => 10, 'discount_amount' => 0, 'rebate_amount' => 10,
    ]);
    foreach ($installments ? ['2026-11-25 12:00:00', '2026-12-02 12:00:00'] : [] as $at) {
        $invoice->payments()->create([
            'branch_id' => $invoice->branch_id, 'payment_method_id' => test()->cash,
            'amount' => 57.5, 'paid_at' => $at, 'recorded_by' => test()->accountant->id,
        ]);
    }
    app(MarkServiceInvoicePaidAction::class)->syncCommissionLedger($invoice->fresh(), $invoice->paid_at);

    return $invoice->fresh();
}

/** Each day's sum in the two ledgers — they must match: [employee, agent]. */
function commissionByDay(): array
{
    $byDay = fn ($rows, string $column) => $rows->groupBy(fn ($e) => $e->earned_at->format('m-d'))
        ->map(fn ($g) => round((float) $g->sum($column), 2))->sortKeys()->all();

    return [$byDay(CommissionLedger::get(), 'amount'), $byDay(AgentCommissionEntry::get(), 'rebate_amount')];
}

it('dates the commission of a revised refund on the refund day, for the employee and the agent', function (bool $installments, array $collected) {
    $invoice = novemberInvoice($installments);
    expect(commissionByDay())->toBe([$collected, $collected]);

    $this->travelTo('2026-12-05 12:00:00');
    $refund = ($this->makeRefund)($invoice, 57.50);
    $this->travelTo('2026-12-10 12:00:00');
    $revise = fn (float $amount) => $this->actingAs($this->admin)->patch(route('refunds.update', $refund), [
        'amount' => $amount, 'payment_method_id' => $this->cash, 'reason' => 'تصحيح',
    ])->assertSessionHasNoErrors();

    foreach ([23.00 => -2.0, 92 => -8.0, 115 => -10.0] as $amount => $onRefundDay) {
        $revise($amount);
        $expected = [...$collected, '12-05' => $onRefundDay];
        expect(commissionByDay())->toBe([$expected, $expected]);
    }

    $this->actingAs($this->admin)->delete(route('refunds.destroy', $refund), ['reason' => 'خطأ'])->assertSessionHasNoErrors();
    $expected = [...$collected, '12-05' => 0.0];
    expect(commissionByDay())->toBe([$expected, $expected]);
})->with([
    'settled at the till' => [false, ['11-25' => 10.0]],
    'settled by two payments' => [true, ['11-25' => 5.0, '12-02' => 5.0]],
]);

it('dates it today when the refund day was already paid out, so the next payout picks it up', function () {
    $invoice = novemberInvoice();
    $this->travelTo('2026-12-05 12:00:00');
    $refund = ($this->makeRefund)($invoice, 57.50);

    CommissionLedger::query()->update(['paid_at' => now()]);
    AgentCommissionEntry::query()->update([
        'agent_payment_id' => AgentPayment::factory()->create(['agent_id' => AgentCommissionEntry::value('agent_id'), 'branch_id' => $this->branch->id])->id,
    ]);

    $this->travelTo('2026-12-10 12:00:00');
    $this->actingAs($this->admin)->delete(route('refunds.destroy', $refund), ['reason' => 'خطأ'])->assertSessionHasNoErrors();

    $expected = ['11-25' => 10.0, '12-05' => -5.0, '12-10' => 5.0];
    expect(commissionByDay())->toBe([$expected, $expected]);
});

it('dates the product-invoice agent rebate on the refund day too', function () {
    $this->travelTo('2026-11-25 12:00:00');
    $this->invoice->update([
        'agent_id' => Agent::factory()->create(['branch_id' => $this->branch->id])->id, 'agent_rebate' => 10, 'paid_at' => now(),
    ]);
    syncAgentLedger($this->invoice->fresh());

    $this->travelTo('2026-12-05 12:00:00');
    $refund = ($this->makeRefund)($this->invoice->fresh(), 57.50);
    $this->travelTo('2026-12-10 12:00:00');
    $this->actingAs($this->admin)->delete(route('refunds.destroy', $refund), ['reason' => 'خطأ'])->assertSessionHasNoErrors();

    expect(commissionByDay()[1])->toBe(['11-25' => 10.0, '12-05' => 0.0]);
});

it('refreshes the incentive plan of the month of an undone refund', function () {
    $invoice = novemberInvoice();
    $this->travelTo('2026-12-05 12:00:00');
    $plan = IncentivePlan::create([
        'user_id' => $this->employee->id, 'branch_id' => $this->branch->id, 'period_month' => 12, 'period_year' => 2026,
        'target_amount' => 1000, 'bonus_type' => 'fixed', 'bonus_value' => 100,
    ]);
    $refund = ($this->makeRefund)($invoice, 57.50);
    expect((float) $plan->fresh()->achieved_amount)->toBe(-57.5);

    $this->travelTo('2026-12-10 12:00:00');
    $this->actingAs($this->admin)->delete(route('refunds.destroy', $refund), ['reason' => 'خطأ'])->assertSessionHasNoErrors();

    expect((float) $plan->fresh()->achieved_amount)->toBe(0.0)
        ->and(app(RecalculateIncentivePlanAction::class)->achievedSales($plan))->toBe(0.0);
});

// ── Client answers 24/12/2026 ─────────────────────────────────────

/** Edits the refund to an amount, or undoes it (null). */
function reviseRefund(Refund $refund, ?float $amount): void
{
    $response = test()->actingAs(test()->admin);
    $response = $amount === null
        ? $response->delete(route('refunds.destroy', $refund), ['reason' => 'تصحيح'])
        : $response->patch(route('refunds.update', $refund), ['amount' => $amount, 'payment_method_id' => test()->cash, 'reason' => 'تصحيح']);
    $response->assertSessionHasNoErrors();
}

function payOutCommissions(): void
{
    CommissionLedger::query()->whereNull('paid_at')->update(['paid_at' => now()]);
    AgentCommissionEntry::query()->whereNull('agent_payment_id')->update([
        'agent_payment_id' => AgentPayment::factory()->create([
            'agent_id' => AgentCommissionEntry::value('agent_id'), 'branch_id' => test()->branch->id,
            'period_start' => '2026-01-01', 'period_end' => '2026-01-02',
        ])->id,
    ]);
}

it('carries a commission decrease to the next payout after the commission was paid, and back', function () {
    $invoice = novemberInvoice();
    $this->travelTo('2026-12-05 12:00:00');
    $refund = ($this->makeRefund)($invoice, 57.50);
    payOutCommissions();

    $this->travelTo('2026-12-10 12:00:00');
    reviseRefund($refund, 69.00);
    $expected = ['11-25' => 10.0, '12-05' => -5.0, '12-10' => -1.0];
    expect(commissionByDay())->toBe([$expected, $expected]);

    // And the report shows what was carried over even if the invoice became fully returned.
    reviseRefund($refund, 115.00);
    expect($invoice->fresh()->status)->toBe(InvoiceStatusEnum::RETURNED)
        ->and((float) ExcludeReturnedCommission::apply(DB::table('commission_ledger')->whereNull('commission_ledger.paid_at'))->sum('amount'))->toBe(-5.0);

    reviseRefund($refund, null);
    $expected = ['11-25' => 10.0, '12-05' => -5.0, '12-10' => 5.0];
    expect(commissionByDay())->toBe([$expected, $expected])
        // What was paid out was not touched.
        ->and((float) CommissionLedger::whereNotNull('paid_at')->sum('amount'))->toBe(5.0);
});

it('carries only what the revision itself took off, not a refund made after the payout', function () {
    $invoice = novemberInvoice();
    payOutCommissions();
    CommissionPayment::create([
        'user_id' => $this->employee->id, 'branch_id' => $this->branch->id, 'period_start' => '2026-11-01', 'period_end' => '2026-12-05',
        'total_amount' => 10, 'paid_by' => $this->admin->id, 'paid_at' => now(),
    ]);

    // A new refund after the payout: what was paid out is not clawed back (M14).
    $this->travelTo('2026-12-05 12:00:00');
    $refund = ($this->makeRefund)($invoice, 57.50);
    expect(commissionByDay()[0])->toBe(['11-25' => 10.0]);

    // Raising it from a half to 60% took off only 1, and the refund's day was closed by a payout,
    // so it is written today.
    $this->travelTo('2026-12-10 12:00:00');
    reviseRefund($refund, 69.00);
    expect(commissionByDay()[0])->toBe(['11-25' => 10.0, '12-10' => -1.0]);
});

it('recalculates an unpaid closed month when its refund is revised, but not for a new refund', function () {
    $invoice = novemberInvoice();
    $plan = IncentivePlan::create([
        'user_id' => $this->employee->id, 'branch_id' => $this->branch->id, 'period_month' => 11, 'period_year' => 2026,
        'target_amount' => 100, 'bonus_type' => 'fixed', 'bonus_value' => 300,
    ]);
    $this->travelTo('2026-11-28 12:00:00');
    $refund = ($this->makeRefund)($invoice, 57.50);
    expect((float) $plan->fresh()->achieved_amount)->toBe(57.5);

    $this->travelTo('2026-12-10 12:00:00');
    reviseRefund($refund, null);
    expect((float) $plan->fresh()->achieved_amount)->toBe(115.0)
        ->and($plan->fresh()->status)->toBe(IncentivePlanStatusEnum::Achieved)
        ->and($plan->fresh()->payableNow())->toBe(300.0);

    ($this->makeRefund)($invoice->fresh(), 57.50);
    expect((float) $plan->fresh()->achieved_amount)->toBe(115.0);
});

it('carries a paid bonus difference to the next bonus without touching the payout record', function () {
    $invoice = novemberInvoice();
    $plan = fn (int $month, float $bonus) => IncentivePlan::create([
        'user_id' => $this->employee->id, 'branch_id' => $this->branch->id, 'period_month' => $month, 'period_year' => 2026,
        'target_amount' => 100, 'bonus_type' => 'fixed', 'bonus_value' => $bonus,
    ]);
    $pay = fn (IncentivePlan $p) => $this->actingAs($this->admin)->post(route('incentives.pay', $p))->assertSessionHasNoErrors();

    $november = $plan(11, 300);
    $this->travelTo('2026-11-28 12:00:00');
    $refund = ($this->makeRefund)($invoice, 10.00);
    $this->travelTo('2026-12-05 12:00:00');
    $pay($november);
    expect($november->fresh()->status)->toBe(IncentivePlanStatusEnum::Paid);

    // The achieved amount dropped below the target after the payout: 300 is deducted from the next
    // one, and the payout stays as it is.
    reviseRefund($refund, 57.50);
    expect((float) $november->fresh()->carry_due)->toBe(300.0)
        ->and($november->fresh()->status)->toBe(IncentivePlanStatusEnum::Paid)
        ->and((float) BonusPayment::sole()->amount)->toBe(300.0);

    $december = $plan(12, 200);
    $december->update(['achieved_amount' => 150, 'status' => IncentivePlanStatusEnum::Achieved]);
    $this->travelTo('2027-01-05 12:00:00');
    $this->actingAs($this->admin)->get(route('incentives.index'))
        ->assertInertia(fn ($page) => $page
            ->where('plans.data.0.payableNow', 200)->where('plans.data.0.carryDeduction', 200)
            ->where('plans.data.1.carryDue', 300));
    $pay($december);

    // The whole bonus of 200 went to the deduction: a payout of zero, 100 remained, and December is
    // not paid out a second time.
    expect((float) $december->bonusPayments()->sole()->amount)->toBe(0.0)
        ->and($december->fresh()->status)->toBe(IncentivePlanStatusEnum::Paid)
        ->and($december->fresh()->payableNow())->toBe(0.0)
        ->and((float) $november->fresh()->carry_due)->toBe(100.0);

    // Then the refund was cancelled: the remainder drops and what was deducted is given back — so
    // the total cash is 500 = 300 + 200.
    reviseRefund($refund, null);
    expect((float) $november->fresh()->carry_due)->toBe(0.0)
        ->and($november->fresh()->payableNow())->toBe(200.0);
    $pay($november);
    expect((float) BonusPayment::sum('amount'))->toBe(500.0)
        ->and($november->fresh()->status)->toBe(IncentivePlanStatusEnum::Paid);
});

/** Entries as the code used to write them before the fix, when a 5/12 refund was cancelled on 10/12. */
function legacyUndo(ServiceInvoice $invoice, array $amountsByDate): void
{
    test()->travelTo('2026-12-05 12:00:00');
    $refund = (test()->makeRefund)($invoice, 57.50);
    test()->travelTo('2026-12-10 12:00:00');
    $refund->delete();
    activity('refunds')->performedOn($invoice)->log('refund undone');

    foreach ($amountsByDate as $at => $amount) {
        CommissionLedger::first()->replicate(['paid_at'])->fill(['amount' => $amount, 'earned_at' => $at])->save();
        AgentCommissionEntry::first()->replicate()->fill([
            'sales_amount' => $amount * 11.5, 'rebate_amount' => $amount, 'earned_at' => $at,
        ])->save();
    }
}

it('moves commission misdated by past revisions onto the refund day, only with --apply', function (bool $installments, array $written, array $expected) {
    $invoice = novemberInvoice($installments);
    legacyUndo($invoice, $written);
    $before = commissionByDay();

    $this->artisan('commissions:redate-refunds')->assertSuccessful();
    expect(commissionByDay())->toBe($before);

    $this->artisan('commissions:redate-refunds', ['--apply' => true])->assertSuccessful();
    expect(commissionByDay())->toBe([$expected, $expected]);

    $count = CommissionLedger::count();
    $this->artisan('commissions:redate-refunds', ['--apply' => true])->assertSuccessful();
    expect(CommissionLedger::count())->toBe($count);
})->with([
    'settled at the till' => [false, ['2026-12-10 12:00:00' => 5], ['11-25' => 10.0, '12-05' => 0.0, '12-10' => 0.0]],
    'on the payment days' => [true, ['2026-11-25 12:00:00' => 2, '2026-12-02 12:00:00' => 3], ['11-25' => 5.0, '12-02' => 5.0, '12-05' => 0.0]],
]);

it('redates from the deployment screen: the review only lists, the fix backs up then writes', function () {
    $invoice = novemberInvoice();
    legacyUndo($invoice, ['2026-12-10 12:00:00' => 5]);
    $before = commissionByDay();

    config()->set('deploy.ui.enabled', true);
    $superAdmin = User::factory()->create();
    $superAdmin->addRole('super-admin');
    $this->mock(BackupDatabaseAction::class)->shouldReceive('handle')->once()->andReturn(base_path('storage/app/backups/db-test.sql.gz'));
    $run = fn (string $task) => $this->actingAs($superAdmin)
        ->post(route('deployment.commands.run'), ['task' => $task])->assertOk()->streamedContent();

    expect($run('redate-refund-commissions'))->toContain($invoice->invoice_number)->toContain('== اكتمل النشر ==')
        ->and(commissionByDay())->toBe($before);

    $expected = ['11-25' => 10.0, '12-05' => 0.0, '12-10' => 0.0];
    expect($run('redate-refund-commissions-apply'))->toContain('نسخة احتياطية:')->toContain('== اكتمل النشر ==')
        ->and(commissionByDay())->toBe([$expected, $expected]);
});

it('leaves paid-out commission alone when redating', function () {
    $invoice = novemberInvoice();
    legacyUndo($invoice, ['2026-12-10 12:00:00' => 5]);
    payOutCommissions();
    $before = commissionByDay();

    $this->artisan('commissions:redate-refunds', ['--apply' => true])->assertSuccessful();
    expect(commissionByDay())->toBe($before);
});

// Task 300 — the two managers choose the refund's day, and everything follows that day.
describe('refund date', function () {
    beforeEach(function () {
        $this->travelTo('2026-11-10 10:00:00');
        $this->service = ($this->approvedServiceInvoice)(null);
        $this->travelTo('2026-12-25 12:00:00');

        $this->refundOn = fn (User $as, string $date, float $amount = 57.5) => $this->actingAs($as)->post(route('refunds.store'), [
            'source_type' => 'service', 'invoice_id' => $this->service->id, 'payment_method_id' => $this->cash,
            'amount' => $amount, 'reason' => 'مرتجع', 'refund_date' => $date,
        ]);
        $this->move = fn (Refund $refund, string $date, float $amount) => $this->actingAs($this->admin)->patch(route('refunds.update', $refund), [
            'amount' => $amount, 'payment_method_id' => $this->cash, 'reason' => 'تصحيح التاريخ', 'refund_date' => $date,
        ]);
        // Net ledger movement per day.
        $this->byDay = fn (): array => CommissionLedger::all()->groupBy(fn ($e) => $e->earned_at->toDateString())
            ->map(fn ($g) => round((float) $g->sum('amount'), 2))->filter()->sortKeys()->all();
        $this->payout = fn (string $from, string $to) => CommissionPayment::factory()->create([
            'user_id' => $this->employee->id, 'branch_id' => $this->branch->id, 'period_start' => $from, 'period_end' => $to,
        ]);
    });

    it('dates the refund, its commission and an ended incentive month on the chosen day', function () {
        $plan = IncentivePlan::factory()->create([
            'user_id' => $this->employee->id, 'branch_id' => $this->branch->id, 'period_month' => 11, 'period_year' => 2026,
        ]);

        ($this->refundOn)($this->admin, '2026-11-20')->assertSessionHasNoErrors();

        expect(Refund::sole()->created_at->toDateString())->toBe('2026-11-20')
            ->and(($this->byDay)())->toEqual(['2026-11-10' => 10.0, '2026-11-20' => -5.0])
            ->and((float) $plan->fresh()->achieved_amount)->toBe(57.5);
    });

    it('moves a refund to another day, with or without a new amount', function (float $before, float $after, array $expected) {
        ($this->refundOn)($this->admin, '2026-12-25', $before)->assertSessionHasNoErrors();
        ($this->move)(Refund::sole(), '2026-11-20', $after)->assertSessionHasNoErrors();

        $log = Activity::where('description', 'refund updated')->sole();

        expect(Refund::sole()->created_at->toDateString())->toBe('2026-11-20')
            ->and((float) Refund::sole()->amount)->toBe($after)
            ->and(($this->byDay)())->toEqual($expected)
            ->and($this->service->fresh()->status)->toBe($after == 115.0 ? InvoiceStatusEnum::RETURNED : InvoiceStatusEnum::PAID)
            ->and($log->properties['old']['date'])->toBe('2026-12-25')
            ->and($log->properties['attributes']['date'])->toBe('2026-11-20');
    })->with([
        'date only' => [57.5, 57.5, ['2026-11-10' => 10.0, '2026-11-20' => -5.0]],
        'date and amount' => [57.5, 23.0, ['2026-11-10' => 10.0, '2026-11-20' => -2.0]],
        'a full refund' => [115.0, 115.0, ['2026-11-10' => 10.0, '2026-11-20' => -10.0]],
        'a full refund made partial' => [115.0, 57.5, ['2026-11-10' => 10.0, '2026-11-20' => -5.0]],
    ]);

    it('refuses a day whose commission was paid out, into it and out of it', function () {
        ($this->refundOn)($this->admin, '2026-12-20')->assertSessionHasNoErrors();
        ($this->payout)('2026-11-01', '2026-11-30');

        ($this->refundOn)($this->admin, '2026-11-20', 10)->assertSessionHasErrors('refund_date');
        ($this->move)(Refund::sole(), '2026-11-20', 57.5)->assertSessionHasErrors('refund_date');
        ($this->move)(Refund::sole(), '2026-12-21', 57.5)->assertSessionHasNoErrors();

        ($this->payout)('2026-12-01', '2026-12-22');
        ($this->move)(Refund::sole(), '2026-12-24', 57.5)->assertSessionHasErrors('refund_date');

        expect(Refund::sole()->created_at->toDateString())->toBe('2026-12-21');
    });

    it('refuses the future and a day before the collection', function () {
        ($this->refundOn)($this->admin, '2026-12-26')->assertSessionHasErrors('refund_date');
        ($this->refundOn)($this->admin, '2026-11-09')->assertSessionHasErrors('refund_date');

        expect(Refund::count())->toBe(0);
    });

    it('ignores a date sent by the accountant', function () {
        $request = StoreRefundRequest::create('/', 'POST', ['refund_date' => '2026-11-20']);
        $request->setUserResolver(fn () => $this->accountant);

        expect($request->rules()['refund_date'])->toBe(['exclude']);
    });
});
