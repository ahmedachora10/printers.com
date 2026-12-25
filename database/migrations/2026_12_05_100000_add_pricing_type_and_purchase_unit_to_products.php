<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A product is priced by the piece, the square meter or the linear meter — `pricing_type` with
 * ServicePricingTypeEnum's own values, replacing the `is_sqm` flag.
 *
 * And one purchase unit with a factor: how many stock units are in the purchase unit (carton = 12
 * pieces, roll = 50 meters). Stock always stays in the product's unit, and a purchase order
 * captures the factor as a snapshot on its line, so editing the product later does not change an
 * old order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('pricing_type', 10)->default('unit')->after('unit_id');
            $table->foreignId('purchase_unit_id')->nullable()->after('pricing_type')->constrained('product_units')->nullOnDelete();
            $table->decimal('purchase_unit_factor', 12, 4)->nullable()->after('purchase_unit_id');
        });

        DB::table('products')->where('is_sqm', true)->update(['pricing_type' => 'sqm']);

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('is_sqm');
        });

        Schema::table('purchase_order_lines', function (Blueprint $table) {
            $table->foreignId('unit_id')->nullable()->after('product_id')->constrained('product_units')->nullOnDelete();
            $table->decimal('unit_factor', 12, 4)->default(1)->after('unit_id');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_order_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unit_id');
            $table->dropColumn('unit_factor');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_sqm')->default(false)->after('unit_id');
        });

        DB::table('products')->where('pricing_type', 'sqm')->update(['is_sqm' => true]);

        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('purchase_unit_id');
            $table->dropColumn(['pricing_type', 'purchase_unit_factor']);
        });
    }
};
