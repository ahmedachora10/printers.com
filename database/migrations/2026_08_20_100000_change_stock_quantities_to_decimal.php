<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 51: stock by the square meter. All stock quantities were `integer`, so selling "0.5 m²" was
 * impossible — it was rounded to a whole number. This migration widens only the column type along
 * the whole chain: stock movements, product invoice lines, the computed balance and the minimum,
 * stock count lines, and purchase order quantities (otherwise a per-meter material could only be
 * received in whole numbers).
 *
 * ⚠️ `stock_movements` is an insert-only table — no row in it is corrected or deleted. The change
 * here is to the **type**, not the rows: existing values stay as they are and read 12 → 12.00, and
 * their sum (which is `products.current_stock`) does not change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            // signed: inbound positive, outbound negative
            $table->decimal('qty', 12, 2)->change();
        });

        Schema::table('product_invoice_lines', function (Blueprint $table) {
            $table->decimal('qty', 12, 2)->change();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->decimal('min_stock_level', 12, 2)->default(0)->change();
            $table->decimal('current_stock', 12, 2)->default(0)->change();
        });

        Schema::table('stock_reconciliation_lines', function (Blueprint $table) {
            $table->decimal('system_qty', 12, 2)->change();
            $table->decimal('physical_qty', 12, 2)->change();
            $table->decimal('variance', 12, 2)->change();
        });

        Schema::table('purchase_order_lines', function (Blueprint $table) {
            $table->decimal('ordered_qty', 12, 2)->change();
            $table->decimal('received_qty', 12, 2)->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->integer('qty')->change();
        });

        Schema::table('product_invoice_lines', function (Blueprint $table) {
            $table->integer('qty')->change();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->integer('min_stock_level')->default(0)->change();
            $table->integer('current_stock')->default(0)->change();
        });

        Schema::table('stock_reconciliation_lines', function (Blueprint $table) {
            $table->integer('system_qty')->change();
            $table->integer('physical_qty')->change();
            $table->integer('variance')->change();
        });

        Schema::table('purchase_order_lines', function (Blueprint $table) {
            $table->integer('ordered_qty')->change();
            $table->integer('received_qty')->default(0)->change();
        });
    }
};
