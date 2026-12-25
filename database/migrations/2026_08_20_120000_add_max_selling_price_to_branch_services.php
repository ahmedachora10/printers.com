<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A cap on the service's selling price: the employee does not sell above it. The field is optional
 * — NULL means the price is open as it was before this migration, so no existing service changes.
 *
 * The number's meaning follows the service's pricing type: a "per unit" service has its cap
 * compared to the unit price, and a "per square meter" one has it compared to the line's effective
 * meter price (price ÷ area) — since the piece price there follows the dimensions, a fixed cap on
 * it is meaningless.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_services', function (Blueprint $table) {
            $table->decimal('max_selling_price', 12, 2)->nullable()->after('max_discount_pct');
        });
    }

    public function down(): void
    {
        Schema::table('branch_services', function (Blueprint $table) {
            $table->dropColumn('max_selling_price');
        });
    }
};
