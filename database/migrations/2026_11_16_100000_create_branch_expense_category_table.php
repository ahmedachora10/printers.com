<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 238 — an expense category for several branches. Replaces the single branch_id (Task 102)
 * with a pivot table: no rows = general. Each restricted category moves with its branch, and
 * general ones stay general until the super admin restricts them.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The remains of an earlier run that failed midway on MySQL (DDL is not rolled back) —
        // rebuilt from branch_id, which was not dropped yet.
        Schema::dropIfExists('branch_expense_category');

        Schema::create('branch_expense_category', function (Blueprint $table) {
            $table->foreignId('expense_category_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->primary(['expense_category_id', 'branch_id']);
        });

        DB::table('branch_expense_category')->insertUsing(
            ['expense_category_id', 'branch_id'],
            DB::table('expense_categories')->whereNotNull('branch_id')->select('id', 'branch_id'),
        );

        Schema::table('expense_categories', function (Blueprint $table) {
            // The foreign key first: on MySQL the unique index (branch_id, name) is what backs it,
            // so the index is not dropped before it (1553).
            $table->dropForeign(['branch_id']);
            $table->dropUnique(['branch_id', 'name']);
            $table->dropColumn('branch_id');
        });
    }

    public function down(): void
    {
        Schema::table('expense_categories', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('id')->constrained()->nullOnDelete();
        });

        // A category for several branches goes back to the first of them — a single column holds no
        // more.
        foreach (DB::table('branch_expense_category')->orderBy('branch_id')->get() as $row) {
            DB::table('expense_categories')->where('id', $row->expense_category_id)->whereNull('branch_id')
                ->update(['branch_id' => $row->branch_id]);
        }

        Schema::table('expense_categories', function (Blueprint $table) {
            $table->unique(['branch_id', 'name']);
        });

        Schema::dropIfExists('branch_expense_category');
    }
};
