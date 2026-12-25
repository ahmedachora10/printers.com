<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 69: the option "deduct the materials cost from the commission owner's commission".
 *
 * The employee's commission has been computed since Task 7 on (line net − materials), whereas the
 * commission owner's is computed on the full line net. The client wants them equal **in some
 * cases**, not all, so the option is written on each branch's terms — `agent_branch` is the source
 * of truth since Task 20-D — with a counterpart in `agent_profiles` just as `rate` has, since that
 * is what fills the row when a new branch is linked.
 *
 * The default `false` = today's behavior, unchanged for any existing agent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_branch', function (Blueprint $table) {
            $table->boolean('deduct_materials')->default(false)->after('rate');
        });

        Schema::table('agent_profiles', function (Blueprint $table) {
            $table->boolean('deduct_materials')->default(false)->after('rate');
        });
    }

    public function down(): void
    {
        Schema::table('agent_branch', function (Blueprint $table) {
            $table->dropColumn('deduct_materials');
        });

        Schema::table('agent_profiles', function (Blueprint $table) {
            $table->dropColumn('deduct_materials');
        });
    }
};
