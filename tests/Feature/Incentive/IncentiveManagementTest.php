<?php

use App\Actions\Incentive\RecalculateIncentivePlanAction;
use App\Actions\InvoicePayment\RecordInvoicePaymentAction;
use App\Actions\Refund\CreateRefundAction;
use App\Actions\ServiceInvoice\MarkServiceInvoicePaidAction;
use App\Enums\IncentivePlanStatusEnum;
use App\Enums\Roles;
use App\Models\BonusPayment;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\EmployeeDeduction;
use App\Models\IncentivePlan;
use App\Models\ServiceInvoice;
use App\Models\ServiceTemplate;
use App\Models\User;
use App\Notifications\IncentiveShortfallNotification;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

/**
 * A non-cancelled service invoice attributed to an employee, dated within the
 * given month so it counts toward that month's incentive target.
 */
function salesInvoice(int $branchId, int $userId, float $total, ?int $year = null, ?int $month = null): ServiceInvoice
{
    $date = ($year && $month) ? now()->setDate($year, $month, 15) : now();

    $invoice = ServiceInvoice::create([
        'invoice_number' => 'SINV-'.fake()->unique()->numerify('######'),
        'branch_id' => $branchId,
        'user_id' => $userId,
        'subtotal' => $total,
        'coupon_discount' => 0,
        'agent_discount' => 0,
        'vat_pct' => 15,
        'vat_amount' => 0,
        'total_amount' => $total,
        'employee_commission' => 0,
        'status' => 'paid',
        'paid_at' => $date,
    ]);

    // created_at is not mass assignable — it is pinned here, or every invoice would fall in the
    // current month.
    $invoice->created_at = $date;
    $invoice->save();

    return $invoice;
}

/** Task 160 — a plan for the current month with a target of 1000, and the rest from $overrides. */
function monthPlan(User $employee, array $overrides): IncentivePlan
{
    return IncentivePlan::create([
        'user_id' => $employee->id,
        'branch_id' => $employee->branch_id,
        'period_month' => now()->month,
        'period_year' => now()->year,
        'target_amount' => 1000,
        'bonus_type' => 'fixed',
        'bonus_value' => 100,
        ...$overrides,
    ]);
}

function refundIncentiveInvoice(ServiceInvoice $invoice, float $amount, User $actor): void
{
    app(CreateRefundAction::class)->handle([
        'source_type' => 'service',
        'invoice_id' => $invoice->id,
        'amount' => $amount,
        'reason' => 'test',
        'payment_method_id' => paymentMethodId($invoice->branch_id),
    ], $actor);
}

describe('Incentives', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch = Branch::factory()->create(['owner_id' => $this->branchAdmin->id]);
        $this->branchAdmin->update(['branch_id' => $this->branch->id]);
        $this->actingAs($this->branchAdmin);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);
    });

    // Task 160 — the achieved amount on approval, net of refunds.
    it('counts a sale only once approved, net of refunds, and drops it when fully returned', function () {
        $plan = monthPlan($this->employee, ['achieved_amount' => 0, 'status' => IncentivePlanStatusEnum::Active]);

        $invoice = salesInvoice($this->branch->id, $this->employee->id, 500);
        $invoice->update(['status' => 'due', 'paid_at' => null]);

        expect(app(RecalculateIncentivePlanAction::class)->achievedSales($plan))->toBe(0.0);

        app(MarkServiceInvoicePaidAction::class)->handle($invoice->fresh());
        expect((float) $plan->fresh()->achieved_amount)->toBe(500.0);

        refundIncentiveInvoice($invoice, 100, $this->branchAdmin);
        expect((float) $plan->fresh()->achieved_amount)->toBe(400.0);

        refundIncentiveInvoice($invoice, 400, $this->branchAdmin);
        expect($invoice->fresh()->status->value)->toBe('returned')
            ->and((float) $plan->fresh()->achieved_amount)->toBe(0.0);
    });

    // The helper is credited with their share's amount and it is subtracted from the invoice owner,
    // and a partial refund falls on both proportionally.
    it('splits an invoice between its owner and helper by the helper share', function () {
        $helper = User::factory()->create(['branch_id' => $this->branch->id]);
        $helper->addRole(Roles::EMPLOYEE->value);
        $ownerPlan = monthPlan($this->employee, ['achieved_amount' => 0, 'status' => IncentivePlanStatusEnum::Active]);
        $helperPlan = monthPlan($helper, ['achieved_amount' => 0, 'status' => IncentivePlanStatusEnum::Active]);

        $template = ServiceTemplate::factory()->create();
        BranchService::create(['branch_id' => $this->branch->id, 'service_template_id' => $template->id, 'base_commission_pct' => 0, 'max_discount_pct' => 0, 'is_active' => true]);
        $service = BranchService::where('service_template_id', $template->id)->firstOrFail();

        $invoice = salesInvoice($this->branch->id, $this->employee->id, 1150);
        $invoice->update(['status' => 'due', 'paid_at' => null]);
        $invoice->helpers()->create([
            'user_id' => $helper->id,
            'branch_service_id' => $service->id,
            'service_name' => 'x',
            'share_type' => 'amount',
            'share_value' => 230,
            'share_net' => 200,
        ]);

        app(MarkServiceInvoicePaidAction::class)->handle($invoice->fresh());
        expect((float) $ownerPlan->fresh()->achieved_amount)->toBe(920.0)
            ->and((float) $helperPlan->fresh()->achieved_amount)->toBe(230.0);

        refundIncentiveInvoice($invoice, 115, $this->branchAdmin);
        expect((float) $ownerPlan->fresh()->achieved_amount)->toBe(828.0)
            ->and((float) $helperPlan->fresh()->achieved_amount)->toBe(207.0);
    });

    // Task 201 — the client's example: 1000 in two payments, each by its amount in its month.
    it('counts each partial payment in the month it was collected', function () {
        $this->travelTo('2026-10-29 12:00:00');
        $october = monthPlan($this->employee, ['period_year' => 2026, 'period_month' => 10, 'target_amount' => 10000]);
        $november = monthPlan($this->employee, ['period_year' => 2026, 'period_month' => 11, 'target_amount' => 10000]);

        $invoice = salesInvoice($this->branch->id, $this->employee->id, 1000, 2026, 10);
        $invoice->update(['status' => 'due', 'paid_at' => null]);
        $pay = fn (string $at) => app(RecordInvoicePaymentAction::class)->handle(
            $invoice->fresh(), ['amount' => 500, 'paid_at' => $at, 'payment_method_id' => paymentMethodId($this->branch->id)], $this->branchAdmin,
        );

        $pay('2026-10-29 10:00:00');
        expect((float) $october->fresh()->achieved_amount)->toBe(500.0)
            ->and((float) $november->fresh()->achieved_amount)->toBe(0.0);

        $pay('2026-11-05 10:00:00');
        expect($invoice->fresh()->status->value)->toBe('paid')
            ->and((float) $october->fresh()->achieved_amount)->toBe(500.0)
            ->and((float) $november->fresh()->achieved_amount)->toBe(500.0);
    });

    // Task 203 — the client's example: a September invoice cancelled in October is deducted from
    // October alone.
    it('deducts a later return from the month it was recorded, leaving the closed month intact', function () {
        $this->travelTo('2026-10-10 12:00:00');
        $september = monthPlan($this->employee, ['period_year' => 2026, 'period_month' => 9, 'achieved_amount' => 1000, 'status' => IncentivePlanStatusEnum::Achieved]);
        $october = monthPlan($this->employee, ['period_year' => 2026, 'period_month' => 10, 'target_amount' => 10000]);
        $invoice = salesInvoice($this->branch->id, $this->employee->id, 1000, 2026, 9);

        refundIncentiveInvoice($invoice, 1000, $this->branchAdmin);
        expect((float) $september->fresh()->achieved_amount)->toBe(1000.0)
            ->and((float) $october->fresh()->achieved_amount)->toBe(-1000.0);

        salesInvoice($this->branch->id, $this->employee->id, 600, 2026, 10);
        expect(app(RecalculateIncentivePlanAction::class)->achievedSales($october))->toBe(-400.0);

        salesInvoice($this->branch->id, $this->employee->id, 500, 2026, 10);
        expect(app(RecalculateIncentivePlanAction::class)->achievedSales($october))->toBe(100.0);
    });

    it('leaves a paid plan untouched by a refund and alerts the branch admin', function () {
        Notification::fake();

        $invoice = salesInvoice($this->branch->id, $this->employee->id, 1000);
        $plan = monthPlan($this->employee, ['achieved_amount' => 1000, 'status' => IncentivePlanStatusEnum::Paid]);
        BonusPayment::factory()->create(['incentive_plan_id' => $plan->id, 'tier_number' => 1, 'amount' => 100]);

        refundIncentiveInvoice($invoice, 200, $this->branchAdmin);

        expect((float) $plan->fresh()->achieved_amount)->toBe(1000.0)
            ->and($plan->fresh()->status)->toBe(IncentivePlanStatusEnum::Paid);
        Notification::assertSentTo($this->branchAdmin, IncentiveShortfallNotification::class);
    });

    it('allows branch-admin to view the incentives page', function () {
        IncentivePlan::factory()->create(['user_id' => $this->employee->id, 'branch_id' => $this->branch->id]);

        $this->get(route('incentives.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('incentives/index')
                ->has('plans.data', 1)
                ->has('plans.meta.total'));
    });

    it('lists the plans of every picked status and employee (task 246)', function () {
        $second = User::factory()->create(['branch_id' => $this->branch->id]);
        $third = User::factory()->create(['branch_id' => $this->branch->id]);
        monthPlan($this->employee, ['status' => IncentivePlanStatusEnum::Active]);
        monthPlan($second, ['status' => IncentivePlanStatusEnum::Achieved]);
        monthPlan($third, ['status' => IncentivePlanStatusEnum::Paid]);

        $this->get(route('incentives.index', ['status' => 'active,achieved']))
            ->assertInertia(fn ($page) => $page->has('plans.data', 2)->where('filters.status', 'active,achieved'));

        $this->get(route('incentives.index', ['employee' => "{$second->id},{$third->id}"]))
            ->assertInertia(fn ($page) => $page->has('plans.data', 2));
    });

    it('prevents accountant from viewing the incentives page', function () {
        $accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $accountant->addRole(Roles::ACCOUNTANT->value);
        $this->actingAs($accountant);

        $this->get(route('incentives.index'))->assertForbidden();
    });

    it('creates a plan and seeds achieved sales from existing invoices', function () {
        salesInvoice($this->branch->id, $this->employee->id, 600, now()->year, now()->month);
        salesInvoice($this->branch->id, $this->employee->id, 700, now()->year, now()->month);

        $this->post(route('incentives.store'), [
            'user_id' => $this->employee->id,
            'period_month' => now()->month,
            'period_year' => now()->year,
            'bonus_type' => 'fixed',
            'tiers' => [['threshold' => 1000, 'value' => 200]],
        ])->assertRedirect(route('incentives.index'));

        $plan = IncentivePlan::firstOrFail();
        expect((float) $plan->achieved_amount)->toBe(1300.0)
            ->and($plan->status)->toBe(IncentivePlanStatusEnum::Achieved)
            ->and($plan->branch_id)->toBe($this->branch->id);
    });

    it('rejects a duplicate plan for the same employee and month', function () {
        IncentivePlan::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'period_month' => 5,
            'period_year' => 2026,
        ]);

        $this->post(route('incentives.store'), [
            'user_id' => $this->employee->id,
            'period_month' => 5,
            'period_year' => 2026,
            'bonus_type' => 'fixed',
            'tiers' => [['threshold' => 1000, 'value' => 100]],
        ])->assertSessionHasErrors('user_id');

        expect(IncentivePlan::count())->toBe(1);
    });

    it('marks a plan missed once the period has passed without hitting target', function () {
        $this->post(route('incentives.store'), [
            'user_id' => $this->employee->id,
            'period_month' => 1,
            'period_year' => 2025,
            'bonus_type' => 'fixed',
            'tiers' => [['threshold' => 5000, 'value' => 100]],
        ])->assertRedirect();

        expect(IncentivePlan::firstOrFail()->status)->toBe(IncentivePlanStatusEnum::Missed);
    });

    it('recalculates achieved sales and status', function () {
        $plan = IncentivePlan::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'period_month' => now()->month,
            'period_year' => now()->year,
            'target_amount' => 500,
            'achieved_amount' => 0,
            'status' => IncentivePlanStatusEnum::Active,
        ]);

        salesInvoice($this->branch->id, $this->employee->id, 800, now()->year, now()->month);

        $this->post(route('incentives.recalculate'))->assertRedirect();

        $plan->refresh();
        expect((float) $plan->achieved_amount)->toBe(800.0)
            ->and($plan->status)->toBe(IncentivePlanStatusEnum::Achieved);
    });

    it('pays a fixed bonus on an achieved plan and freezes it', function () {
        salesInvoice($this->branch->id, $this->employee->id, 1200, now()->year, now()->month);

        $plan = IncentivePlan::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'period_month' => now()->month,
            'period_year' => now()->year,
            'target_amount' => 1000,
            'bonus_type' => 'fixed',
            'bonus_value' => 300,
            'achieved_amount' => 1200,
            'status' => IncentivePlanStatusEnum::Achieved,
        ]);

        $this->post(route('incentives.pay', $plan))->assertRedirect(route('incentives.index'));

        $this->assertDatabaseHas('bonus_payments', [
            'incentive_plan_id' => $plan->id,
            'amount' => 300,
            'paid_by' => $this->branchAdmin->id,
        ]);
        expect($plan->fresh()->status)->toBe(IncentivePlanStatusEnum::Paid);
    });

    /**
     * Task 252: whoever pays out sets the payout date — not in the future nor before the plan's
     * month.
     */
    it('records the payment date the payer picks, within the plan month and today', function () {
        $this->travelTo(now()->startOfMonth()->addDays(14)->setTime(10, 0));
        salesInvoice($this->branch->id, $this->employee->id, 1200, now()->year, now()->month);

        $plan = IncentivePlan::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'period_month' => now()->month,
            'period_year' => now()->year,
            'target_amount' => 1000,
            'bonus_type' => 'fixed',
            'bonus_value' => 300,
            'achieved_amount' => 1200,
            'status' => IncentivePlanStatusEnum::Achieved,
        ]);

        $this->post(route('incentives.pay', $plan), ['paid_at' => now()->addDay()->toDateString()])
            ->assertSessionHasErrors('paid_at');
        $this->post(route('incentives.pay', $plan), ['paid_at' => now()->startOfMonth()->subDay()->toDateString()])
            ->assertSessionHasErrors('paid_at');
        expect(BonusPayment::count())->toBe(0);

        $this->post(route('incentives.pay', $plan), ['paid_at' => now()->subDays(3)->toDateString()])
            ->assertSessionHasNoErrors();

        expect(BonusPayment::firstOrFail()->paid_at->toDateString())->toBe(now()->subDays(3)->toDateString());
    });

    /**
     * Task 73: the percentage is measured on the **target**, not on the achieved sales. The
     * client's example to the letter: a target of 20,000 at 10% earns 2,000 on reaching the target
     * — and it stays 2,000 for whoever exceeds it, as the bonus is for reaching an agreed target,
     * not a commission on sales.
     */
    it('computes a percentage bonus from the target, whatever the sales were', function (float $achieved) {
        salesInvoice($this->branch->id, $this->employee->id, $achieved, now()->year, now()->month);

        $plan = IncentivePlan::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'period_month' => now()->month,
            'period_year' => now()->year,
            'target_amount' => 20000,
            'bonus_type' => 'percentage',
            'bonus_value' => 10,
            'achieved_amount' => $achieved,
            'status' => IncentivePlanStatusEnum::Achieved,
        ]);

        $this->post(route('incentives.pay', $plan))->assertRedirect();

        expect((float) BonusPayment::firstOrFail()->amount)->toBe(2000.0);
    })->with([20000.0, 25000.0]);

    it('pays nothing when the target is missed by one riyal', function () {
        salesInvoice($this->branch->id, $this->employee->id, 19999, now()->year, now()->month);

        $plan = IncentivePlan::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'period_month' => now()->month,
            'period_year' => now()->year,
            'target_amount' => 20000,
            'bonus_type' => 'percentage',
            'bonus_value' => 10,
            'achieved_amount' => 19999,
            'status' => IncentivePlanStatusEnum::Active,
        ]);

        $this->post(route('incentives.pay', $plan))->assertSessionHasErrors('incentive_plan_id');

        expect(BonusPayment::count())->toBe(0);
    });

    it('leaves a fixed bonus untouched by the target', function () {
        salesInvoice($this->branch->id, $this->employee->id, 20000, now()->year, now()->month);

        $plan = IncentivePlan::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'period_month' => now()->month,
            'period_year' => now()->year,
            'target_amount' => 20000,
            'bonus_type' => 'fixed',
            'bonus_value' => 750,
            'achieved_amount' => 20000,
            'status' => IncentivePlanStatusEnum::Achieved,
        ]);

        $this->post(route('incentives.pay', $plan))->assertRedirect();

        expect((float) BonusPayment::firstOrFail()->amount)->toBe(750.0);
    });

    it('refuses to pay a bonus when the target is not met', function () {
        $plan = IncentivePlan::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'period_month' => now()->month,
            'period_year' => now()->year,
            'target_amount' => 5000,
            'achieved_amount' => 0,
            'status' => IncentivePlanStatusEnum::Active,
        ]);

        $this->post(route('incentives.pay', $plan))->assertSessionHasErrors('incentive_plan_id');

        expect(BonusPayment::count())->toBe(0);
    });

    it('forbids editing a paid plan', function () {
        $plan = IncentivePlan::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'status' => IncentivePlanStatusEnum::Paid,
        ]);

        $this->put(route('incentives.update', $plan), [
            'user_id' => $this->employee->id,
            'period_month' => $plan->period_month,
            'period_year' => $plan->period_year,
            'bonus_type' => 'fixed',
            'tiers' => [['threshold' => 999, 'value' => 1]],
        ])->assertForbidden();
    });

    it('prevents a branch-admin from filing a plan for another branch employee', function () {
        $otherBranch = Branch::factory()->create();
        $otherEmployee = User::factory()->create(['branch_id' => $otherBranch->id]);
        $otherEmployee->addRole(Roles::EMPLOYEE->value);

        $this->post(route('incentives.store'), [
            'user_id' => $otherEmployee->id,
            'period_month' => now()->month,
            'period_year' => now()->year,
            'bonus_type' => 'fixed',
            'tiers' => [['threshold' => 1000, 'value' => 100]],
        ])->assertForbidden();

        expect(IncentivePlan::count())->toBe(0);
    });
    it('filters the screen by employee', function () {
        $colleague = User::factory()->create(['branch_id' => $this->branch->id]);
        $colleague->addRole(Roles::EMPLOYEE->value);

        IncentivePlan::factory()->create(['user_id' => $this->employee->id, 'branch_id' => $this->branch->id]);
        IncentivePlan::factory()->create(['user_id' => $colleague->id, 'branch_id' => $this->branch->id]);
        EmployeeDeduction::factory()->create([
            'user_id' => $colleague->id,
            'branch_id' => $this->branch->id,
            'amount' => 50,
            'deducted_by' => $this->branchAdmin->id,
            'deducted_at' => now(),
        ]);

        $this->get(route('incentives.index', ['employee' => $this->employee->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('plans.data', 1)
                ->where('plans.data.0.userId', $this->employee->id)
                // The colleague's deduction drops out with their plan — a single filter for both
                // tables.
                ->has('deductions.data', 0)
                ->where('deductionsTotal', 0));
    });

    /**
     * The plan is a month, not a day: a range touching any day of the month includes it, and a
     * range outside it drops it.
     */
    it('filters plans by the months a date range touches', function () {
        $last = now()->subMonthNoOverflow();

        IncentivePlan::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'period_month' => now()->month,
            'period_year' => now()->year,
        ]);
        IncentivePlan::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'period_month' => $last->month,
            'period_year' => $last->year,
        ]);

        $this->get(route('incentives.index', [
            'from' => now()->startOfMonth()->toDateString(),
            'to' => now()->toDateString(),
        ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('plans.data', 1)
                ->where('plans.data.0.periodMonth', now()->month));

        $this->get(route('incentives.index', [
            'from' => $last->copy()->startOfMonth()->toDateString(),
            'to' => now()->endOfMonth()->toDateString(),
        ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('plans.data', 2));
    });

    it('filters deductions by their own date and totals only what is shown', function () {
        EmployeeDeduction::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 100,
            'deducted_by' => $this->branchAdmin->id,
            'deducted_at' => now(),
        ]);
        EmployeeDeduction::factory()->create([
            'user_id' => $this->employee->id,
            'branch_id' => $this->branch->id,
            'amount' => 40,
            'deducted_by' => $this->branchAdmin->id,
            'deducted_at' => now()->subMonthNoOverflow(),
        ]);

        $this->get(route('incentives.index', [
            'from' => now()->startOfMonth()->toDateString(),
            'to' => now()->endOfMonth()->toDateString(),
        ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('deductions.data', 1)
                ->where('deductionsTotal', 100));
    });

    // ── Task 105: multiple tiers ─────────────────────────────────────

    describe('tiers', function () {
        $tieredPlan = function (int $year, int $month, array $tiers = [['threshold' => 2000, 'value' => 2], ['threshold' => 1000, 'value' => 1]]): IncentivePlan {
            test()->post(route('incentives.store'), [
                'user_id' => test()->employee->id,
                'period_month' => $month,
                'period_year' => $year,
                'bonus_type' => 'percentage',
                'tiers' => $tiers,
            ])->assertSessionHasNoErrors();

            return IncentivePlan::latest('id')->firstOrFail();
        };

        it('pays only the highest reached tier, as a percentage of its own threshold (task 230)', function () use ($tieredPlan) {
            $last = now()->subMonthNoOverflow();
            salesInvoice($this->branch->id, $this->employee->id, 2900, $last->year, $last->month);

            $plan = $tieredPlan($last->year, $last->month);

            // The input is unordered; the model orders it, and the lowest tier is the "target".
            expect((float) $plan->target_amount)->toBe(1000.0)
                ->and((float) $plan->bonus_value)->toBe(1.0)
                ->and($plan->reachedTier()['number'])->toBe(2)
                ->and($plan->bonusAmount())->toBe(40.0)
                ->and($plan->status)->toBe(IncentivePlanStatusEnum::Achieved);

            $this->post(route('incentives.pay', $plan))->assertSessionHasNoErrors();

            $payment = BonusPayment::sole();
            expect((float) $payment->amount)->toBe(40.0)
                ->and($payment->tier_number)->toBe(2)
                ->and($plan->fresh()->status)->toBe(IncentivePlanStatusEnum::Paid);

            $this->post(route('incentives.pay', $plan))->assertSessionHasErrors('incentive_plan_id');
            expect(BonusPayment::count())->toBe(1);
        });

        it('misses a tiered plan below its lowest tier once the month is over', function () use ($tieredPlan) {
            $last = now()->subMonthNoOverflow();
            salesInvoice($this->branch->id, $this->employee->id, 900, $last->year, $last->month);

            expect($tieredPlan($last->year, $last->month)->status)->toBe(IncentivePlanStatusEnum::Missed);
        });

        describe('paying each tier on its own (task 214)', function () use ($tieredPlan) {
            $clientPlan = fn () => $tieredPlan(now()->year, now()->month, [
                ['threshold' => 6000, 'value' => 1], ['threshold' => 10000, 'value' => 2], ['threshold' => 30000, 'value' => 3],
            ]);

            it('pays a reached tier mid-month and keeps the plan open for the next one', function () use ($clientPlan) {
                salesInvoice($this->branch->id, $this->employee->id, 6244, now()->year, now()->month);
                $plan = $clientPlan();

                $this->get(route('incentives.index'))
                    ->assertInertia(fn ($page) => $page
                        ->where('plans.data.0.nextTier.number', 2)
                        ->where('plans.data.0.nextTier.remaining', 3756)
                        ->where('plans.data.0.payableNow', 60));

                $this->post(route('incentives.pay', $plan))->assertSessionHasNoErrors();

                $payment = BonusPayment::sole();
                expect((float) $payment->amount)->toBe(60.0)
                    ->and($payment->tier_number)->toBe(1)
                    ->and($payment->paid_by)->toBe($this->branchAdmin->id)
                    ->and($plan->fresh()->status)->toBe(IncentivePlanStatusEnum::Achieved);

                $this->get(route('incentives.index'))
                    ->assertInertia(fn ($page) => $page
                        ->where('plans.data.0.payableNow', 0)
                        ->where('plans.data.0.tiers.0.paidBy', $this->branchAdmin->name)
                        ->whereNot('plans.data.0.tiers.0.paidAt', null));
            });

            it('refuses a second payout until a higher tier is reached', function () use ($clientPlan) {
                salesInvoice($this->branch->id, $this->employee->id, 6244, now()->year, now()->month);
                $plan = $clientPlan();

                $this->post(route('incentives.pay', $plan))->assertSessionHasNoErrors();
                $this->post(route('incentives.pay', $plan))->assertSessionHasErrors('incentive_plan_id');

                expect(BonusPayment::count())->toBe(1);
            });

            it('pays the difference once a higher tier is reached, never stacking (task 230)', function () use ($clientPlan) {
                salesInvoice($this->branch->id, $this->employee->id, 6244, now()->year, now()->month);
                $plan = $clientPlan();
                $this->post(route('incentives.pay', $plan))->assertSessionHasNoErrors();

                salesInvoice($this->branch->id, $this->employee->id, 4256, now()->year, now()->month);
                app(RecalculateIncentivePlanAction::class)->handle($plan->fresh());

                $this->get(route('incentives.index'))
                    ->assertInertia(fn ($page) => $page
                        ->where('plans.data.0.bonusAmount', 200)
                        ->where('plans.data.0.payableNow', 140)
                        ->where('plans.data.0.reachedTier', 2));

                $this->post(route('incentives.pay', $plan))->assertSessionHasNoErrors();

                expect(BonusPayment::orderBy('tier_number')->pluck('amount')->map(fn ($a) => (float) $a)->all())->toBe([60.0, 140.0])
                    ->and($plan->fresh()->bonusAmount())->toBe(200.0)
                    ->and($plan->fresh()->status)->toBe(IncentivePlanStatusEnum::Achieved);
            });

            it('skips an unpaid lower tier once a higher one is reached', function () use ($clientPlan) {
                salesInvoice($this->branch->id, $this->employee->id, 10500, now()->year, now()->month);
                $plan = $clientPlan();

                $this->post(route('incentives.pay', $plan))->assertSessionHasNoErrors();

                $payment = BonusPayment::sole();
                expect((float) $payment->amount)->toBe(200.0)
                    ->and($payment->tier_number)->toBe(2);
            });

            // The client's example (8-11.pdf page 4): 100 / 300 / 600 ⇒ reaching the third = 600,
            // not 1,000.
            $fixedPlan = function (): IncentivePlan {
                test()->post(route('incentives.store'), [
                    'user_id' => test()->employee->id,
                    'period_month' => now()->month,
                    'period_year' => now()->year,
                    'bonus_type' => 'fixed',
                    'tiers' => [['threshold' => 10000, 'value' => 100], ['threshold' => 15000, 'value' => 300], ['threshold' => 20000, 'value' => 600]],
                ])->assertSessionHasNoErrors();

                return IncentivePlan::latest('id')->firstOrFail();
            };

            it('totals the highest tier only: 100 paid, then the third tier pays 500 and closes the plan', function () use ($fixedPlan) {
                salesInvoice($this->branch->id, $this->employee->id, 10500, now()->year, now()->month);
                $plan = $fixedPlan();
                $this->post(route('incentives.pay', $plan))->assertSessionHasNoErrors();

                salesInvoice($this->branch->id, $this->employee->id, 10000, now()->year, now()->month);
                $this->post(route('incentives.pay', $plan))->assertSessionHasNoErrors();

                expect(BonusPayment::orderBy('tier_number')->pluck('amount')->map(fn ($a) => (float) $a)->all())->toBe([100.0, 500.0])
                    ->and($plan->fresh()->bonusAmount())->toBe(600.0)
                    ->and($plan->fresh()->status)->toBe(IncentivePlanStatusEnum::Paid);
            });

            it('does not claw back a plan stacked before task 230, and nets it from the next tier', function () use ($fixedPlan) {
                salesInvoice($this->branch->id, $this->employee->id, 15072.70, now()->year, now()->month);
                $plan = $fixedPlan();
                // The client's picture: the first and second were paid in full under the Task 214
                // rule = 400.
                BonusPayment::factory()->create(['incentive_plan_id' => $plan->id, 'tier_number' => 1, 'amount' => 100]);
                BonusPayment::factory()->create(['incentive_plan_id' => $plan->id, 'tier_number' => 2, 'amount' => 300]);

                $this->get(route('incentives.index'))
                    ->assertInertia(fn ($page) => $page
                        ->where('plans.data.0.bonusAmount', 300)
                        ->where('plans.data.0.paidAmount', 400)
                        ->where('plans.data.0.payableNow', 0));
                $this->post(route('incentives.pay', $plan))->assertSessionHasErrors('incentive_plan_id');

                salesInvoice($this->branch->id, $this->employee->id, 5000, now()->year, now()->month);
                $this->post(route('incentives.pay', $plan))->assertSessionHasNoErrors();

                expect((float) BonusPayment::where('tier_number', 3)->value('amount'))->toBe(200.0)
                    ->and((float) BonusPayment::sum('amount'))->toBe(600.0);
            });

            it('keeps a paid tier after a return drops below it, alerts, and locks editing', function () use ($clientPlan) {
                Notification::fake();
                $invoice = salesInvoice($this->branch->id, $this->employee->id, 6244, now()->year, now()->month);
                $plan = $clientPlan();
                $this->post(route('incentives.pay', $plan))->assertSessionHasNoErrors();

                refundIncentiveInvoice($invoice, 1000, $this->branchAdmin);

                expect((float) $plan->fresh()->achieved_amount)->toBe(5244.0)
                    ->and(BonusPayment::count())->toBe(1);
                Notification::assertSentTo($this->branchAdmin, IncentiveShortfallNotification::class);

                $this->delete(route('incentives.destroy', $plan))->assertForbidden();
            });
        });

        it('rejects duplicate thresholds and a bonus that does not rise with the tier', function (array $tiers) {
            $this->post(route('incentives.store'), [
                'user_id' => $this->employee->id,
                'period_month' => now()->month,
                'period_year' => now()->year,
                'bonus_type' => 'fixed',
                'tiers' => $tiers,
            ])->assertSessionHasErrors('tiers');

            expect(IncentivePlan::count())->toBe(0);
        })->with([
            'duplicate threshold' => [[['threshold' => 1000, 'value' => 10], ['threshold' => 1000, 'value' => 20]]],
            'bonus does not rise' => [[['threshold' => 1000, 'value' => 50], ['threshold' => 2000, 'value' => 50]]],
            'bonus falls' => [[['threshold' => 2000, 'value' => 10], ['threshold' => 1000, 'value' => 20]]],
        ]);

        it('replaces the tiers on update', function () use ($tieredPlan) {
            $plan = $tieredPlan(now()->year, now()->month);

            $this->put(route('incentives.update', $plan), [
                'user_id' => $this->employee->id,
                'period_month' => $plan->period_month,
                'period_year' => $plan->period_year,
                'bonus_type' => 'fixed',
                'tiers' => [['threshold' => 5000, 'value' => 300]],
            ])->assertSessionHasNoErrors();

            $plan->refresh();
            expect($plan->isMultiTier())->toBeFalse()
                ->and((float) $plan->target_amount)->toBe(5000.0)
                ->and($plan->bonusAmount())->toBe(300.0);
        });
    });
});
