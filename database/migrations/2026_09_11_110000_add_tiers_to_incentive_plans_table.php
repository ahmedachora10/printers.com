<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 105 — several tiers for an incentive plan: [{threshold, value}] ordered by threshold.
 *
 * NULL = a single-tier plan, which is (target_amount, bonus_value) — every existing plan — so there
 * is no data migration and no existing incentive changes. The lowest tier is always copied to the
 * two columns, so every reader of the target stays right.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('incentive_plans', function (Blueprint $table) {
            $table->json('tiers')->nullable()->after('bonus_value');
        });
    }

    public function down(): void
    {
        Schema::table('incentive_plans', function (Blueprint $table) {
            $table->dropColumn('tiers');
        });
    }
};
