<?php

use App\Enums\Roles;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\CommissionLedger;
use App\Models\InvoicePayment;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceHelper;
use App\Models\ServiceInvoiceLine;
use App\Models\ServiceTemplate;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A service line for the report; and `agent_commission_amount` (if present) becomes a commission
 * owner with that amount on the line — Task 251 moved the commission from the line's column to its
 * own rows.
 */
function reportServiceLine(array $attrs): ServiceInvoiceLine
{
    $agentAmount = $attrs['agent_commission_amount'] ?? null;
    $line = ServiceInvoiceLine::create(array_diff_key($attrs, ['agent_commission_amount' => true]));

    if ($agentAmount !== null) {
        $line->lineAgents()->create([
            'agent_id' => User::factory()->create()->id,
            'commission_type' => 'fixed',
            'commission_value' => $agentAmount,
            'commission_amount' => $agentAmount,
        ]);
    }

    return $line;
}

/**
 * Create a commission ledger entry backed by a real service invoice line so the
 * report's drill-down join resolves it.
 */
function ledgerLine(User $user, Branch $branch, array $ledger = [], array $lineOverrides = []): CommissionLedger
{
    $invoice = ServiceInvoice::create([
        'invoice_number' => 'SINV-TST-'.fake()->unique()->numberBetween(1, 999999),
        'branch_id' => $branch->id,
        'user_id' => $user->id,
        'subtotal' => 100,
        'vat_pct' => 15,
        'vat_amount' => 15,
        'total_amount' => 115,
        'employee_commission' => 10,
        'status' => 'paid',
        // A paid invoice always carries paid_at in the real flow, and the "for commissions" column
        // reads the range off it.
        'paid_at' => now(),
    ]);

    $line = reportServiceLine(array_merge([
        'invoice_id' => $invoice->id,
        'service_name' => 'طباعة',
        'qty' => 1,
        'unit_price' => 100,
        'discount_pct' => 0,
        'subtotal' => 100,
        'commission_pct' => 10,
        'commission_amount' => 10,
    ], $lineOverrides));

    return CommissionLedger::factory()->create(array_merge([
        'user_id' => $user->id,
        'branch_id' => $branch->id,
        'invoice_line_id' => $line->id,
        'invoice_line_type' => ServiceInvoiceLine::class,
    ], $ledger));
}

describe('Employee Commission Report', function () {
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
        $this->otherEmployee = User::factory()->create(['branch_id' => $this->otherBranch->id]);
        $this->otherEmployee->addRole(Roles::EMPLOYEE->value);
    });

    // ── ACCESS ─────────────────────────────────────────────────────

    it('lets a super-admin view the report', function () {
        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('reports/commissions/index')
                ->has('summary')
                ->has('lines')
                ->has('totals')
                ->where('isSuperAdmin', true));
    });

    it('lets an employee view the report', function () {
        $this->actingAs($this->employee)
            ->get(route('reports.commissions'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('isSuperAdmin', false)->where('isEmployee', true));
    });

    it('flags only an employee for the المحصّل card (task 211)', function () {
        $this->actingAs($this->branchAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page->where('isEmployee', false));
    });

    it('forbids an agent from viewing the report', function () {
        $agent = User::factory()->create();
        $agent->addRole(Roles::AGENT->value);

        $this->actingAs($agent)
            ->get(route('reports.commissions'))
            ->assertForbidden();
    });

    // ── AGGREGATION ────────────────────────────────────────────────

    it('aggregates earned, paid and pending per employee', function () {
        ledgerLine($this->employee, $this->branch, ['amount' => 100, 'paid_at' => now()]);
        ledgerLine($this->employee, $this->branch, ['amount' => 40, 'is_tahazir' => true, 'paid_at' => null]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.earned', 140)
                ->where('totals.paid', 100)
                ->where('totals.pending', 40)
                ->where('summary.0.pending', 40)
                ->where('summary.0.lineCount', 2));
    });

    it('returns line-level detail resolved to the invoice', function () {
        ledgerLine($this->employee, $this->branch, ['amount' => 55], ['service_name' => 'تصميم شعار']);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.lineCount', 1)
                ->where('lines.0.serviceName', 'تصميم شعار')
                ->where('lines.0.amount', 55)
                ->where('lines.0.invoiceStatus', 'paid')
                ->has('lines.0.invoiceNumber'));
    });

    it('surfaces the invoice approval status on each detail line', function () {
        ledgerLine($this->employee, $this->branch, ['amount' => 20]);
        $cancelled = ledgerLine($this->employee, $this->branch, ['amount' => 30]);

        // Flip the second line's invoice to cancelled to prove the column tracks
        // the invoice's real approval state, not the commission-payout state.
        ServiceInvoiceLine::find($cancelled->invoice_line_id)->invoice->update(['status' => 'cancelled']);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.lineCount', 2)
                ->where('lines', fn ($lines) => collect($lines)->pluck('invoiceStatus')->sort()->values()->all() === ['cancelled', 'paid'])
            );
    });

    // Task 206 — the helper's share is revenue for them, not a separate negative, and the invoice
    // is counted for them and once for the company.
    it('credits a helper with their share of the revenue and the invoice', function () {
        $helper = User::factory()->create(['branch_id' => $this->branch->id]);
        $helper->addRole(Roles::EMPLOYEE->value);

        $owner = ledgerLine($this->employee, $this->branch);
        $invoice = ServiceInvoiceLine::findOrFail($owner->invoice_line_id)->invoice;
        // 50 net = 57.50 including VAT = half the invoice (115).
        $share = $invoice->helpers()->create([
            'user_id' => $helper->id, 'branch_service_id' => BranchService::query()->insertGetId(['branch_id' => $this->branch->id, 'service_template_id' => ServiceTemplate::factory()->create()->id, 'base_commission_pct' => 0, 'max_discount_pct' => 0, 'is_active' => true]), 'service_name' => 'تصميم',
            'share_type' => 'amount', 'share_value' => 57.5, 'share_net' => 50,
        ]);
        CommissionLedger::factory()->create([
            'user_id' => $helper->id, 'branch_id' => $this->branch->id, 'amount' => 13.04,
            'invoice_line_id' => $share->id, 'invoice_line_type' => ServiceInvoiceHelper::class,
        ]);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.commissions', ['employee' => $helper->id]))
            ->assertInertia(fn ($page) => $page
                ->where('totals.revenue', 57.5)
                ->where('totals.invoiceCount', 1)
                ->where('totals.netRevenue', 44.46));

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.revenue', 115)
                ->where('totals.invoiceCount', 1)
                ->where('summary', fn ($rows) => collect($rows)->pluck('revenue', 'userId')->all()
                    == [$this->employee->id => 57.5, $helper->id => 57.5]));
    });

    // ── RETURNED INVOICES (Task 10) ────────────────────────────────

    it('drops the unpaid commission of a returned invoice from المستحق, whatever the window', function () {
        $kept = ledgerLine($this->employee, $this->branch, ['amount' => 20]);
        $returned = ledgerLine($this->employee, $this->branch, ['amount' => 30]);

        // The reversal row a return writes lands on the day of the return, which
        // may be well outside the window under review — so netting alone is not
        // enough and the earning row itself has to stop counting.
        ServiceInvoiceLine::find($returned->invoice_line_id)->invoice->update(['status' => 'returned']);
        CommissionLedger::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'invoice_line_id' => $returned->invoice_line_id,
            'invoice_line_type' => ServiceInvoiceLine::class,
            'amount' => -30,
            'earned_at' => now()->addDays(3),
            'paid_at' => null,
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.earned', 20)
                ->where('totals.pending', 20)
                ->where('summary.0.earned', 20)
                ->where('summary.0.pending', 20)
                ->where('summary.0.lineCount', 1)
                // The row itself stays on show, flagged, so the gap is explained.
                ->where('lines', fn ($lines) => collect($lines)->pluck('invoiceStatus')->sort()->values()->all() === ['paid', 'returned'])
                ->where('lines', fn ($lines) => (float) collect($lines)->firstWhere('id', $kept->id)['amount'] === 20.0));
    });

    it('keeps commission that was already paid out on an invoice that was later returned', function () {
        $paid = ledgerLine($this->employee, $this->branch, ['amount' => 40, 'paid_at' => now()]);

        ServiceInvoiceLine::find($paid->invoice_line_id)->invoice->update(['status' => 'returned']);

        // That money left the till and is never clawed back (M14), so it must stay in "paid out" —
        // only the outstanding side of a return disappears.
        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.earned', 40)
                ->where('totals.paid', 40)
                ->where('totals.pending', 0));
    });

    it('lists only returned rows when filtering by the مرتجعة status', function () {
        ledgerLine($this->employee, $this->branch, ['amount' => 20]);
        $returned = ledgerLine($this->employee, $this->branch, ['amount' => 30]);

        ServiceInvoiceLine::find($returned->invoice_line_id)->invoice->update(['status' => 'returned']);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions', ['status' => 'returned']))
            ->assertInertia(fn ($page) => $page
                ->where('totals.lineCount', 1)
                ->where('lines.0.invoiceStatus', 'returned')
                ->where('lines.0.amount', 30)
                ->where('filters.status', 'returned'));
    });

    it('rejects an unknown status filter', function () {
        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions', ['status' => 'refunded']))
            ->assertSessionHasErrors('status');
    });

    // ── SCOPING ────────────────────────────────────────────────────

    it('scopes an employee to only their own rows', function () {
        $coworker = User::factory()->create(['branch_id' => $this->branch->id]);
        $coworker->addRole(Roles::EMPLOYEE->value);

        ledgerLine($this->employee, $this->branch, ['amount' => 30]);
        ledgerLine($coworker, $this->branch, ['amount' => 70]);

        $this->actingAs($this->employee)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->where('totals.earned', 30)
                ->has('summary', 1)
                ->where('summary.0.userId', $this->employee->id));
    });

    it('scopes a branch-admin to their own branch', function () {
        ledgerLine($this->employee, $this->branch, ['amount' => 30]);
        ledgerLine($this->otherEmployee, $this->otherBranch, ['amount' => 90]);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page->where('totals.earned', 30));
    });

    it('lets a super-admin filter by branch', function () {
        ledgerLine($this->employee, $this->branch, ['amount' => 30]);
        ledgerLine($this->otherEmployee, $this->otherBranch, ['amount' => 90]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions', ['branch' => $this->otherBranch->id]))
            ->assertInertia(fn ($page) => $page->where('totals.earned', 90));
    });

    // ── FILTERS ────────────────────────────────────────────────────

    it('sums several picked branches and employees, leaving the rest out (task 246)', function () {
        $third = Branch::factory()->create();
        $thirdEmployee = User::factory()->create(['branch_id' => $third->id]);
        ledgerLine($this->employee, $this->branch, ['amount' => 30]);
        ledgerLine($this->otherEmployee, $this->otherBranch, ['amount' => 90]);
        ledgerLine($thirdEmployee, $third, ['amount' => 500]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions', ['branch' => "{$this->branch->id},{$this->otherBranch->id}"]))
            ->assertInertia(fn ($page) => $page
                ->where('totals.earned', 120)
                ->where('filters.branch', "{$this->branch->id},{$this->otherBranch->id}"));

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions', ['employee' => "{$this->employee->id},{$thirdEmployee->id}"]))
            ->assertInertia(fn ($page) => $page->where('totals.earned', 530));
    });

    it('keeps an employee on their own rows whatever employee list they send', function () {
        ledgerLine($this->employee, $this->branch, ['amount' => 30]);
        ledgerLine($this->otherEmployee, $this->otherBranch, ['amount' => 90]);

        $this->actingAs($this->employee)
            ->get(route('reports.commissions', ['employee' => "{$this->employee->id},{$this->otherEmployee->id}"]))
            ->assertInertia(fn ($page) => $page->where('totals.earned', 30));
    });

    it('filters by status pending', function () {
        ledgerLine($this->employee, $this->branch, ['amount' => 30, 'paid_at' => now()]);
        ledgerLine($this->employee, $this->branch, ['amount' => 45, 'paid_at' => null]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions', ['status' => 'pending']))
            ->assertInertia(fn ($page) => $page->where('totals.earned', 45));
    });

    it('filters by earned_at date range', function () {
        ledgerLine($this->employee, $this->branch, ['amount' => 30, 'earned_at' => now()->subMonths(3)]);
        ledgerLine($this->employee, $this->branch, ['amount' => 45, 'earned_at' => now()->subDay()]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions', [
                'from' => now()->subWeek()->toDateString(),
                'to' => now()->toDateString(),
            ]))
            ->assertInertia(fn ($page) => $page->where('totals.earned', 45));
    });

    // ── TODAY DEFAULT & PER-DAY BREAKDOWN ──────────────────────────

    it('defaults to today only when no date filter is given', function () {
        ledgerLine($this->employee, $this->branch, ['amount' => 30, 'earned_at' => now()->subDay()]);
        ledgerLine($this->employee, $this->branch, ['amount' => 45]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page->where('totals.earned', 45)
                ->has('byDay', 1)
                ->where('byDay.0.date', now()->toDateString())
                ->where('byDay.0.earned', 45)
                ->where('defaultDate', now()->toDateString()));
    });

    it('lists today with zeroes when no commission was earned at all', function () {
        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page->has('byDay', 1)
                ->where('byDay.0.date', now()->toDateString())
                ->where('byDay.0.earned', 0)
                ->where('byDay.0.lineCount', 0));
    });

    it('keeps a zero row for every quiet day inside a filtered range', function () {
        ledgerLine($this->employee, $this->branch, ['amount' => 30, 'earned_at' => now()->subDays(2)]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions', [
                'from' => now()->subDays(2)->toDateString(),
                'to' => now()->toDateString(),
            ]))
            ->assertInertia(fn ($page) => $page->has('byDay', 3)
                ->where('byDay.0.earned', 30)
                ->where('byDay.1.earned', 0)
                ->where('byDay.2.date', now()->toDateString())
                ->where('byDay.2.earned', 0));
    });

    // ── AGENT LINE COMMISSIONS ("for commissions") ────────────────────────

    it('sums agent line-commissions per employee without touching their own total', function () {
        ledgerLine($this->employee, $this->branch, ['amount' => 30], ['agent_commission_amount' => 12.5]);
        ledgerLine($this->employee, $this->branch, ['amount' => 20], ['agent_commission_amount' => 7.5]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->where('summary.0.earned', 50)
                ->where('summary.0.lineCommission', 20)
                ->where('totals.earned', 50)
                ->where('totals.lineCommission', 20));
    });

    it('reports the line commission on the matching drill-down row and daily total', function () {
        ledgerLine($this->employee, $this->branch, ['amount' => 30], ['agent_commission_amount' => 12.5]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->where('lines.0.lineCommission', 12.5)
                ->where('byDay.0.lineCommission', 12.5));
    });

    it('lists an employee whose invoices only earned agent commissions', function () {
        // An invoice with no ledger row of its own: all of it went to the agent.
        $invoice = ServiceInvoice::create([
            'invoice_number' => 'SINV-TST-AGENTONLY',
            'branch_id' => $this->branch->id,
            'user_id' => $this->employee->id,
            'subtotal' => 100,
            'vat_pct' => 15,
            'vat_amount' => 15,
            'total_amount' => 115,
            'employee_commission' => 0,
            'status' => 'paid',
            'paid_at' => now(),
        ]);
        reportServiceLine([
            'invoice_id' => $invoice->id,
            'service_name' => 'طباعة',
            'qty' => 1,
            'unit_price' => 100,
            'discount_pct' => 0,
            'subtotal' => 100,
            'commission_pct' => 0,
            'commission_amount' => 0,
            'agent_commission_amount' => 18,
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->has('summary', 1)
                ->where('summary.0.userId', $this->employee->id)
                ->where('summary.0.earned', 0)
                ->where('summary.0.lineCommission', 18)
                ->where('totals.lineCommission', 18));
    });

    it('excludes a due invoice from the line-commission column', function () {
        $invoice = ServiceInvoice::create([
            'invoice_number' => 'SINV-TST-DUE',
            'branch_id' => $this->branch->id,
            'user_id' => $this->employee->id,
            'subtotal' => 100,
            'vat_pct' => 15,
            'vat_amount' => 15,
            'total_amount' => 115,
            'employee_commission' => 0,
            'status' => 'due',
        ]);
        reportServiceLine([
            'invoice_id' => $invoice->id,
            'service_name' => 'طباعة',
            'qty' => 1,
            'unit_price' => 100,
            'discount_pct' => 0,
            'subtotal' => 100,
            'commission_pct' => 0,
            'commission_amount' => 0,
            'agent_commission_amount' => 25,
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page->where('totals.lineCommission', 0));
    });

    it('adds revenue, VAT, invoice count and the after-materials total per day (task 133)', function () {
        // The client's example: an invoice of 1000 including VAT with two items, materials 25,
        // external 50 ⇒ 925.
        $invoice = ServiceInvoice::create([
            'invoice_number' => 'SINV-TST-133',
            'branch_id' => $this->branch->id,
            'user_id' => $this->employee->id,
            'subtotal' => 869.57,
            'vat_pct' => 15,
            'vat_amount' => 130.43,
            'total_amount' => 1000,
            'employee_commission' => 100,
            'status' => 'paid',
            'paid_at' => now(),
        ]);
        foreach ([['materials_total' => 25, 'agent_commission_amount' => 30], ['materials_total' => 0, 'agent_commission_amount' => 20]] as $extra) {
            $line = reportServiceLine([
                'invoice_id' => $invoice->id,
                'service_name' => 'طباعة',
                'qty' => 1,
                'unit_price' => 500,
                'discount_pct' => 0,
                'subtotal' => 500,
                'commission_pct' => 10,
                'commission_amount' => 50,
                ...$extra,
            ]);
            CommissionLedger::factory()->create([
                'user_id' => $this->employee->id,
                'branch_id' => $this->branch->id,
                'invoice_line_id' => $line->id,
                'invoice_line_type' => ServiceInvoiceLine::class,
                'amount' => 50,
            ]);
        }
        // A due invoice is not revenue yet.
        ServiceInvoice::create([
            'invoice_number' => 'SINV-TST-133-DUE',
            'branch_id' => $this->branch->id,
            'user_id' => $this->employee->id,
            'subtotal' => 100,
            'vat_pct' => 15,
            'vat_amount' => 15,
            'total_amount' => 115,
            'employee_commission' => 0,
            'status' => 'due',
        ]);

        $this->actingAs($this->employee)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->where('byDay.0.invoiceCount', 1)
                ->where('byDay.0.lineCount', 2)
                ->where('byDay.0.revenue', 1000)
                ->where('byDay.0.vat', 130.43)
                ->where('byDay.0.earned', 100)
                ->where('byDay.0.afterMaterials', 925)
                ->where('totals.revenue', 1000)
                ->where('totals.vat', 130.43)
                ->where('totals.invoiceCount', 1)
                ->where('totals.afterMaterials', 925)
                // The card subtracts the employee's 100 as well.
                ->where('totals.netRevenue', 825));
    });

    it('adds each employee\'s approved revenue to the per-employee table (task 174)', function () {
        $second = User::factory()->create(['branch_id' => $this->branch->id, 'name' => 'ب موظف']);
        $second->addRole(Roles::EMPLOYEE->value);
        $this->employee->update(['name' => 'أ موظف']);

        ledgerLine($this->employee, $this->branch, ['amount' => 10]);
        ledgerLine($this->employee, $this->branch, ['amount' => 10]);
        // An approved invoice that earned no commission of any kind still counts.
        ServiceInvoice::create([
            'invoice_number' => 'SINV-TST-174',
            'branch_id' => $this->branch->id,
            'user_id' => $second->id,
            'subtotal' => 200,
            'vat_pct' => 15,
            'vat_amount' => 30,
            'total_amount' => 230,
            'employee_commission' => 0,
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->has('summary', 2)
                ->where('summary.0.userId', $this->employee->id)
                ->where('summary.0.revenue', 230)
                ->where('summary.1.userId', $second->id)
                ->where('summary.1.revenue', 230)
                ->where('summary.1.earned', 0)
                // Same figure as the daily table's total.
                ->where('totals.revenue', 460));
    });

    it('puts a deposit invoice in الإجمالي on its first payment and each payment in المحصّل on its own day', function () {
        $invoice = ServiceInvoice::create([
            'invoice_number' => 'SINV-TST-DEP',
            'branch_id' => $this->branch->id,
            'user_id' => $this->employee->id,
            'subtotal' => 869.57,
            'vat_pct' => 15,
            'vat_amount' => 130.43,
            'total_amount' => 1000,
            'employee_commission' => 0,
            'status' => 'partially_paid',
        ]);
        $pay = fn (float $amount, $at) => InvoicePayment::create([
            'invoice_id' => $invoice->id,
            'invoice_type' => ServiceInvoice::class,
            'branch_id' => $this->branch->id,
            'amount' => $amount,
            'paid_at' => $at,
            'recorded_by' => $this->branchAdmin->id,
        ]);
        $pay(300, today()->subDay()->setTime(10, 0));
        $pay(200, today()->setTime(10, 0));
        $range = ['from' => today()->subDay()->toDateString(), 'to' => today()->toDateString()];

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions', $range))
            ->assertInertia(fn ($page) => $page
                ->where('byDay.0.revenue', 1000)
                ->where('byDay.0.invoiceCount', 1)
                ->where('byDay.0.collected', 300)
                // The payment's VAT by its proportion: 300 × 130.43 ÷ 1000.
                ->where('byDay.0.vat', 39.13)
                ->where('byDay.1.revenue', 0)
                ->where('byDay.1.invoiceCount', 0)
                ->where('byDay.1.collected', 200)
                ->where('byDay.1.vat', 26.09)
                ->where('summary.0.revenue', 1000)
                ->where('summary.0.collected', 500)
                ->where('totals.revenue', 1000)
                ->where('totals.collected', 500));

        // Today alone: the invoice was approved yesterday, but today's payment still lists the employee.
        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->has('summary', 1)
                ->where('summary.0.revenue', 0)
                ->where('summary.0.collected', 200));

        // The last instalment closes the invoice — it is not counted a second time.
        $pay(500, now());
        $invoice->update(['status' => 'paid', 'paid_at' => now()]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions', $range))
            ->assertInertia(fn ($page) => $page
                ->where('byDay.0.revenue', 1000)
                ->where('byDay.1.revenue', 0)
                ->where('byDay.1.collected', 700)
                ->where('totals.revenue', 1000)
                ->where('totals.collected', 1000)
                ->where('totals.invoiceCount', 1));
    });

    it('takes refunds off الإجمالي on their day and leaves a fully returned invoice out', function () {
        $invoice = fn (string $status, float $total) => ServiceInvoice::create([
            'invoice_number' => 'SINV-TST-'.fake()->unique()->numberBetween(1, 999999),
            'branch_id' => $this->branch->id,
            'user_id' => $this->employee->id,
            'subtotal' => $total,
            'vat_pct' => 0,
            'vat_amount' => 0,
            'total_amount' => $total,
            'employee_commission' => 0,
            'status' => $status,
            'paid_at' => now(),
        ]);
        $refund = fn (ServiceInvoice $i, float $amount) => Refund::create([
            'branch_id' => $this->branch->id,
            'user_id' => $this->branchAdmin->id,
            'source_type' => 'service',
            'invoice_id' => $i->id,
            'invoice_type' => ServiceInvoice::class,
            'amount' => $amount,
            'reason' => 'اختبار',
        ]);
        $refund($invoice('paid', 500), 100);
        $refund($invoice('returned', 300), 300);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->where('byDay.0.revenue', 400)
                ->where('summary.0.revenue', 400)
                ->where('totals.revenue', 400)
                // "Collected" is what came in — refunds are not taken off it.
                ->where('totals.collected', 500));
    });

    it('shows what was collected on each detail line\'s invoice', function () {
        ledgerLine($this->employee, $this->branch, ['amount' => 10]);
        $partial = ledgerLine($this->employee, $this->branch, ['amount' => 5]);
        $invoice = ServiceInvoiceLine::find($partial->invoice_line_id)->invoice;
        $invoice->update(['status' => 'partially_paid']);
        InvoicePayment::create([
            'invoice_id' => $invoice->id,
            'invoice_type' => ServiceInvoice::class,
            'branch_id' => $this->branch->id,
            'amount' => 50,
            'paid_at' => now(),
            'recorded_by' => $this->branchAdmin->id,
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->where('lines', fn ($lines) => collect($lines)->pluck('invoiceCollected')->sort()->values()->all() === [50, 115]));
    });

    it('carries the invoice id and total on each detail line (task 175)', function () {
        $ledger = ledgerLine($this->employee, $this->branch, ['amount' => 12]);
        $invoiceId = ServiceInvoiceLine::find($ledger->invoice_line_id)->invoice_id;

        $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions'))
            ->assertInertia(fn ($page) => $page
                ->where('lines.0.invoiceId', $invoiceId)
                ->where('lines.0.invoiceTotal', 115)
                ->where('lines.0.amount', 12));
    });

    // ── EXPORT ─────────────────────────────────────────────────────

    it('exports the report as an xlsx download', function () {
        ledgerLine($this->employee, $this->branch, ['amount' => 30]);

        $response = $this->actingAs($this->superAdmin)
            ->get(route('reports.commissions.export'));

        $response->assertOk();
        expect($response->headers->get('content-disposition'))->toContain('.xlsx');
    });
});
