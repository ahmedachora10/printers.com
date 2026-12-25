<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 50 (and the stock part of Task 54): linking a service's materials to stock. "Materials cost"
 * was a manual accounting figure that did not touch stock at all; here a material is defined as a
 * real product with a consumption quantity per unit of the service, so approving the invoice
 * deducts it from stock and returning the invoice restores it.
 *
 * `qty_per_unit` is decimal because banner material is consumed by the square meter (Task 51), and
 * the unit meant is **the quantity billed on the line**: the piece count for a service sold by the
 * piece, and the line's area in square meters for a service priced by the meter — so a meter of
 * vinyl per meter sold.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_service_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_service_id')->constrained('branch_services')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('qty_per_unit', 12, 2);
            $table->timestamps();

            $table->unique(['branch_service_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_service_materials');
    }
};
