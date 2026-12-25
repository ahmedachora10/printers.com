<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What does unit_price measure on this line? The price on a line of a service priced by the square
 * meter became "the meter price" rather than "the piece price", and the total = quantity × area ×
 * price. Lines saved before this change carry the piece price and are not rewritten — so this
 * column is what tells them apart: 'sqm' a meter price, 'unit' a unit price, and null an old line
 * read in its previous meaning (a piece price for services priced by the meter), so its totals stay
 * as printed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_invoice_lines', function (Blueprint $table) {
            $table->string('unit_price_basis', 10)->nullable()->after('height_cm');
        });
    }

    public function down(): void
    {
        Schema::table('service_invoice_lines', function (Blueprint $table) {
            $table->dropColumn('unit_price_basis');
        });
    }
};
