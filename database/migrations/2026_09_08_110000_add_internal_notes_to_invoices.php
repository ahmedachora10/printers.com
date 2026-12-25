<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 95 — an internal note for employees and management: execution instructions or an alert for
 * the accountant, neither seen by the customer nor printed on any sheet.
 *
 * A **third** field, not a change to the two existing ones: `notes` on the invoice are the notes to
 * the customer, printed below the items since Task 26, and `service_invoice_lines.notes` is a
 * service's detail printed under its name since Task 5. Changing the meaning of either would alter
 * many published invoices.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_invoices', function (Blueprint $table) {
            $table->text('internal_notes')->nullable()->after('notes');
        });

        Schema::table('product_invoices', function (Blueprint $table) {
            $table->text('internal_notes')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('service_invoices', function (Blueprint $table) {
            $table->dropColumn('internal_notes');
        });

        Schema::table('product_invoices', function (Blueprint $table) {
            $table->dropColumn('internal_notes');
        });
    }
};
