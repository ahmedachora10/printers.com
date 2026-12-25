<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 47 (the same as Task 30): a price list with independent data per branch.
 *
 * The tree (categories and subcategories) stays general — a branch does not invent its categories —
 * and only the price became owned: `branch_id = NULL` is a general price every branch sees (as all
 * existing rows are, so no data is affected), and a filled `branch_id` is a specific branch's price
 * that overrides the general one when they share a name within the same subcategory.
 *
 * Uniqueness moved from (subcategory_id, name) to (subcategory_id, branch_id, name) so that a
 * branch's price coexists with the general one. Note: MySQL and SQLite treat NULLs as distinct
 * values, so this index does not prevent two general prices with the same name — uniqueness among
 * general prices is guarded in the Form Request with a whereNull('branch_id') rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_prices', function (Blueprint $table) {
            $table->foreignId('branch_id')
                ->nullable()
                ->after('subcategory_id')
                ->constrained('branches')
                ->cascadeOnDelete();

            $table->dropUnique(['subcategory_id', 'name']);
            $table->unique(['subcategory_id', 'branch_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::table('catalog_prices', function (Blueprint $table) {
            $table->dropUnique(['subcategory_id', 'branch_id', 'name']);
            $table->dropConstrainedForeignId('branch_id');
            $table->unique(['subcategory_id', 'name']);
        });
    }
};
