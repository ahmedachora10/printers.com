<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 262(b) — "active / stopped" per branch (client answers 17/12, option b): a row = the
 * category is stopped in that branch, so it is not offered when adding a new product there, and old
 * products stay on it. A separate table rather than a column on branch_product_category: a general
 * category has no rows there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_category_stops', function (Blueprint $table) {
            $table->foreignId('product_category_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->primary(['product_category_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_category_stops');
    }
};
