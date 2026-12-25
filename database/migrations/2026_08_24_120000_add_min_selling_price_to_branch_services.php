<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A floor on the service's selling price (Task 64): the employee does not sell below it — the
 * mirror of `max_selling_price`, added by migration 2026_08_20_120000. The field is optional, and
 * NULL means the price is open from below as it was before this migration, so no existing service
 * changes.
 *
 * The number's meaning follows the service's pricing type as the cap's does: a "per unit" service
 * has its limit compared to the unit price, and a "per square meter" one to the meter price — which
 * is what the employee types on the line since a meter line's price became a meter price rather
 * than a piece price.
 *
 * This is one of two floors: the second is the line's materials cost (Task 65), and the effective
 * one is the higher.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_services', function (Blueprint $table) {
            $table->decimal('min_selling_price', 12, 2)->nullable()->after('max_selling_price');
        });
    }

    public function down(): void
    {
        Schema::table('branch_services', function (Blueprint $table) {
            $table->dropColumn('min_selling_price');
        });
    }
};
