<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 89 — approval used to write over the request line: the item name the employee wrote became
 * the product's name, the requested quantity became the approved one, and the estimated price
 * became the approved cost. So what was requested was erased at the moment of the decision, with no
 * copy of it in any table or activity log.
 *
 * From now on the existing columns mean **what the employee requested** alone, and the decision is
 * written here — the request is one fact and the decision another, and the view screen puts them
 * side by side.
 *
 * ⚠️ What was approved before this migration lost its original for good; nothing here restores it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_request_lines', function (Blueprint $table) {
            $table->foreignId('approved_product_id')->nullable()->after('product_id')
                ->constrained('products')->nullOnDelete();
            $table->decimal('approved_qty', 12, 2)->nullable()->after('qty');
            $table->boolean('approved_is_sqm')->nullable()->after('is_sqm');
            $table->decimal('approved_unit_cost', 12, 2)->nullable()->after('estimated_unit_cost');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_request_lines', function (Blueprint $table) {
            $table->dropForeign(['approved_product_id']);
            $table->dropColumn(['approved_product_id', 'approved_qty', 'approved_is_sqm', 'approved_unit_cost']);
        });
    }
};
