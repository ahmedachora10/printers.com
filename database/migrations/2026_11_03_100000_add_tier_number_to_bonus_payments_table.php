<?php

use App\Models\IncentivePlan;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 214: each tier is paid independently — a row in bonus_payments per tier, and the unique
 * index prevents paying the same tier twice.
 *
 * Old rows: a single-tier plan = 1, and in one with tiers only the highest reached was paid (Task
 * 105) — and the plan is frozen since payment, so its number is derived from achieved_amount.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bonus_payments', function (Blueprint $table) {
            $table->unsignedTinyInteger('tier_number')->default(1)->after('incentive_plan_id');
        });

        IncentivePlan::query()
            ->whereNotNull('tiers')
            ->whereHas('bonusPayments')
            ->each(fn (IncentivePlan $plan) => DB::table('bonus_payments')
                ->where('incentive_plan_id', $plan->id)
                ->update(['tier_number' => $plan->reachedTier()['number'] ?? 1]));

        Schema::table('bonus_payments', function (Blueprint $table) {
            $table->unique(['incentive_plan_id', 'tier_number']);
        });
    }

    public function down(): void
    {
        Schema::table('bonus_payments', function (Blueprint $table) {
            $table->dropUnique(['incentive_plan_id', 'tier_number']);
            $table->dropColumn('tier_number');
        });
    }
};
