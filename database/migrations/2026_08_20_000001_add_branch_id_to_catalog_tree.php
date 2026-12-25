<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 47 — the extension: a complete catalogue tree per branch.
 *
 * The first step gave only the price to its branch (`catalog_prices.branch_id`). This one extends
 * the independence up the tree: the category and the subcategory each now have an owner. `branch_id
 * = NULL` is a general row every branch sees — as all existing rows are, so no data was affected —
 * and a filled `branch_id` is a row a branch manager created, so it appears only in their branch
 * and to the super admin.
 *
 * The tree is **additive, not overriding**: a branch sees the general rows + what it added, and
 * hides no general row. The only override in the catalogue is overriding a **price** by name within
 * a subcategory, which is where the money actually matters.
 *
 * No unique index on names here: neither table ever carried one, and production may hold existing
 * duplicate names — so uniqueness within a scope is guarded in the Form Requests.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_categories', function (Blueprint $table) {
            $table->foreignId('branch_id')
                ->nullable()
                ->after('id')
                ->constrained('branches')
                ->cascadeOnDelete();

            $table->index(['branch_id', 'is_active', 'sort_order']);
        });

        Schema::table('catalog_subcategories', function (Blueprint $table) {
            $table->foreignId('branch_id')
                ->nullable()
                ->after('id')
                ->constrained('branches')
                ->cascadeOnDelete();

            $table->index(['branch_id', 'is_active', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::table('catalog_subcategories', function (Blueprint $table) {
            $table->dropIndex(['branch_id', 'is_active', 'sort_order']);
            $table->dropConstrainedForeignId('branch_id');
        });

        Schema::table('catalog_categories', function (Blueprint $table) {
            $table->dropIndex(['branch_id', 'is_active', 'sort_order']);
            $table->dropConstrainedForeignId('branch_id');
        });
    }
};
