<?php

use App\Enums\IncentiveBonusTypeEnum;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\CommissionLedger;
use App\Models\CommissionPayment;
use App\Models\EmployeeDeduction;
use App\Models\IncentivePlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** Task 257: a salary in effect for a long time — enough for the single-month tests. */
function salaried(User $user, float $salary): User
{
    $user->setSalary($salary, CarbonImmutable::parse('2000-01-01'));

    return $user;
}

describe('Commission System', function () {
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

        $this->actingAs($this->superAdmin);
    });

    // ── AUTHORIZATION ──────────────────────────────────────────────

    it('allows super-admin to view the commissions page', function () {
        $this->get(route('commissions.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('commissions/index')
                ->has('employees')
                ->has('summary'));
    });

    it('allows branch-admin to view the commissions page', function () {
        $this->actingAs($this->branchAdmin)
            ->get(route('commissions.index'))
            ->assertOk();
    });

    it('prevents an employee from viewing the commissions page', function () {
        $this->actingAs($this->employee)
            ->get(route('commissions.index'))
            ->assertForbidden();
    });

    // ── AGGREGATION ────────────────────────────────────────────────

    it('aggregates earned, paid and pending per employee', function () {
        CommissionLedger::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 100,
            'paid_at' => now(),
        ]);
        CommissionLedger::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 40,
            'is_tahazir' => true,
            'paid_at' => null,
        ]);

        $this->get(route('commissions.index'))
            ->assertInertia(fn ($page) => $page
                ->where('summary.totalEarned', 140)
                ->where('summary.totalPaid', 100)
                ->where('summary.pending', 40)
                ->where('employees.0.pending', 40));
    });

    // ── SALARIES (task 134) ────────────────────────────────────────

    it('lists a salaried employee without commission and adds salary to the totals', function () {
        salaried($this->employee, 3000);
        $noCommission = salaried(User::factory()->create(['branch_id' => $this->branch->id]), 2500);
        $noCommission->addRole(Roles::EMPLOYEE->value);

        CommissionLedger::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 200,
        ]);

        $this->actingAs($this->branchAdmin)
            ->get(route('commissions.index'))
            ->assertInertia(fn ($page) => $page
                ->has('employees', 2)
                ->where('summary.totalEarned', 200)
                ->where('summary.totalSalaries', 5500)
                ->where('summary.totalNet', 5700)
                ->where('filters.monthFrom', now()->format('Y-m'))
                ->where('filters.monthTo', now()->format('Y-m')));

        $rows = collect($this->get(route('commissions.index'))->viewData('page')['props']['employees'])->keyBy('userId');
        expect($rows[$noCommission->id]['totalEarned'])->toEqual(0)
            ->and($rows[$noCommission->id]['netTotal'])->toEqual(2500)
            ->and($rows[$this->employee->id]['netTotal'])->toEqual(3200);
    });

    it('sums only the selected month of commission', function () {
        salaried($this->employee, 3000);

        CommissionLedger::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 100,
            'earned_at' => now()->startOfMonth()->subDays(3),
        ]);
        CommissionLedger::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 40,
        ]);

        $this->get(route('commissions.index'))
            ->assertInertia(fn ($page) => $page
                ->where('summary.totalEarned', 40)
                ->where('summary.totalNet', 3040));

        $lastMonth = now()->startOfMonth()->subDays(3)->format('Y-m');
        $this->get(route('commissions.index', ['month_from' => $lastMonth, 'month_to' => $lastMonth]))
            ->assertInertia(fn ($page) => $page
                ->where('summary.totalEarned', 100)
                ->where('employees.0.netTotal', 3100));
    });

    it('leaves out salaried staff of other branches and inactive users', function () {
        $otherBranch = Branch::factory()->create();
        salaried(User::factory()->create(['branch_id' => $otherBranch->id]), 9000);
        salaried(User::factory()->create(['branch_id' => $this->branch->id, 'is_active' => false]), 9000);

        $this->actingAs($this->branchAdmin)
            ->get(route('commissions.index'))
            ->assertInertia(fn ($page) => $page
                ->has('employees', 0)
                ->where('summary.totalSalaries', 0));
    });

    // ── MONTH RANGE (task 255) + SALARY HISTORY (task 257) ─────────

    it('sums a month range with each month at the salary it had then', function () {
        // The client's example: 2,000 for two months then 2,500 ⇒ 6,500 for the three months.
        $first = CarbonImmutable::now()->startOfMonth()->subMonths(2);
        $this->employee->setSalary(2000, $first);
        $this->employee->setSalary(2500, CarbonImmutable::now());

        // From the month's start: three days after the 29th would fall in the next month.
        foreach ([$first, $first->addMonth(), $first->addMonths(2)] as $month) {
            CommissionLedger::factory()->create([
                'user_id' => $this->employee->id,
                'branch_id' => $this->branch->id,
                'amount' => 100,
                'earned_at' => $month->addDays(3),
            ]);
        }
        IncentivePlan::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'period_month' => $first->month,
            'period_year' => $first->year,
            'target_amount' => 1000,
            'bonus_type' => IncentiveBonusTypeEnum::Fixed,
            'bonus_value' => 100,
            'achieved_amount' => 1500,
        ]);
        EmployeeDeduction::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 50,
            'deducted_at' => $first->subMonth(),
        ]);

        $range = ['month_from' => $first->format('Y-m'), 'month_to' => now()->format('Y-m')];
        $this->get(route('commissions.index', $range))
            ->assertInertia(fn ($page) => $page
                ->where('employees.0.salary', 6500)
                ->where('employees.0.totalEarned', 300)
                ->where('employees.0.incentives', 100)
                ->where('employees.0.deductions', 0)
                ->where('summary.totalSalaries', 6500)
                ->where('summary.totalNet', 6900));

        // A reversed one is swapped, and the first month alone has its old salary.
        $this->get(route('commissions.index', ['month_from' => now()->format('Y-m'), 'month_to' => $first->format('Y-m')]))
            ->assertInertia(fn ($page) => $page
                ->where('filters.monthFrom', $first->format('Y-m'))
                ->where('filters.monthTo', now()->format('Y-m')));
        $this->get(route('commissions.index', ['month_from' => $first->format('Y-m'), 'month_to' => $first->format('Y-m')]))
            ->assertInertia(fn ($page) => $page->where('employees.0.salary', 2000));
    });

    it('counts no salary for the months before the employee joined', function () {
        $this->employee->setSalary(3000, CarbonImmutable::now()->startOfMonth()->subMonth());

        $this->get(route('commissions.index', [
            'month_from' => now()->startOfMonth()->subMonths(2)->format('Y-m'),
            'month_to' => now()->format('Y-m'),
        ]))->assertInertia(fn ($page) => $page->where('employees.0.salary', 6000));
    });

    // ── INCENTIVES & DEDUCTIONS (task 216) ─────────────────────────

    it('adds the month earned incentive and subtracts its deductions in the final total', function () {
        salaried($this->employee, 1000);
        CommissionLedger::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 500,
        ]);
        IncentivePlan::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'period_month' => now()->month,
            'period_year' => now()->year,
            'target_amount' => 1000,
            'bonus_type' => IncentiveBonusTypeEnum::Fixed,
            'bonus_value' => 100,
            'achieved_amount' => 1500,
        ]);
        $deduction = fn (array $attrs = []) => EmployeeDeduction::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 50,
            ...$attrs,
        ]);
        $deduction();
        $deduction()->delete();
        $deduction(['deducted_at' => now()->startOfMonth()->subDays(2)]);

        $this->get(route('commissions.index'))
            ->assertInertia(fn ($page) => $page
                ->has('employees', 1)
                ->where('employees.0.incentives', 100)
                ->where('employees.0.deductions', 50)
                ->where('employees.0.netTotal', 1550)
                ->where('summary.totalNet', 1550));
    });

    it('counts no incentive for a plan below its target, and lists an unsalaried employee with only a deduction', function () {
        IncentivePlan::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'period_month' => now()->month,
            'period_year' => now()->year,
            'target_amount' => 1000,
            'bonus_type' => IncentiveBonusTypeEnum::Fixed,
            'bonus_value' => 100,
            'achieved_amount' => 400,
        ]);
        EmployeeDeduction::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 30,
        ]);

        $this->get(route('commissions.index'))
            ->assertInertia(fn ($page) => $page
                ->has('employees', 1)
                ->where('employees.0.incentives', 0)
                ->where('employees.0.netTotal', -30));
    });

    // ── MULTI-BRANCH (task 215) ────────────────────────────────────

    it('scopes the super admin to several chosen branches', function () {
        $second = Branch::factory()->create();
        $third = Branch::factory()->create();
        foreach ([[$this->branch, 10], [$second, 20], [$third, 40]] as [$branch, $amount]) {
            $user = User::factory()->create(['branch_id' => $branch->id]);
            CommissionLedger::factory()->create(['user_id' => $user->id, 'branch_id' => $branch->id, 'amount' => $amount]);
        }

        $this->get(route('commissions.index', ['branch' => "{$this->branch->id},{$second->id}"]))
            ->assertInertia(fn ($page) => $page
                ->has('employees', 2)
                ->where('summary.totalEarned', 30)
                ->where('filters.branch', "{$this->branch->id},{$second->id}"));

        $this->actingAs($this->branchAdmin)
            ->get(route('commissions.index', ['branch' => (string) $third->id]))
            ->assertInertia(fn ($page) => $page->where('summary.totalEarned', 10));
    });

    // ── PAY FLOW ───────────────────────────────────────────────────

    it('records a payment and stamps paid_at on covered ledger entries', function () {
        CommissionLedger::factory()->count(2)->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 75,
            'earned_at' => now()->subDays(2),
            'paid_at' => null,
        ]);

        $this->post(route('commissions.pay'), [
            'user_id' => $this->employee->id,
            'period_start' => now()->subWeek()->toDateString(),
            'period_end' => now()->toDateString(),
        ])->assertRedirect(route('commissions.index'));

        $payment = CommissionPayment::query()->first();
        expect($payment)->not->toBeNull();
        expect((float) $payment->total_amount)->toBe(150.0);
        expect($payment->user_id)->toBe($this->employee->id);
        expect($payment->paid_by)->toBe($this->superAdmin->id);

        expect(CommissionLedger::whereNull('paid_at')->where('user_id', $this->employee->id)->count())->toBe(0);
    });

    it('only settles ledger entries earned within the selected period', function () {
        $inside = CommissionLedger::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 50,
            'earned_at' => now()->subDays(3),
            'paid_at' => null,
        ]);
        $outside = CommissionLedger::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 90,
            'earned_at' => now()->subMonths(3),
            'paid_at' => null,
        ]);

        $this->post(route('commissions.pay'), [
            'user_id' => $this->employee->id,
            'period_start' => now()->subWeek()->toDateString(),
            'period_end' => now()->toDateString(),
        ])->assertRedirect();

        expect((float) CommissionPayment::query()->first()->total_amount)->toBe(50.0);
        expect($inside->fresh()->paid_at)->not->toBeNull();
        expect($outside->fresh()->paid_at)->toBeNull();
    });

    it('fails with a validation error when nothing is pending in the period', function () {
        CommissionLedger::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 60,
            'earned_at' => now(),
            'paid_at' => now(),
        ]);

        $this->post(route('commissions.pay'), [
            'user_id' => $this->employee->id,
            'period_start' => now()->subWeek()->toDateString(),
            'period_end' => now()->toDateString(),
        ])->assertSessionHasErrors('period_start');

        expect(CommissionPayment::query()->count())->toBe(0);
    });

    it('prevents a branch-admin from paying an employee in another branch', function () {
        $otherBranch = Branch::factory()->create();
        $otherEmployee = User::factory()->create(['branch_id' => $otherBranch->id]);
        $otherEmployee->addRole(Roles::EMPLOYEE->value);

        CommissionLedger::factory()->create([
            'user_id' => $otherEmployee->id,
            'branch_id' => $otherBranch->id,
            'amount' => 100,
            'earned_at' => now(),
            'paid_at' => null,
        ]);

        $this->actingAs($this->branchAdmin)
            ->post(route('commissions.pay'), [
                'user_id' => $otherEmployee->id,
                'period_start' => now()->subWeek()->toDateString(),
                'period_end' => now()->toDateString(),
            ])->assertForbidden();

        expect(CommissionPayment::query()->count())->toBe(0);
    });

    // ── PAYMENT LOG FILTERS (task 183) ─────────────────────────────

    it('filters the payment log by employee and paid date, independent of month', function () {
        $other = User::factory()->create(['branch_id' => $this->branch->id]);
        $recent = CommissionPayment::factory()->create([
            'user_id' => $this->employee->id, 'branch_id' => $this->branch->id, 'paid_at' => now(),
        ]);
        $old = CommissionPayment::factory()->create([
            'user_id' => $other->id, 'branch_id' => $this->branch->id, 'paid_at' => now()->subMonths(3),
        ]);

        $ids = fn (array $query) => collect($this->actingAs($this->branchAdmin)
            ->get(route('commissions.index', $query))
            ->assertOk()
            ->inertiaProps('payments.data'))->pluck('id')->all();

        expect($ids([]))->toEqualCanonicalizing([$recent->id, $old->id])
            ->and($ids(['payments_user' => $other->id]))->toBe([$old->id])
            ->and($ids(['payments_from' => now()->subMonth()->toDateString()]))->toBe([$recent->id])
            ->and($ids(['payments_to' => now()->subMonth()->toDateString()]))->toBe([$old->id])
            ->and($ids(['month_from' => now()->subYear()->format('Y-m'), 'month_to' => now()->subYear()->format('Y-m')]))->toHaveCount(2);

        $this->actingAs($this->branchAdmin)
            ->get(route('commissions.index'))
            ->assertInertia(fn ($page) => $page->has('paymentEmployees', 2));
    });
});
