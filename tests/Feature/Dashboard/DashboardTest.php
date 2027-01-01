<?php

use App\Enums\Roles;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\CommissionLedger;
use App\Models\IncentivePlan;
use App\Models\InvoicePayment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductInvoice;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceLine;
use App\Models\ServiceTemplate;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function dashProductInvoice(Branch $branch, User $user, array $overrides = []): ProductInvoice
{
    return ProductInvoice::create(array_merge([
        'invoice_number' => 'INV-DSH-'.fake()->unique()->numberBetween(1, 999999),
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

function dashServiceInvoice(Branch $branch, User $user, array $overrides = []): ServiceInvoice
{
    return ServiceInvoice::create(array_merge([
        'invoice_number' => 'SINV-DSH-'.fake()->unique()->numberBetween(1, 999999),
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

describe('Dashboard', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->addRole(Roles::SUPER_ADMIN->value);

        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch = Branch::factory()->create(['owner_id' => $this->branchAdmin->id]);
        $this->branchAdmin->update(['branch_id' => $this->branch->id]);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);

        $this->otherBranch = Branch::factory()->create();
    });

    // ── ACCESS ─────────────────────────────────────────────────────

    it('renders the dashboard for a super-admin', function () {
        $this->actingAs($this->superAdmin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('dashboard')
                ->has('kpis')
                ->has('recentInvoices')
                ->has('topServices')
                ->where('scope.isSuper', true));
    });

    it('redirects an agent to their portal', function () {
        $agent = User::factory()->create();
        $agent->addRole(Roles::AGENT->value);

        $this->actingAs($agent)
            ->get(route('dashboard'))
            ->assertRedirect(route('agent-portal.index'));
    });

    it('hides the low-stock tile for employees', function () {
        $this->actingAs($this->employee)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('scope.isEmployee', true)
                ->where('kpis.lowStockCount', null));
    });

    // ── KPIs ───────────────────────────────────────────────────────

    it('totals today and month sales from paid invoices', function () {
        // Mid-month: on the 1st, the second invoice would be paid tomorrow.
        $this->travelTo(now()->startOfMonth()->addDays(14)->setTime(12, 0));

        dashProductInvoice($this->branch, $this->branchAdmin, ['paid_at' => now(), 'total_amount' => 115]);
        dashServiceInvoice($this->branch, $this->branchAdmin, ['paid_at' => now()->startOfMonth()->addDay(), 'total_amount' => 230]);

        $this->actingAs($this->branchAdmin)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('kpis.todaySales', 115)
                ->where('kpis.monthSales', 345));
    });

    it('excludes non-today invoices from today sales', function () {
        dashProductInvoice($this->branch, $this->branchAdmin, ['paid_at' => now()->subDays(10), 'total_amount' => 500]);

        $this->actingAs($this->branchAdmin)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('kpis.todaySales', 0));
    });

    it('sums outstanding due invoices', function () {
        dashProductInvoice($this->branch, $this->branchAdmin, ['status' => 'due', 'paid_at' => null, 'total_amount' => 400]);
        dashProductInvoice($this->branch, $this->branchAdmin, ['status' => 'paid', 'total_amount' => 115]);

        $this->actingAs($this->branchAdmin)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('kpis.outstandingDue', 400));
    });

    it('sums unpaid commissions from the ledger', function () {
        CommissionLedger::factory()->create(['branch_id' => $this->branch->id, 'user_id' => $this->employee->id, 'amount' => 60, 'paid_at' => null]);
        CommissionLedger::factory()->create(['branch_id' => $this->branch->id, 'user_id' => $this->employee->id, 'amount' => 40, 'paid_at' => now()]);

        $this->actingAs($this->branchAdmin)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('kpis.pendingCommissions', 60));
    });

    it('counts products at or below minimum stock', function () {
        Product::factory()->create(['branch_id' => $this->branch->id, 'current_stock' => 0, 'min_stock_level' => 5, 'is_active' => true]);
        Product::factory()->create(['branch_id' => $this->branch->id, 'current_stock' => 50, 'min_stock_level' => 5, 'is_active' => true]);

        $this->actingAs($this->branchAdmin)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('kpis.lowStockCount', 1));
    });

    // ── SCOPING ────────────────────────────────────────────────────

    it('scopes a branch-admin to their own branch', function () {
        dashProductInvoice($this->branch, $this->branchAdmin, ['total_amount' => 115]);
        dashProductInvoice($this->otherBranch, $this->superAdmin, ['total_amount' => 900]);

        $this->actingAs($this->branchAdmin)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('kpis.todaySales', 115));
    });

    // Task 128 — the branch filter for the super admin.
    it('lets a super-admin narrow the dashboard to chosen branches', function () {
        $third = Branch::factory()->create();
        dashProductInvoice($this->branch, $this->branchAdmin, ['total_amount' => 115]);
        dashProductInvoice($this->otherBranch, $this->superAdmin, ['total_amount' => 900]);
        dashProductInvoice($third, $this->superAdmin, ['total_amount' => 50]);

        $this->actingAs($this->superAdmin)
            ->get(route('dashboard', ['branch' => "{$this->branch->id},{$third->id}"]))
            ->assertInertia(fn ($page) => $page
                ->where('kpis.todaySales', 165)
                ->where('filters.branch', "{$this->branch->id},{$third->id}")
                ->has('branches', 3));
    });

    it('keeps a branch-admin on their branch whatever branch they send', function () {
        dashProductInvoice($this->branch, $this->branchAdmin, ['total_amount' => 115]);
        dashProductInvoice($this->otherBranch, $this->superAdmin, ['total_amount' => 900]);

        $this->actingAs($this->branchAdmin)
            ->get(route('dashboard', ['branch' => $this->otherBranch->id]))
            ->assertInertia(fn ($page) => $page
                ->where('kpis.todaySales', 115)
                ->where('branches', []));
    });

    it('scopes an employee to their own sales', function () {
        $coworker = User::factory()->create(['branch_id' => $this->branch->id]);
        $coworker->addRole(Roles::EMPLOYEE->value);

        dashServiceInvoice($this->branch, $this->employee, ['total_amount' => 230]);
        dashServiceInvoice($this->branch, $coworker, ['total_amount' => 900]);

        // Employees have no today-sales tile; their month tile is their own only.
        $this->actingAs($this->employee)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('kpis.todaySales', null)
                ->where('kpis.monthSales', 230));
    });

    // Tasks 202 and 204 — a partial payment by its amount, and the helper's share is theirs, not
    // the invoice owner's.
    it('counts partial payments and splits the helper share on the employee month tile', function () {
        $helper = User::factory()->create(['branch_id' => $this->branch->id]);
        $helper->addRole(Roles::EMPLOYEE->value);

        $invoice = dashServiceInvoice($this->branch, $this->employee, [
            'subtotal' => 869.57, 'vat_amount' => 130.43, 'total_amount' => 1000,
            'status' => 'partially_paid', 'paid_at' => null,
        ]);
        InvoicePayment::create([
            'invoice_type' => ServiceInvoice::class, 'invoice_id' => $invoice->id, 'branch_id' => $this->branch->id,
            'amount' => 500, 'paid_at' => now(), 'recorded_by' => $this->branchAdmin->id,
        ]);
        // 260.87 net = 300 including VAT = 30% of the invoice.
        $invoice->helpers()->create([
            'user_id' => $helper->id, 'branch_service_id' => BranchService::query()->insertGetId(['branch_id' => $this->branch->id, 'service_template_id' => ServiceTemplate::factory()->create()->id, 'base_commission_pct' => 0, 'max_discount_pct' => 0, 'is_active' => true]), 'service_name' => 'x',
            'share_type' => 'percentage', 'share_value' => 30, 'share_net' => 260.87,
        ]);

        $this->actingAs($this->employee)->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('kpis.monthSales', 350));
        $this->actingAs($helper)->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('kpis.monthSales', 150));
        $this->actingAs($this->branchAdmin)->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('kpis.monthSales', 500));
    });

    // ── LISTS ──────────────────────────────────────────────────────

    it('returns the most recent invoices with type and status', function () {
        dashProductInvoice($this->branch, $this->branchAdmin, ['total_amount' => 115]);

        $this->actingAs($this->branchAdmin)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('recentInvoices.0.type', 'product')
                ->where('recentInvoices.0.status', 'paid')
                ->has('recentInvoices.0.invoiceNumber'));
    });

    // ── CHARTS (per-role datasets) ─────────────────────────────────

    it('exposes a 30-day revenue trend with today as the last point', function () {
        dashServiceInvoice($this->branch, $this->branchAdmin, ['paid_at' => now(), 'total_amount' => 230]);

        $this->actingAs($this->branchAdmin)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->has('revenueTrend', 30)
                ->where('revenueTrend.29.service', 230));
    });

    it('splits sales by type for managers but hides it from employees', function () {
        dashProductInvoice($this->branch, $this->branchAdmin, ['total_amount' => 115]);
        dashServiceInvoice($this->branch, $this->branchAdmin, ['total_amount' => 230]);

        $this->actingAs($this->branchAdmin)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('salesByType.product', 115)
                ->where('salesByType.service', 230));

        $this->actingAs($this->employee)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('salesByType', null)
                ->where('paymentMethods', null));
    });

    it('breaks down payment methods for managers', function () {
        $cash = PaymentMethod::factory()->create(['name' => 'نقدًا']);
        dashProductInvoice($this->branch, $this->branchAdmin, ['payment_method_id' => $cash->id, 'total_amount' => 115]);

        $this->actingAs($this->branchAdmin)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('paymentMethods.0.name', 'نقدًا')
                ->where('paymentMethods.0.total', 115));
    });

    // Task 117 — the "unspecified" slice was real money whose method got lost: an invoice settled
    // by payments has its method on its rows, not on its header.
    it('splits an invoice settled by two deposits across both their methods', function () {
        $cash = PaymentMethod::factory()->create(['name' => 'نقدًا']);
        $transfer = PaymentMethod::factory()->create(['name' => 'تحويل']);

        // Its header has no method — as RecordInvoicePaymentAction::settle leaves it.
        $invoice = dashServiceInvoice($this->branch, $this->branchAdmin, [
            'payment_method_id' => null,
            'total_amount' => 230,
        ]);

        foreach ([[$cash, 100], [$transfer, 130]] as [$method, $amount]) {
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
            ->get(route('dashboard'))
            ->assertInertia(function ($page) {
                $methods = collect($page->toArray()['props']['paymentMethods'])
                    ->pluck('total', 'name');

                // Inertia sends 130.0 down as 130 in the JSON, so toEqual, not toBe.
                expect($methods->get('تحويل'))->toEqual(130)
                    ->and($methods->get('نقدًا'))->toEqual(100)
                    ->and($methods->keys())->not->toContain('غير محدد (فواتير قديمة)');
            });
    });

    // Task 283 — the refund is subtracted by the method it was refunded with, so the chart matches
    // the sales card.
    it('nets refunds out of the method the money went back by, matching the sales card', function () {
        $cash = PaymentMethod::factory()->create(['name' => 'نقدًا']);
        $network = PaymentMethod::factory()->create(['name' => 'شبكة']);
        $sale = dashProductInvoice($this->branch, $this->branchAdmin, ['payment_method_id' => $network->id, 'total_amount' => 115]);
        dashServiceInvoice($this->branch, $this->branchAdmin, ['payment_method_id' => $cash->id, 'total_amount' => 230]);
        $refund = fn (float $amount) => Refund::create([
            'branch_id' => $this->branch->id, 'user_id' => $this->branchAdmin->id, 'source_type' => 'product',
            'invoice_id' => $sale->id, 'invoice_type' => ProductInvoice::class,
            'amount' => $amount, 'reason' => 'مرتجع', 'payment_method_id' => $cash->id,
        ]);
        $refund(15);
        $refund(40)->delete(); // It was undone: it has no effect.

        $this->actingAs($this->branchAdmin)
            ->get(route('dashboard'))
            ->assertInertia(function ($page) {
                $props = $page->toArray()['props'];
                $methods = collect($props['paymentMethods'])->pluck('total', 'name');

                expect($methods->all())->toEqual(['نقدًا' => 215, 'شبكة' => 115])
                    ->and($props['kpis']['todaySales'])->toEqual($methods->sum());
            });
    });

    it('keeps a payment-less legacy invoice visible under a labelled slice', function () {
        dashProductInvoice($this->branch, $this->branchAdmin, [
            'payment_method_id' => null,
            'total_amount' => 115,
        ]);

        $this->actingAs($this->branchAdmin)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('paymentMethods.0.name', 'غير محدد (فواتير قديمة)')
                ->where('paymentMethods.0.total', 115));
    });

    it('counts an invoice paid at the till once, not twice', function () {
        $cash = PaymentMethod::factory()->create(['name' => 'نقدًا']);

        $invoice = dashProductInvoice($this->branch, $this->branchAdmin, [
            'payment_method_id' => $cash->id,
            'total_amount' => 115,
        ]);

        // A single payment of the full amount: counted from its row, not from the invoice header as
        // well.
        InvoicePayment::create([
            'invoice_id' => $invoice->id,
            'invoice_type' => ProductInvoice::class,
            'branch_id' => $this->branch->id,
            'payment_method_id' => $cash->id,
            'amount' => 115,
            'paid_at' => now(),
            'recorded_by' => $this->branchAdmin->id,
        ]);

        $this->actingAs($this->branchAdmin)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->has('paymentMethods', 1)
                ->where('paymentMethods.0.total', 115));
    });

    it('shows an employee their incentive progress when a plan exists', function () {
        IncentivePlan::create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'period_month' => now()->month,
            'period_year' => now()->year,
            'target_amount' => 1000,
            'bonus_type' => 'fixed',
            'bonus_value' => 200,
            'achieved_amount' => 500,
            'status' => 'active',
        ]);

        $this->actingAs($this->employee)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('incentive.pct', 50)
                ->where('incentive.bonus', 200)
                ->where('incentive.target', 1000));
    });

    it('returns a null incentive when the employee has no plan', function () {
        $this->actingAs($this->employee)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('incentive', null));
    });

    it('gives an accountant finance data but no commissions, low stock or incentive', function () {
        $accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $accountant->addRole(Roles::ACCOUNTANT->value);

        dashServiceInvoice($this->branch, $accountant, ['total_amount' => 230]);

        $this->actingAs($accountant)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('kpis.todaySales', 230)
                ->where('kpis.pendingCommissions', null)
                ->where('kpis.lowStockCount', null)
                ->where('incentive', null)
                ->has('salesByType'));
    });

    it('ranks top services this month by revenue', function () {
        $invoice = dashServiceInvoice($this->branch, $this->branchAdmin);
        ServiceInvoiceLine::create([
            'invoice_id' => $invoice->id,
            'service_name' => 'تصميم شعار',
            'qty' => 1,
            'unit_price' => 300,
            'discount_pct' => 0,
            'subtotal' => 300,
            'commission_pct' => 0,
            'commission_amount' => 0,
        ]);
        ServiceInvoiceLine::create([
            'invoice_id' => $invoice->id,
            'service_name' => 'طباعة',
            'qty' => 1,
            'unit_price' => 100,
            'discount_pct' => 0,
            'subtotal' => 100,
            'commission_pct' => 0,
            'commission_amount' => 0,
        ]);

        $this->actingAs($this->branchAdmin)
            ->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page
                ->where('topServices.0.name', 'تصميم شعار')
                ->where('topServices.0.total', 300)
                ->where('topServices.1.name', 'طباعة'));
    });
});
