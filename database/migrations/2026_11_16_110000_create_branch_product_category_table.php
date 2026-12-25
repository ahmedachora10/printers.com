<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 237 — a product category for one branch or several. No rows = general; all existing
 * categories stay general until the super admin restricts them by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_product_category', function (Blueprint $table) {
            $table->foreignId('product_category_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->primary(['product_category_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_product_category');
    }
};
