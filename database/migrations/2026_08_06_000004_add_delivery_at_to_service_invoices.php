<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The date the work is due to the customer: an optional date and time captured when the service
 * invoice is issued, so the invoice list knows what is overdue and what is delivered today, and the
 * employee owning the invoice is reminded a day before. For service invoices only — a product sale
 * is delivered immediately.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_invoices', function (Blueprint $table) {
            $table->timestamp('delivery_at')->nullable()->after('notes');
            // The list is filtered by "due today / overdue", and the reminder command scans a
            // single day.
            $table->index('delivery_at');
        });
    }

    public function down(): void
    {
        Schema::table('service_invoices', function (Blueprint $table) {
            $table->dropIndex(['delivery_at']);
            $table->dropColumn('delivery_at');
        });
    }
};
