<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a product's cost comes off the employee's commission base. True everywhere, as it has
 * always been; the line keeps the choice it was sold under, so a later change leaves saved invoices
 * alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_services', function (Blueprint $table) {
            $table->boolean('deduct_materials')->default(true)->after('materials_cost');
        });

        Schema::table('service_invoice_lines', function (Blueprint $table) {
            $table->boolean('deduct_materials')->default(true)->after('materials_total');
        });
    }

    public function down(): void
    {
        Schema::table('branch_services', fn (Blueprint $table) => $table->dropColumn('deduct_materials'));
        Schema::table('service_invoice_lines', fn (Blueprint $table) => $table->dropColumn('deduct_materials'));
    }
};
