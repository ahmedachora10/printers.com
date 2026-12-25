<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A snapshot of the materials cost at invoicing time. It is deducted from the line's share of the
 * invoice's net value before computing the employee's commission, so they take no commission on a
 * cost the center bore.
 *
 * materials_cost = per unit, materials_total = × quantity. The total is stored unclamped (an actual
 * cost summed in reports); clamping at zero happens in the computation only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_invoice_lines', function (Blueprint $table) {
            $table->decimal('materials_cost', 12, 2)->default(0)->after('commission_amount');
            $table->decimal('materials_total', 12, 2)->default(0)->after('materials_cost');
        });
    }

    public function down(): void
    {
        Schema::table('service_invoice_lines', function (Blueprint $table) {
            $table->dropColumn(['materials_cost', 'materials_total']);
        });
    }
};
