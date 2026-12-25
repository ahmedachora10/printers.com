<?php

use App\Enums\Roles;
use App\Enums\StockMovementTypeEnum;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\InvoicePayment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductInvoice;
use App\Models\ProductUnit;
use App\Models\ServiceInvoice;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function paidProductInvoice(Branch $branch, User $user, array $overrides = []): ProductInvoice
{
    return ProductInvoice::create(array_merge([
        'invoice_number' => 'INV-TST-'.fake()->unique()->numberBetween(1, 999999),
        'branch_id' => $branch->id,
        'user_id' => $user->id,
        'subtotal' => 100,
        'vat_pct' => 15,
        'vat_amount' => 15,
        'total_amount' => 115,
        'status' => 'paid',
        'paid_at' => now(),
    ], $overrides));
}

function paidServiceInvoice(Branch $branch, User $user, array $overrides = []): ServiceInvoice
{
    return ServiceInvoice::create(array_merge([
        'invoice_number' => 'SINV-TST-'.fake()->unique()->numberBetween(1, 999999),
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
}

describe('Sales Report', function () {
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
            ->get(route('reports.sales'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('reports/sales/index')
                ->has('totals')
                ->has('byType')
                ->has('byDay')
                ->has('byEmployee')
                ->has('byPaymentMethod')
                ->where('isSuperAdmin', true));
    });

    it('lets an accountant view the report scoped to their branch', function () {
        $this->actingAs($this->accountant)
            ->get(route('reports.sales'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('isSuperAdmin', false));
    });

    it('forbids an employee from viewing the report', function () {
        $employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $employee->addRole(Roles::EMPLOYEE->value);

        $this->actingAs($employee)
            ->get(route('reports.sales'))
            ->assertForbidden();
    });

    it('forbids an agent from viewing the report', function () {
        $agent = User::factory()->create();
        $agent->addRole(Roles::AGENT->value);

        $this->actingAs($agent)
            ->get(route('reports.sales'))
            ->assertForbidden();
    });

    // ── AGGREGATION ────────────────────────────────────────────────

    it('totals realized revenue across product and service invoices', function () {
        paidProductInvoice($this->branch, $this->branchAdmin, ['subtotal' => 100, 'vat_amount' => 15, 'total_amount' => 115]);
        paidServiceInvoice($this->branch, $this->branchAdmin, ['subtotal' => 200, 'vat_amount' => 30, 'total_amount' => 230]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.invoiceCount', 2)
                ->where('totals.subtotal', 300)
                ->where('totals.vat', 45)
                ->where('totals.total', 345));
    });

    it('sums the discount columns into totals.discounts', function () {
        paidProductInvoice($this->branch, $this->branchAdmin, [
            'tier_discount_amount' => 5,
            'coupon_discount' => 3,
            'points_discount' => 2,
            'agent_discount' => 1,
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page->where('totals.discounts', 11));
    });

    it('excludes due and cancelled invoices', function () {
        paidProductInvoice($this->branch, $this->branchAdmin, ['total_amount' => 115]);
        paidProductInvoice($this->branch, $this->branchAdmin, ['status' => 'due', 'paid_at' => null, 'total_amount' => 500]);
        paidProductInvoice($this->branch, $this->branchAdmin, ['status' => 'cancelled', 'total_amount' => 900]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.invoiceCount', 1)
                ->where('totals.total', 115));
    });

    it('splits revenue by invoice type', function () {
        paidProductInvoice($this->branch, $this->branchAdmin, ['total_amount' => 115]);
        paidServiceInvoice($this->branch, $this->branchAdmin, ['total_amount' => 230]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(function ($page) {
                $byType = collect($page->toArray()['props']['byType']);
                expect($byType->firstWhere('type', 'product')['total'])->toEqual(115);
                expect($byType->firstWhere('type', 'service')['total'])->toEqual(230);

                return $page;
            });
    });

    it('groups revenue by payment method', function () {
        $cash = PaymentMethod::factory()->create(['name' => 'نقدًا']);
        paidProductInvoice($this->branch, $this->branchAdmin, ['payment_method_id' => $cash->id, 'total_amount' => 115]);
        paidServiceInvoice($this->branch, $this->branchAdmin, ['payment_method_id' => null, 'total_amount' => 230]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(function ($page) {
                $methods = collect($page->toArray()['props']['byPaymentMethod']);
                expect($methods->firstWhere('methodName', 'نقدًا')['total'])->toEqual(115);
                expect($methods->firstWhere('methodName', 'غير محدد')['total'])->toEqual(230);

                return $page;
            });
    });

    // ── SCOPING ────────────────────────────────────────────────────

    it('scopes a branch-admin to their own branch', function () {
        paidProductInvoice($this->branch, $this->branchAdmin, ['total_amount' => 115]);
        paidProductInvoice($this->otherBranch, $this->superAdmin, ['total_amount' => 900]);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.total', 115)
                ->where('byBranch', []));
    });

    it('lets a super-admin filter by branch', function () {
        paidProductInvoice($this->branch, $this->branchAdmin, ['total_amount' => 115]);
        paidProductInvoice($this->otherBranch, $this->superAdmin, ['total_amount' => 900]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales', ['branch' => $this->otherBranch->id]))
            ->assertInertia(fn ($page) => $page->where('totals.total', 900));
    });

    // Task 124 — two branches of three.
    it('lets a super-admin pick several branches at once', function () {
        $third = Branch::factory()->create();
        paidProductInvoice($this->branch, $this->branchAdmin, ['total_amount' => 115]);
        paidProductInvoice($this->otherBranch, $this->superAdmin, ['total_amount' => 900]);
        paidProductInvoice($third, $this->superAdmin, ['total_amount' => 50]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales', ['branch' => "{$this->branch->id},{$this->otherBranch->id}"]))
            ->assertInertia(fn ($page) => $page
                ->where('totals.total', 1015)
                ->has('byBranch', 2)
                ->where('filters.branch', "{$this->branch->id},{$this->otherBranch->id}"));
    });

    it('keeps an accountant on their branch whatever branches they send', function () {
        paidProductInvoice($this->branch, $this->branchAdmin, ['total_amount' => 115]);
        paidProductInvoice($this->otherBranch, $this->superAdmin, ['total_amount' => 900]);

        $this->actingAs($this->accountant)
            ->get(route('reports.sales', ['branch' => "{$this->branch->id},{$this->otherBranch->id}"]))
            ->assertInertia(fn ($page) => $page->where('totals.total', 115));
    });

    // ── FILTERS ────────────────────────────────────────────────────

    it('filters to product invoices only', function () {
        paidProductInvoice($this->branch, $this->branchAdmin, ['total_amount' => 115]);
        paidServiceInvoice($this->branch, $this->branchAdmin, ['total_amount' => 230]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales', ['type' => 'product']))
            ->assertInertia(fn ($page) => $page
                ->where('totals.total', 115)
                ->where('totals.invoiceCount', 1));
    });

    it('filters by paid_at date range', function () {
        paidProductInvoice($this->branch, $this->branchAdmin, ['paid_at' => now()->subMonths(3), 'total_amount' => 300]);
        paidProductInvoice($this->branch, $this->branchAdmin, ['paid_at' => now()->subDay(), 'total_amount' => 115]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales', [
                'from' => now()->subWeek()->toDateString(),
                'to' => now()->toDateString(),
            ]))
            ->assertInertia(fn ($page) => $page->where('totals.total', 115));
    });

    // ── TODAY DEFAULT & ZERO-FILLED DAYS ───────────────────────────

    it('defaults to today only when no date filter is given', function () {
        paidProductInvoice($this->branch, $this->branchAdmin, ['paid_at' => now()->subDay(), 'total_amount' => 500]);
        paidProductInvoice($this->branch, $this->branchAdmin, ['total_amount' => 115]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page->where('totals.total', 115)
                ->has('byDay', 1)
                ->where('byDay.0.date', now()->toDateString())
                ->where('defaultDate', now()->toDateString()));
    });

    it('keeps a zero row for every quiet day inside a filtered range', function () {
        paidProductInvoice($this->branch, $this->branchAdmin, ['paid_at' => now()->subDays(2), 'total_amount' => 115]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales', [
                'from' => now()->subDays(2)->toDateString(),
                'to' => now()->toDateString(),
            ]))
            ->assertInertia(fn ($page) => $page->has('byDay', 3)
                ->where('byDay.0.total', 115)
                ->where('byDay.1.total', 0)
                ->where('byDay.1.count', 0)
                ->where('byDay.2.date', now()->toDateString())
                ->where('byDay.2.total', 0));
    });

    // ── Refunds ──────────────────────────────────────────────────
    //
    // A refund is a negative collection event: it is subtracted from revenue and its sum is shown
    // separately. As for a fully returned invoice, its `returned` status takes it out of the report
    // altogether, so its refund is not subtracted on top of that.

    it('subtracts a partial refund from realized revenue', function () {
        $invoice = paidProductInvoice($this->branch, $this->branchAdmin); // total 115

        $this->actingAs($this->branchAdmin)->post(route('refunds.store'), [
            'source_type' => 'product',
            'invoice_id' => $invoice->id,
            'payment_method_id' => $invoice->payment_method_id ?? paymentMethodId($invoice->branch_id),
            'amount' => 15,
            'reason' => 'مرتجع جزئي',
        ])->assertRedirect();

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.total', 100)
                ->where('totals.refunds', 15)
                ->where('totals.invoiceCount', 1));
    });

    it('prorates a partial refund across subtotal and VAT', function () {
        $invoice = paidProductInvoice($this->branch, $this->branchAdmin); // 100 + 15 VAT = 115

        $this->actingAs($this->branchAdmin)->post(route('refunds.store'), [
            'source_type' => 'product',
            'invoice_id' => $invoice->id,
            'payment_method_id' => $invoice->payment_method_id ?? paymentMethodId($invoice->branch_id),
            'amount' => 57.5, // Half the invoice
            'reason' => 'نصف المبلغ',
        ])->assertRedirect();

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.subtotal', 50)
                ->where('totals.vat', 7.5)
                ->where('totals.total', 57.5));
    });

    it('nets a same-day full return to zero without subtracting it twice', function () {
        $invoice = paidProductInvoice($this->branch, $this->branchAdmin); // total 115

        $this->actingAs($this->branchAdmin)->post(route('refunds.store'), [
            'source_type' => 'product',
            'invoice_id' => $invoice->id,
            'payment_method_id' => $invoice->payment_method_id ?? paymentMethodId($invoice->branch_id),
            'amount' => 115,
            'reason' => 'مرتجع كامل',
        ])->assertRedirect();

        expect($invoice->fresh()->status->value)->toBe('returned');

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.total', 0)
                ->where('totals.subtotal', 0)
                ->where('totals.vat', 0)
                ->where('totals.refunds', 115)
                ->where('totals.invoiceCount', 1));
    });

    it('keeps a fully returned sale on its day and deducts the refund on the refund day', function () {
        // Task 172: a full refund used to drop the sale from its day through its `returned` status
        // and subtract nothing on the return day.
        $invoice = paidProductInvoice($this->branch, $this->branchAdmin, [
            'paid_at' => now()->subDays(5),
        ]);

        $this->actingAs($this->branchAdmin)->post(route('refunds.store'), [
            'source_type' => 'product',
            'invoice_id' => $invoice->id,
            'payment_method_id' => $invoice->payment_method_id ?? paymentMethodId($invoice->branch_id),
            'amount' => 115,
            'reason' => 'مرتجع كامل على بيع قديم',
        ])->assertRedirect();

        $day = fn ($date) => ['from' => $date->toDateString(), 'to' => $date->toDateString()];

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales', $day(now()->subDays(5))))
            ->assertInertia(fn ($page) => $page
                ->where('totals.total', 115)
                ->where('totals.refunds', 0)
                ->where('totals.invoiceCount', 1));

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales', $day(now())))
            ->assertInertia(fn ($page) => $page
                ->where('totals.total', -115)
                ->where('totals.vat', -15)
                ->where('totals.refunds', 115)
                ->where('totals.invoiceCount', 0));
    });

    it('dates the refund by the day the money went back, not the sale', function () {
        $invoice = paidProductInvoice($this->branch, $this->branchAdmin, [
            'paid_at' => now()->subDays(5),
        ]);

        $this->actingAs($this->branchAdmin)->post(route('refunds.store'), [
            'source_type' => 'product',
            'invoice_id' => $invoice->id,
            'payment_method_id' => $invoice->payment_method_id ?? paymentMethodId($invoice->branch_id),
            'amount' => 15,
            'reason' => 'مرتجع اليوم على بيع قديم',
        ])->assertRedirect();

        // A window holding the refund alone: negative revenue and an invoice count of zero — the
        // invoice was not sold in this period.
        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales', ['from' => now()->toDateString(), 'to' => now()->toDateString()]))
            ->assertInertia(fn ($page) => $page
                ->where('totals.total', -15)
                ->where('totals.refunds', 15)
                ->where('totals.invoiceCount', 0));

        // And a window holding the sale alone: the full revenue without a deduction.
        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales', [
                'from' => now()->subDays(5)->toDateString(),
                'to' => now()->subDays(5)->toDateString(),
            ]))
            ->assertInertia(fn ($page) => $page->where('totals.total', 115));
    });

    it('attributes the refund to the employee who raised the invoice', function () {
        $employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $employee->addRole(Roles::EMPLOYEE->value);

        $invoice = paidServiceInvoice($this->branch, $employee); // total 230

        $this->actingAs($this->branchAdmin)->post(route('refunds.store'), [
            'source_type' => 'service',
            'invoice_id' => $invoice->id,
            'payment_method_id' => $invoice->payment_method_id ?? paymentMethodId($invoice->branch_id),
            'amount' => 30,
            'reason' => 'مرتجع جزئي',
        ])->assertRedirect();

        $this->actingAs($this->superAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page
                ->has('byEmployee', 1)
                ->where('byEmployee.0.userId', $employee->id)
                ->where('byEmployee.0.total', 200));
    });

    // ── EXPENSES & CASH REMAINING (Tasks 87 and 97) ───────────────────
    //
    // Expenses are paid from the drawer: they are subtracted from what was collected in cash alone,
    // not from network or transfer.

    it('takes the expenses off the cash collected alone', function () {
        $cash = PaymentMethod::factory()->cash()->create(['name' => 'نقد ( كاش)']);
        $card = PaymentMethod::factory()->create(['name' => 'شبكة']);
        paidProductInvoice($this->branch, $this->branchAdmin, ['payment_method_id' => $cash->id, 'total_amount' => 1000]);
        paidProductInvoice($this->branch, $this->branchAdmin, ['payment_method_id' => $card->id, 'total_amount' => 500]);
        Expense::factory()->create([
            'branch_id' => $this->branch->id,
            'user_id' => $this->branchAdmin->id,
            'expense_category_id' => ExpenseCategory::factory(),
            'total' => 300,
            'date' => today()->toDateString(),
        ]);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(function ($page) {
                $page->where('byDay.0.total', 1500)
                    ->where('byDay.0.cash', 1000)
                    ->where('byDay.0.expenses', 300)
                    ->where('byDay.0.cashRemaining', 700)
                    ->where('totals.cash', 1000)
                    ->where('totals.expenses', 300)
                    ->where('totals.cashRemaining', 700);

                $methods = collect($page->toArray()['props']['byPaymentMethod']);
                expect($methods->firstWhere('methodName', 'نقد ( كاش)')['isCash'])->toBeTrue();
                expect($methods->firstWhere('methodName', 'شبكة')['isCash'])->toBeFalse();

                return $page;
            });
    });

    // Task 234 — the transfer expense on the row of the payment method linked to its bank account.
    it('books transfer expenses on the row of the bank account payment method', function () {
        $ahli = PaymentMethod::factory()->create(['name' => 'الأهلي 303']);
        $rajhi = PaymentMethod::factory()->create(['name' => 'الراجحي 209']);
        paidProductInvoice($this->branch, $this->branchAdmin, ['payment_method_id' => $ahli->id, 'total_amount' => 30]);

        $expense = fn (?int $methodId, float $total, string $source = 'company_transfer') => Expense::factory()->create([
            'branch_id' => $this->branch->id,
            'user_id' => $this->branchAdmin->id,
            'expense_category_id' => ExpenseCategory::factory(),
            'total' => $total,
            'paid_from' => $source,
            'bank_account_id' => $source === 'company_transfer'
                ? BankAccount::create(['branch_id' => $this->branch->id, 'name' => 'حساب', 'payment_method_id' => $methodId])->id
                : null,
            'date' => today()->toDateString(),
        ]);
        $expense($ahli->id, 100);
        // A method without collection in the period gets a zero row carrying its expense.
        $expense($rajhi->id, 60);
        // An unlinked account: in the total alone.
        $expense(null, 40);
        $expense(null, 15, 'cash_drawer');

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(function ($page) use ($ahli, $rajhi) {
                $rows = collect($page->toArray()['props']['byPaymentMethod'])->keyBy('methodId');

                expect($rows)->toHaveCount(2)
                    ->and($rows[$ahli->id]['transferExpenses'])->toEqual(100)
                    ->and($rows[$ahli->id]['total'])->toEqual(30)
                    ->and($rows[$rajhi->id]['transferExpenses'])->toEqual(60)
                    ->and($rows[$rajhi->id]['count'])->toBe(0)
                    ->and($page->toArray()['props']['totals']['transferExpenses'])->toEqual(200);

                return $page;
            });
    });

    // Task 110 — the client's two examples to the letter: cash alone is subtracted from cash.
    it('takes only cash-drawer expenses off the cash', function (string $source, int $cashExpenses, int $remaining) {
        $cash = PaymentMethod::factory()->cash()->create(['name' => 'نقد']);
        paidProductInvoice($this->branch, $this->branchAdmin, ['payment_method_id' => $cash->id, 'total_amount' => 100]);
        Expense::factory()->create([
            'branch_id' => $this->branch->id,
            'user_id' => $this->branchAdmin->id,
            'expense_category_id' => ExpenseCategory::factory(),
            'total' => 20,
            'paid_from' => $source,
            'date' => today()->toDateString(),
        ]);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.cash', 100)
                ->where('totals.expenses', 20)
                ->where('totals.cashExpenses', $cashExpenses)
                ->where('totals.cashRemaining', $remaining)
                ->where('byDay.0.expenses', 20)
                ->where('byDay.0.cashRemaining', $remaining));
    })->with([
        'نقد من الكاشير' => ['cash_drawer', 20, 80],
        'تحويل بنكي' => ['company_transfer', 0, 100],
    ]);

    // Task 119 — the client's example: total 480, cash expense 30, transfer expense 20 ⇒ 450 and
    // 460.
    it('takes each expense source off the total separately', function () {
        $cash = PaymentMethod::factory()->cash()->create(['name' => 'نقد']);
        $card = PaymentMethod::factory()->create(['name' => 'شبكة']);
        paidProductInvoice($this->branch, $this->branchAdmin, ['payment_method_id' => $cash->id, 'total_amount' => 115]);
        paidProductInvoice($this->branch, $this->branchAdmin, ['payment_method_id' => $card->id, 'total_amount' => 365]);
        foreach (['cash_drawer' => 30, 'company_transfer' => 20] as $source => $amount) {
            Expense::factory()->create([
                'branch_id' => $this->branch->id,
                'user_id' => $this->branchAdmin->id,
                'expense_category_id' => ExpenseCategory::factory(),
                'total' => $amount,
                'paid_from' => $source,
                'date' => today()->toDateString(),
            ]);
        }

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.total', 480)
                ->where('totals.cashExpenses', 30)
                ->where('totals.transferExpenses', 20)
                ->where('totals.cashRemaining', 85)
                ->where('totals.totalAfterCashExpenses', 450)
                ->where('totals.totalAfterTransferExpenses', 460)
                // Task 120 — the net: 480 − 50 = 430.
                ->where('totals.net', 430)
                ->where('byDay.0.net', 430));
    });

    it('counts a cash deposit as cash even when the rest was paid by card', function () {
        $cash = PaymentMethod::factory()->cash()->create(['name' => 'نقد']);
        $card = PaymentMethod::factory()->create(['name' => 'شبكة']);
        $invoice = paidServiceInvoice($this->branch, $this->branchAdmin, ['payment_method_id' => null, 'total_amount' => 230]);

        foreach ([[$cash, 50], [$card, 180]] as [$method, $amount]) {
            InvoicePayment::create([
                'invoice_id' => $invoice->id,
                'invoice_type' => ServiceInvoice::class,
                'branch_id' => $this->branch->id,
                'payment_method_id' => $method->id,
                'amount' => $amount,
                'paid_at' => now(),
                'recorded_by' => $this->branchAdmin->id,
            ]);
        }

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.total', 230)
                ->where('totals.cash', 50)
                ->where('totals.cashRemaining', 50));
    });

    it('takes a cash refund off the cash', function () {
        $cash = PaymentMethod::factory()->cash()->create(['name' => 'نقد']);
        $invoice = paidProductInvoice($this->branch, $this->branchAdmin, ['payment_method_id' => $cash->id]); // 115

        $this->actingAs($this->branchAdmin)->post(route('refunds.store'), [
            'source_type' => 'product',
            'invoice_id' => $invoice->id,
            'payment_method_id' => $invoice->payment_method_id ?? paymentMethodId($invoice->branch_id),
            'amount' => 15,
            'reason' => 'مرتجع جزئي',
        ])->assertRedirect();

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page->where('totals.cash', 100));
    });

    // Task 131 — the refund is subtracted from the method it was refunded with, on the day it was
    // made, not from the invoice's method.
    it('books a bank refund of yesterday\'s cash sale on the bank row today', function () {
        $cash = PaymentMethod::factory()->cash()->create(['name' => 'نقد']);
        $bank = PaymentMethod::factory()->create(['name' => 'تحويل بنكي']);
        $invoice = paidProductInvoice($this->branch, $this->branchAdmin, [
            'payment_method_id' => $cash->id,
            'paid_at' => now()->subDay(),
        ]); // 115

        $this->actingAs($this->branchAdmin)->post(route('refunds.store'), [
            'source_type' => 'product',
            'invoice_id' => $invoice->id,
            'payment_method_id' => $bank->id,
            'amount' => 15,
            'reason' => 'ردّ بالتحويل',
        ])->assertRedirect();

        $today = ['from' => now()->toDateString(), 'to' => now()->toDateString()];
        $this->actingAs($this->branchAdmin)
            ->get(route('reports.sales', $today))
            ->assertInertia(fn ($page) => $page
                ->has('byPaymentMethod', 1)
                ->where('byPaymentMethod.0.methodId', $bank->id)
                ->where('byPaymentMethod.0.total', -15)
                ->where('byPaymentMethod.0.refunds', 15)
                ->where('totals.cash', 0));

        $yesterday = ['from' => now()->subDay()->toDateString(), 'to' => now()->subDay()->toDateString()];
        $this->actingAs($this->branchAdmin)
            ->get(route('reports.sales', $yesterday))
            ->assertInertia(fn ($page) => $page
                ->where('totals.cash', 115)
                ->where('byPaymentMethod.0.refunds', 0));
    });

    it('keeps a refund of a deposit-paid invoice off the unspecified row', function () {
        $cash = PaymentMethod::factory()->cash()->create(['name' => 'نقد']);
        $invoice = paidProductInvoice($this->branch, $this->branchAdmin); // Its header has no method
        InvoicePayment::create([
            'invoice_id' => $invoice->id,
            'invoice_type' => ProductInvoice::class,
            'branch_id' => $this->branch->id,
            'payment_method_id' => $cash->id,
            'amount' => 115,
            'paid_at' => now(),
            'recorded_by' => $this->branchAdmin->id,
        ]);

        $this->actingAs($this->branchAdmin)->post(route('refunds.store'), [
            'source_type' => 'product',
            'invoice_id' => $invoice->id,
            'payment_method_id' => $cash->id,
            'amount' => 15,
            'reason' => 'مرتجع جزئي',
        ])->assertRedirect();

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page
                ->has('byPaymentMethod', 1)
                ->where('byPaymentMethod.0.methodId', $cash->id)
                ->where('byPaymentMethod.0.total', 100)
                ->where('byPaymentMethod.0.refunds', 15));
    });

    // Task 178 — the invoices under each method: an invoice created yesterday and approved today
    // appears in today's report with both its dates.
    it('lists the collection events under each payment method', function () {
        $cash = PaymentMethod::factory()->cash()->create(['name' => 'نقد']);
        $bank = PaymentMethod::factory()->create(['name' => 'تحويل بنكي']);
        $late = paidServiceInvoice($this->branch, $this->branchAdmin, ['payment_method_id' => $cash->id]); // 230
        $late->forceFill(['created_at' => now()->subDay()])->save();
        $refunded = paidProductInvoice($this->branch, $this->branchAdmin, ['payment_method_id' => $cash->id]); // 115

        $this->actingAs($this->branchAdmin)->post(route('refunds.store'), [
            'source_type' => 'product',
            'invoice_id' => $refunded->id,
            'payment_method_id' => $bank->id,
            'amount' => 15,
            'reason' => 'ردّ بالتحويل',
        ])->assertRedirect();

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page
                ->missing('methodInvoices')
                ->loadDeferredProps(fn ($page) => $page
                    ->has("methodInvoices.{$cash->id}", 2)
                    ->has("methodInvoices.{$bank->id}", 1)
                    ->where("methodInvoices.{$bank->id}.0.kind", 'مرتجع')
                    ->where("methodInvoices.{$bank->id}.0.total", -15)
                    ->where("methodInvoices.{$bank->id}.0.invoiceId", $refunded->id)
                    ->where("methodInvoices.{$bank->id}.0.invoiceType", 'product')
                    ->where('methodInvoices', function ($groups) use ($cash, $late) {
                        $cashRows = collect($groups[$cash->id]);
                        $lateRow = $cashRows->where('invoiceType', 'service')->firstWhere('invoiceId', $late->id);

                        // The sum of the method's rows = its figure in byPaymentMethod.
                        return $cashRows->sum('total') == 345
                            && str_starts_with($lateRow['invoiceCreatedAt'], now()->subDay()->toDateString())
                            && str_starts_with($lateRow['paidAt'], now()->toDateString());
                    })));
    });

    it('requires the refund method', function () {
        $invoice = paidProductInvoice($this->branch, $this->branchAdmin);

        $this->actingAs($this->branchAdmin)->post(route('refunds.store'), [
            'source_type' => 'product',
            'invoice_id' => $invoice->id,
            'amount' => 15,
            'reason' => 'بلا طريقة',
        ])->assertSessionHasErrors('payment_method_id');
    });

    it('shows a day with expenses and no sales, with a negative remaining', function () {
        Expense::factory()->create([
            'branch_id' => $this->branch->id,
            'user_id' => $this->branchAdmin->id,
            'expense_category_id' => ExpenseCategory::factory(),
            'total' => 60,
            'date' => today()->toDateString(),
        ]);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page
                ->has('byDay', 1)
                ->where('byDay.0.total', 0)
                ->where('byDay.0.expenses', 60)
                ->where('byDay.0.cashRemaining', -60));
    });

    it('ignores a soft-deleted expense', function () {
        $expense = Expense::factory()->create([
            'branch_id' => $this->branch->id,
            'user_id' => $this->branchAdmin->id,
            'expense_category_id' => ExpenseCategory::factory(),
            'total' => 25,
            'date' => today()->toDateString(),
        ]);
        $expense->delete();

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page->where('totals.expenses', 0));
    });

    it('never counts an expense of another branch for a branch admin', function () {
        Expense::factory()->create([
            'branch_id' => $this->otherBranch->id,
            'user_id' => $this->branchAdmin->id,
            'expense_category_id' => ExpenseCategory::factory(),
            'total' => 500,
            'date' => today()->toDateString(),
        ]);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page->where('totals.expenses', 0));
    });

    it('leaves incoming stock value out of the expenses column', function () {
        // The daily report groups these under "purchases"; here "expenses" = the expenses table
        // alone, or else two reports would show two different figures for the same day.
        $product = Product::factory()->create([
            'branch_id' => $this->branch->id,
            'category_id' => ProductCategory::factory(),
            'unit_id' => ProductUnit::factory(),
        ]);

        StockMovement::create([
            'product_id' => $product->id,
            'branch_id' => $this->branch->id,
            'type' => StockMovementTypeEnum::PURCHASE_IN,
            'qty' => 10,
            'unit_cost' => 30,
            'created_by' => $this->branchAdmin->id,
        ]);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page->where('totals.expenses', 0));
    });

    // ── EXPORT ─────────────────────────────────────────────────────

    it('exports the report as an xlsx download', function () {
        paidProductInvoice($this->branch, $this->branchAdmin);

        $response = $this->actingAs($this->superAdmin)->get(route('reports.sales.export'));

        $response->assertOk();
        expect($response->headers->get('content-disposition'))->toContain('.xlsx');
    });
});
