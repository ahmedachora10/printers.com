<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 283 (client answers of 24/12/2026).
 *
 * - account_reconciliations.figures_changed_at: a refund was edited after approval, so the system
 *   figures differ from the frozen ones — a mark for the manager to review.
 * - incentive_plans.carry_due: what is deducted from the employee's next bonus (a refund edit
 *   lowered what a paid plan is due). carry_settled: what was settled of it — negative on the plan
 *   that was overpaid, positive on the one whose bonus it was deducted from — so bonus_payments
 *   stays the cash that actually left and is not touched.
 * - The unique index (plan, tier) is lifted: a tier whose deduction was settled and whose refund
 *   was then undone is paid a second time. What prevents paying twice is the plan lock and
 *   payableNow in PayBonusAction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_reconciliations', function (Blueprint $table) {
            $table->timestamp('figures_changed_at')->nullable()->after('approved_at');
        });

        Schema::table('incentive_plans', function (Blueprint $table) {
            $table->decimal('carry_due', 12, 2)->default(0)->after('achieved_amount');
            $table->decimal('carry_settled', 12, 2)->default(0)->after('carry_due');
        });

        // MySQL 1553: the foreign key needs an index before the unique one is dropped.
        Schema::table('bonus_payments', fn (Blueprint $table) => $table->index('incentive_plan_id'));
        Schema::table('bonus_payments', fn (Blueprint $table) => $table->dropUnique(['incentive_plan_id', 'tier_number']));
    }

    public function down(): void
    {
        Schema::table('bonus_payments', fn (Blueprint $table) => $table->unique(['incentive_plan_id', 'tier_number']));
        Schema::table('bonus_payments', fn (Blueprint $table) => $table->dropIndex(['incentive_plan_id']));
        Schema::table('incentive_plans', fn (Blueprint $table) => $table->dropColumn(['carry_due', 'carry_settled']));
        Schema::table('account_reconciliations', fn (Blueprint $table) => $table->dropColumn('figures_changed_at'));
    }
};
