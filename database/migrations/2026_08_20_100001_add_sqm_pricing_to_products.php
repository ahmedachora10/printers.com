<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 51: a product sold by the square meter (vinyl, stickers, a sign…). The agreed decision is
 * the service's own experience — "two dimensions multiplied", not a free decimal quantity: the POS
 * asks for the width, height and piece count, and the quantity is derived =
 * (width/100)×(height/100)×pieces, and stored on the line with the two dimensions. `selling_price`
 * for such a product is the **square meter price**.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_sqm')->default(false)->after('unit_id');
        });

        Schema::table('product_invoice_lines', function (Blueprint $table) {
            // A snapshot of the dimensions and piece count as sold — printed on the invoice, and
            // explains where the decimal quantity came from. They stay null for a line of a product
            // priced by the piece.
            $table->decimal('width_cm', 12, 2)->nullable()->after('qty');
            $table->decimal('height_cm', 12, 2)->nullable()->after('width_cm');
            $table->unsignedInteger('pieces')->nullable()->after('height_cm');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('is_sqm');
        });

        Schema::table('product_invoice_lines', function (Blueprint $table) {
            $table->dropColumn(['width_cm', 'height_cm', 'pieces']);
        });
    }
};
