<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 102 — "expense categories should be independent per branch".
 *
 * On the payment methods rule from Task 59: NULL = a general category every branch sees, and a
 * value = a category owned by its branch alone. Existing categories stay NULL, so no expense
 * changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expense_categories', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $table->timestamps();
            // The constraint does not see the general NULL row; preventing a general name from
            // being repeated within a branch is handled by the Form Request.
            $table->unique(['branch_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::table('expense_categories', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->dropUnique(['branch_id', 'name']);
            $table->dropColumn(['branch_id', 'created_at', 'updated_at']);
        });
    }
};
