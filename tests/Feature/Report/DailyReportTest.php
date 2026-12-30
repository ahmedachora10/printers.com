<?php

use App\Enums\Roles;
use App\Enums\StockMovementTypeEnum;
use App\Models\Branch;
use App\Models\CommissionLedger;
use App\Models\Expense;
use App\Models\InvoicePayment;
use App\Models\ProductInvoice;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceLine;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Create a product invoice — APPROVED (paid) today by default, since only
 * approved invoices reach the report. `created_at` may still be overridden to
 * prove the report ignores it; pass `status => 'due'` for an unapproved one.
 */
function dailyProductInvoice(Branch $branch, User $user, array $overrides = []): ProductInvoice
{
    $createdAt = $overrides['created_at'] ?? null;
    unset($overrides['created_at']);

    $invoice = ProductInvoice::create(array_merge([
        'invoice_number' => 'INV-DLY-'.fake()->unique()->numberBetween(1, 999999),
        'branch_id' => $branch->id,
        'user_id' => $user->id,
        'subtotal' => 100,
        'vat_pct' => 15,
        'vat_amount' => 15,
        'total_amount' => 115,
        'status' => 'paid',
        'paid_at' => now(),
    ], $overrides));

    if ($createdAt) {
        ProductInvoice::query()->whereKey($invoice->id)->update(['created_at' => $createdAt]);
    }

    return $invoice;
}

/** Create a service invoice — APPROVED (paid) today by default; see the product helper. */
function dailyServiceInvoice(Branch $branch, User $user, array $overrides = []): ServiceInvoice
{
    $createdAt = $overrides['created_at'] ?? null;
    unset($overrides['created_at']);

    $invoice = ServiceInvoice::create(array_merge([
        'invoice_number' => 'SINV-DLY-'.fake()->unique()->numberBetween(1, 999999),
        'branch_id' => $branch->id,
        'user_id' => $user->id,
        'subtotal' => 200,
        'vat_pct' => 15,
        'vat_amount' => 30,
        'total_amount' => 230,
        'employee_commission' => 20,
        'status' => 'paid',
        'paid_at' => now(),
    ], $overrides));

    if ($createdAt) {
        ServiceInvoice::query()->whereKey($invoice->id)->update(['created_at' => $createdAt]);
    }

    return $invoice;
}

/** Record an instalment against an invoice, dated $paidAt. */
function dailyPayment(Branch $branch, User $user, $invoice, float $amount, $paidAt): void
{
    InvoicePayment::create([
        'invoice_id' => $invoice->id,
        'invoice_type' => $invoice::class,
        'branch_id' => $branch->id,
        'amount' => $amount,
        'paid_at' => $paidAt,
        'recorded_by' => $user->id,
    ]);
}

function ledgerRow(Branch $branch, User $user, array $overrides = []): CommissionLedger
{
    return CommissionLedger::create(array_merge([
        'user_id' => $user->id,
        'branch_id' => $branch->id,
        'invoice_line_id' => 1,
        'invoice_line_type' => ServiceInvoiceLine::class,
        'amount' => 20,
        'earned_at' => now(),
    ], $overrides));
}

describe('Daily Report', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->addRole(Roles::SUPER_ADMIN->value);

        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch = Branch::factory()->create(['owner_id' => $this->branchAdmin->id]);
        $this->branchAdmin->update(['branch_id' => $this->branch->id]);

        $this->accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->accountant->addRole(Roles::ACCOUNTANT->value);

        $this->otherBranch = Branch::factory()->create();
    });

    // ── ACCESS ─────────────────────────────────────────────────────

    it('lets a super-admin view the report', function () {
        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('reports/daily/index')
                ->has('rows')
                ->has('totals')
                ->where('showPurchases', true)
                ->where('isSuperAdmin', true));
    });

    it('lets an accountant view the report scoped to their branch', function () {
        $this->actingAs($this->accountant)
            ->get(route('reports.daily'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('isSuperAdmin', false));
    });

    it('forbids a branch admin with no branch yet instead of showing every branch', function () {
        $unassigned = User::factory()->create();
        $unassigned->addRole(Roles::BRANCH_ADMIN->value);

        $this->actingAs($unassigned)
            ->get(route('reports.daily'))
            ->assertRedirect(route('login'));
    });

    it('forbids an employee from viewing the report', function () {
        $employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $employee->addRole(Roles::EMPLOYEE->value);

        $this->actingAs($employee)
            ->get(route('reports.daily'))
            ->assertForbidden();
    });

    it('forbids an agent from viewing the report', function () {
        $agent = User::factory()->create();
        $agent->addRole(Roles::AGENT->value);

        $this->actingAs($agent)
            ->get(route('reports.daily'))
            ->assertForbidden();
    });

    // ── AGGREGATION ────────────────────────────────────────────────

    it('splits sales into products and services and totals them including VAT', function () {
        // Task 58: the figures include VAT — 115 and 230, not 100 and 200, and the VAT stays in its
        // column for display.
        dailyProductInvoice($this->branch, $this->branchAdmin);
        dailyServiceInvoice($this->branch, $this->branchAdmin);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.products', 115)
                ->where('totals.services', 230)
                ->where('totals.total', 345)
                ->where('totals.vat', 45));
    });

    it('reports the discounted total, not the pre-discount subtotal', function () {
        // Subtotal 100 and discounts 11 → total 89 including VAT. The figure shown is the stored
        // total, so the discounts are already subtracted from it (Task 58).
        dailyProductInvoice($this->branch, $this->branchAdmin, [
            'tier_discount_amount' => 5,
            'coupon_discount' => 3,
            'points_discount' => 2,
            'agent_discount' => 1,
            'vat_amount' => 11.61,
            'total_amount' => 89,
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page->where('totals.products', 89));
    });

    // ── Refunds and cancellation in the daily report (Task 43) ───────────────

    it('keeps a fully returned sale on its day and deducts the refund on the refund day', function () {
        // Task 172: a full refund sets the status to `returned`, which used to drop the sale from
        // its original day and subtract nothing on the return day. It now behaves exactly like a
        // partial one.
        $invoice = dailyProductInvoice($this->branch, $this->branchAdmin, [
            'status' => 'returned', 'paid_at' => now()->subDays(2), 'vat_amount' => 15, 'total_amount' => 115,
        ]);

        Refund::create([
            'branch_id' => $this->branch->id,
            'user_id' => $this->branchAdmin->id,
            'source_type' => 'product',
            'invoice_id' => $invoice->id,
            'invoice_type' => ProductInvoice::class,
            'amount' => 115,
            'reason' => 'استرجاع الفاتورة',
        ]);

        $day = fn ($date) => ['from' => $date->toDateString(), 'to' => $date->toDateString()];

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily', $day(now()->subDays(2))))
            ->assertInertia(fn ($page) => $page
                ->where('totals.products', 115)
                ->where('totals.collected', 115)
                ->where('totals.vat', 15)
                ->where('totals.refunds', 0));

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily', $day(now())))
            ->assertInertia(fn ($page) => $page
                ->where('totals.products', 0)
                // Task 181: refunds are not subtracted from the collected amount — they are
                // subtracted in the remainder.
                ->where('totals.collected', 0)
                ->where('totals.vat', -15)
                ->where('totals.refunds', 115)
                ->where('totals.remaining', -115));
    });

    it('nets a same-day full return to zero without subtracting it twice', function () {
        $invoice = dailyProductInvoice($this->branch, $this->branchAdmin, [
            'status' => 'returned', 'paid_at' => now(), 'vat_amount' => 15, 'total_amount' => 115,
        ]);

        Refund::create([
            'branch_id' => $this->branch->id,
            'user_id' => $this->branchAdmin->id,
            'source_type' => 'product',
            'invoice_id' => $invoice->id,
            'invoice_type' => ProductInvoice::class,
            'amount' => 115,
            'reason' => 'استرجاع الفاتورة',
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.products', 115)
                ->where('totals.collected', 115)
                ->where('totals.refunds', 115)
                ->where('totals.remaining', 0));
    });

    it('leaves out an invoice returned while still due', function () {
        // No collection, no approval day and no refund row (Task 4) — no effect on the report.
        dailyProductInvoice($this->branch, $this->branchAdmin, ['status' => 'returned', 'paid_at' => null]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.products', 0)
                ->where('totals.collected', 0)
                ->where('totals.refunds', 0));
    });

    it('subtracts a partial refund from the remaining amount, not the collected one', function () {
        $invoice = dailyProductInvoice($this->branch, $this->branchAdmin, [
            'status' => 'paid', 'paid_at' => now(), 'vat_amount' => 15, 'total_amount' => 115,
        ]);

        Refund::create([
            'branch_id' => $this->branch->id,
            'user_id' => $this->branchAdmin->id,
            'source_type' => 'product',
            'invoice_id' => $invoice->id,
            'invoice_type' => ProductInvoice::class,
            'amount' => 40,
            'reason' => 'مرتجع جزئي',
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page
                // Task 181: 115 was collected and 40 refunded — the collected amount is whole and
                // the remainder is 75.
                ->where('totals.collected', 115)
                ->where('totals.refunds', 40)
                ->where('totals.remaining', 75)
                // Accrued sales are not affected: the invoice stands and was not returned in full.
                ->where('totals.products', 115));
    });

    it('agrees with the commission report on the same day', function () {
        // Task 10: an unpaid commission of a returned invoice drops from both reports, so they do
        // not give two different figures for the same day.
        $employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $employee->addRole(Roles::EMPLOYEE->value);

        $returned = dailyServiceInvoice($this->branch, $employee, ['status' => 'returned']);
        $line = ServiceInvoiceLine::create([
            'invoice_id' => $returned->id,
            'service_name' => 'طباعة',
            'qty' => 1,
            'unit_price' => 200,
            'discount_pct' => 0,
            'subtotal' => 200,
            'commission_pct' => 10,
            'commission_amount' => 20,
        ]);
        ledgerRow($this->branch, $employee, ['invoice_line_id' => $line->id, 'amount' => 20]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page->where('totals.commission', 0));
    });

    // ── No sales before the accountant's approval ───────────────────────────────

    it('counts only approved invoices, excluding due and cancelled ones', function () {
        // The due one was created by the employee and nobody has approved it yet, and the cancelled
        // one never became a sale.
        dailyProductInvoice($this->branch, $this->branchAdmin, ['status' => 'due', 'paid_at' => null, 'subtotal' => 100]);
        dailyProductInvoice($this->branch, $this->branchAdmin, [
            'status' => 'cancelled', 'paid_at' => null, 'subtotal' => 900, 'vat_amount' => 135, 'total_amount' => 1035,
        ]);
        dailyProductInvoice($this->branch, $this->branchAdmin, [
            'subtotal' => 50, 'vat_amount' => 7.5, 'total_amount' => 57.5,
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page->where('totals.products', 57.5)->where('totals.vat', 7.5));
    });

    it('keeps an employee\'s due invoice out of the report until it is approved', function () {
        $employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $employee->addRole(Roles::EMPLOYEE->value);

        $invoice = dailyServiceInvoice($this->branch, $employee, ['status' => 'due', 'paid_at' => null]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page->where('totals.services', 0)->where('totals.vat', 0));

        // The accountant approves it now, so it enters the report.
        $invoice->update(['status' => 'paid', 'paid_at' => now()]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page->where('totals.services', 230)->where('totals.vat', 30));
    });

    it('books an invoice on its approval day, not on the day the employee created it', function () {
        // Created two days ago and approved today: the creation day's report stays zero, so a past
        // day's report does not change after it was printed.
        dailyProductInvoice($this->branch, $this->branchAdmin, [
            'created_at' => now()->subDays(2),
            'paid_at' => now(),
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily', [
                'from' => now()->subDays(2)->toDateString(),
                'to' => now()->toDateString(),
            ]))
            ->assertInertia(fn ($page) => $page
                ->where('rows.0.date', now()->subDays(2)->toDateString())
                ->where('rows.0.products', 0)
                ->where('rows.2.date', now()->toDateString())
                ->where('rows.2.products', 115));
    });

    it('counts a partially paid invoice in full on the day of its first instalment', function () {
        // The deposit is an approval in itself: the invoice enters "total" at its full value, while
        // "collected" carries only what was actually received.
        $invoice = dailyProductInvoice($this->branch, $this->branchAdmin, [
            'status' => 'partially_paid',
            'paid_at' => null,
            'created_at' => now()->subDay(),
        ]);
        dailyPayment($this->branch, $this->accountant, $invoice, 40, now());

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.products', 115)
                // Task 139: the VAT is from the collected amount — 40 × 15/115.
                ->where('totals.vat', 5.22)
                ->where('totals.collected', 40));
    });

    it('keeps an instalment invoice on its deposit day after the final payment settles it', function () {
        // paid_at becomes the moment of the last payment, so were it not for relying on the
        // **first** payment the row would jump to another day.
        $invoice = dailyProductInvoice($this->branch, $this->branchAdmin, [
            'paid_at' => now(),
            'created_at' => now()->subDays(3),
        ]);
        dailyPayment($this->branch, $this->accountant, $invoice, 40, now()->subDays(2));
        dailyPayment($this->branch, $this->accountant, $invoice, 75, now());

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily', [
                'from' => now()->subDays(2)->toDateString(),
                'to' => now()->toDateString(),
            ]))
            ->assertInertia(fn ($page) => $page
                // The deposit day carries the invoice's full value…
                ->where('rows.0.date', now()->subDays(2)->toDateString())
                ->where('rows.0.products', 115)
                ->where('rows.0.collected', 40)
                // …and the final settlement day carries its collection alone.
                ->where('rows.2.products', 0)
                ->where('rows.2.collected', 75));
    });

    it('reports realized commission from the ledger', function () {
        ledgerRow($this->branch, $this->branchAdmin, ['amount' => 20]);
        ledgerRow($this->branch, $this->accountant, ['amount' => 5]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page->where('totals.commission', 25));
    });

    it('sums purchases from expenses and received stock', function () {
        Expense::factory()->create(['branch_id' => $this->branch->id, 'user_id' => $this->branchAdmin->id, 'total' => 50, 'date' => today()]);
        StockMovement::factory()->create([
            'branch_id' => $this->branch->id,
            'created_by' => $this->branchAdmin->id,
            'type' => StockMovementTypeEnum::PURCHASE_IN,
            'qty' => 10,
            'unit_cost' => 5,
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page->where('totals.purchases', 100));
    });

    it('computes remaining as gross sales minus refunds minus purchases', function () {
        // Task 58: the commission is no longer subtracted. 115 + 230 − 80 purchases = 265.
        dailyProductInvoice($this->branch, $this->branchAdmin); // 115 including VAT
        dailyServiceInvoice($this->branch, $this->branchAdmin); // 230 including VAT
        ledgerRow($this->branch, $this->branchAdmin, ['amount' => 20]);
        Expense::factory()->create(['branch_id' => $this->branch->id, 'user_id' => $this->branchAdmin->id, 'total' => 80, 'date' => today()]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.remaining', 265)
                // The commission is a display column that does not enter the equation.
                ->where('totals.commission', 20));
    });

    it('matches the client worked example: 115 - 10 - 10 = 95', function () {
        // The example from the notes of 02/03/1448 page 7: services 115 (100 + 15 VAT), refunds 10,
        // purchases 10, commission 45 → total 115 and remainder 95.
        $invoice = dailyServiceInvoice($this->branch, $this->branchAdmin, [
            'subtotal' => 100, 'vat_amount' => 15, 'total_amount' => 115,
        ]);

        Refund::create([
            'branch_id' => $this->branch->id,
            'user_id' => $this->branchAdmin->id,
            'source_type' => 'service',
            'invoice_id' => $invoice->id,
            'invoice_type' => ServiceInvoice::class,
            'amount' => 10,
            'reason' => 'مرتجع جزئي',
        ]);

        ledgerRow($this->branch, $this->branchAdmin, ['amount' => 45]);
        Expense::factory()->create(['branch_id' => $this->branch->id, 'user_id' => $this->branchAdmin->id, 'total' => 10, 'date' => today()]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.services', 115)
                ->where('totals.total', 115)
                ->where('totals.refunds', 10)
                ->where('totals.purchases', 10)
                ->where('totals.commission', 45)
                // Task 139: the VAT of the collected amount after the refund — (115 − 10) × 15/115.
                ->where('totals.vat', 13.7)
                ->where('totals.remaining', 95));
    });

    it('takes VAT from what was collected, not from the invoice totals (task 139)', function () {
        // The screenshot from the notes of 16/04/1448: total 130, refunds 30, collected 100 ⇒ VAT
        // 13.04 (= 100 × 15/115), not 16.95 (the VAT of the full 130).
        $invoice = dailyServiceInvoice($this->branch, $this->branchAdmin, [
            'subtotal' => 86.96, 'vat_amount' => 13.04, 'total_amount' => 100,
        ]);
        dailyServiceInvoice($this->branch, $this->branchAdmin, [
            'subtotal' => 26.09, 'vat_amount' => 3.91, 'total_amount' => 30,
        ]);

        Refund::create([
            'branch_id' => $this->branch->id,
            'user_id' => $this->branchAdmin->id,
            'source_type' => 'service',
            'invoice_id' => $invoice->id,
            'invoice_type' => ServiceInvoice::class,
            'amount' => 30,
            'reason' => 'مرتجع جزئي',
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.total', 130)
                // Task 181: the collected amount is whole; the VAT stays net of the refund's VAT.
                ->where('totals.collected', 130)
                ->where('totals.remaining', 100)
                ->where('totals.vat', 13.04));
    });

    it('computes remaining from collected and deducts commission in its own column (task 181)', function () {
        // The example from the client's picture: collected 1650, refunds 200, purchases 100,
        // commission 500.
        $invoice = dailyServiceInvoice($this->branch, $this->branchAdmin, [
            'subtotal' => 1434.78, 'vat_amount' => 215.22, 'total_amount' => 1650,
        ]);
        Refund::create([
            'branch_id' => $this->branch->id,
            'user_id' => $this->branchAdmin->id,
            'source_type' => 'service',
            'invoice_id' => $invoice->id,
            'invoice_type' => ServiceInvoice::class,
            'amount' => 200,
            'reason' => 'مرتجع جزئي',
        ]);
        Expense::factory()->create(['branch_id' => $this->branch->id, 'user_id' => $this->branchAdmin->id, 'total' => 100, 'date' => today()]);
        ledgerRow($this->branch, $this->branchAdmin, ['amount' => 500]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.collected', 1650)
                ->where('totals.remaining', 1350)
                ->where('totals.afterCommission', 850));
    });

    // ── EMPLOYEE FILTER ────────────────────────────────────────────

    it('scopes sales and commission to a chosen employee and hides purchases', function () {
        dailyServiceInvoice($this->branch, $this->branchAdmin); // net 200 for branchAdmin
        dailyServiceInvoice($this->branch, $this->accountant, ['subtotal' => 300, 'vat_amount' => 45, 'total_amount' => 345]);
        ledgerRow($this->branch, $this->branchAdmin, ['amount' => 20]);
        ledgerRow($this->branch, $this->accountant, ['amount' => 99]);
        Expense::factory()->create(['branch_id' => $this->branch->id, 'user_id' => $this->branchAdmin->id, 'total' => 500, 'date' => today()]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily', ['employee' => $this->branchAdmin->id]))
            ->assertInertia(fn ($page) => $page
                ->where('showPurchases', false)
                ->where('detailed', false)
                ->where('totals.services', 230)
                ->where('totals.commission', 20)
                ->where('totals.purchases', 0));
    });

    it('keeps one row per day for a single selected employee', function () {
        dailyServiceInvoice($this->branch, $this->branchAdmin);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily', ['employee' => $this->branchAdmin->id]))
            ->assertInertia(fn ($page) => $page
                ->where('detailed', false)
                ->has('rows', 1)
                ->where('rows.0.employeeName', null)
                ->where('rows.0.isTotal', false));
    });

    // ── MULTI-EMPLOYEE FILTER ──────────────────────────────────────

    it('accepts a comma-separated employee list and sums only those employees', function () {
        $other = User::factory()->create(['branch_id' => $this->branch->id, 'name' => 'زياد']);
        $other->addRole(Roles::EMPLOYEE->value);

        dailyServiceInvoice($this->branch, $this->branchAdmin); // net 200
        dailyServiceInvoice($this->branch, $this->accountant, ['subtotal' => 300, 'vat_amount' => 45, 'total_amount' => 345]);
        dailyServiceInvoice($this->branch, $other, ['subtotal' => 900, 'vat_amount' => 135, 'total_amount' => 1035]);
        ledgerRow($this->branch, $this->branchAdmin, ['amount' => 20]);
        ledgerRow($this->branch, $this->accountant, ['amount' => 30]);
        ledgerRow($this->branch, $other, ['amount' => 99]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily', ['employee' => $this->branchAdmin->id.','.$this->accountant->id]))
            ->assertInertia(fn ($page) => $page
                ->where('detailed', true)
                ->where('showPurchases', false)
                ->where('totals.services', 575)
                ->where('totals.commission', 50));
    });

    it('splits each day into one row per employee plus a day total row', function () {
        $this->branchAdmin->update(['name' => 'أحمد']);
        $this->accountant->update(['name' => 'بدر']);

        dailyServiceInvoice($this->branch, $this->branchAdmin); // net 200
        dailyServiceInvoice($this->branch, $this->accountant, ['subtotal' => 300, 'vat_amount' => 45, 'total_amount' => 345]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily', ['employee' => [$this->branchAdmin->id, $this->accountant->id]]))
            ->assertInertia(fn ($page) => $page
                ->has('rows', 3)
                ->where('rows.0.employeeId', $this->branchAdmin->id)
                ->where('rows.0.services', 230)
                ->where('rows.1.employeeId', $this->accountant->id)
                ->where('rows.1.services', 345)
                ->where('rows.2.isTotal', true)
                ->where('rows.2.employeeId', null)
                ->where('rows.2.services', 575));
    });

    it('does not double-count the day total rows in the grand totals', function () {
        dailyProductInvoice($this->branch, $this->branchAdmin); // net 100
        dailyProductInvoice($this->branch, $this->accountant, ['subtotal' => 50, 'vat_amount' => 7.5, 'total_amount' => 57.5]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily', ['employee' => $this->branchAdmin->id.','.$this->accountant->id]))
            ->assertInertia(fn ($page) => $page
                ->where('totals.products', 172.5)
                ->where('totals.dayCount', 1));
    });

    it('rejects an unknown employee id', function () {
        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily', ['employee' => '999999']))
            ->assertSessionHasErrors('employee.0');
    });

    it('ignores a legacy employee=all query value', function () {
        dailyProductInvoice($this->branch, $this->branchAdmin);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily', ['employee' => 'all']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('showPurchases', true)
                ->where('filters.employee', null)
                ->where('totals.products', 115));
    });

    it('exports the detailed multi-employee report', function () {
        dailyServiceInvoice($this->branch, $this->branchAdmin);
        dailyServiceInvoice($this->branch, $this->accountant);

        $response = $this->actingAs($this->superAdmin)
            ->get(route('reports.daily.export', ['employee' => $this->branchAdmin->id.','.$this->accountant->id]));

        $response->assertOk();
        expect($response->headers->get('content-disposition'))->toContain('.xlsx');
    });

    // ── SCOPING ────────────────────────────────────────────────────

    it('scopes a branch-admin to their own branch', function () {
        dailyProductInvoice($this->branch, $this->branchAdmin); // net 100
        dailyProductInvoice($this->otherBranch, $this->superAdmin, ['subtotal' => 900, 'total_amount' => 1035, 'vat_amount' => 135]);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.products', 115)
                ->where('branches', []));
    });

    it('lets a super-admin filter by branch', function () {
        dailyProductInvoice($this->branch, $this->branchAdmin);
        dailyProductInvoice($this->otherBranch, $this->superAdmin, ['subtotal' => 900, 'total_amount' => 1035, 'vat_amount' => 135]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily', ['branch' => $this->otherBranch->id]))
            ->assertInertia(fn ($page) => $page->where('totals.products', 1035));
    });

    // ── FILTERS ────────────────────────────────────────────────────

    it('filters by the approval date range', function () {
        dailyProductInvoice($this->branch, $this->branchAdmin, ['paid_at' => now()->subMonths(3), 'subtotal' => 300]);
        dailyProductInvoice($this->branch, $this->branchAdmin, ['paid_at' => now()->subDay(), 'subtotal' => 100]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily', [
                'from' => now()->subWeek()->toDateString(),
                'to' => now()->toDateString(),
            ]))
            ->assertInertia(fn ($page) => $page->where('totals.products', 115));
    });

    // ── TODAY DEFAULT & ZERO-FILLED DAYS ───────────────────────────

    it('defaults to today only when no date filter is given', function () {
        dailyProductInvoice($this->branch, $this->branchAdmin, ['paid_at' => now()->subDay(), 'subtotal' => 500]);
        dailyProductInvoice($this->branch, $this->branchAdmin, ['subtotal' => 100]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page->where('totals.products', 115)
                ->has('rows', 1)
                ->where('rows.0.date', now()->toDateString())
                ->where('defaultDate', now()->toDateString()));
    });

    it('lists today with zeroes when nothing happened at all', function () {
        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily'))
            ->assertInertia(fn ($page) => $page->has('rows', 1)
                ->where('rows.0.date', now()->toDateString())
                ->where('rows.0.total', 0)
                ->where('rows.0.products', 0)
                ->where('rows.0.services', 0));
    });

    it('keeps a zero row for every quiet day inside a filtered range', function () {
        dailyProductInvoice($this->branch, $this->branchAdmin, ['paid_at' => now()->subDays(2), 'subtotal' => 100]);

        // 3-day window: only the oldest day sold anything, the other two are quiet.
        $this->actingAs($this->superAdmin)
            ->get(route('reports.daily', [
                'from' => now()->subDays(2)->toDateString(),
                'to' => now()->toDateString(),
            ]))
            ->assertInertia(fn ($page) => $page->has('rows', 3)
                ->where('rows.0.date', now()->subDays(2)->toDateString())
                ->where('rows.0.products', 115)
                ->where('rows.1.total', 0)
                ->where('rows.2.total', 0)
                ->where('rows.2.date', now()->toDateString()));
    });

    // ── EXPORT ─────────────────────────────────────────────────────

    it('exports the report as an xlsx download', function () {
        dailyProductInvoice($this->branch, $this->branchAdmin);

        $response = $this->actingAs($this->superAdmin)->get(route('reports.daily.export'));

        $response->assertOk();
        expect($response->headers->get('content-disposition'))->toContain('.xlsx');
    });
});
