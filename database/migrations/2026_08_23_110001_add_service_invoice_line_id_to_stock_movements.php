<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Attributes the stock movement to the service line that consumed it. The movement's reference
 * stays the invoice as it is — deduction and return rest on it — and this column is an addition for
 * the report alone: an invoice with two services sharing the same product cannot have its
 * consumption attributed to a specific service without it.
 *
 * Adding a column touches no existing row, so the "insert-only table" rule holds; movements from
 * before the migration keep the column empty and are shown in the report as not attributed to a
 * service.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('service_invoice_line_id')
                ->nullable()
                ->after('reference_type')
                ->constrained('service_invoice_lines')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('service_invoice_line_id');
        });
    }
};
