<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A delivery requested after the invoice is approved: recorded by any user and approved by the
 * accountant.
 *
 * A pending request = `requested_by` without `approved_at`, and it enters neither the invoice's fee
 * nor the delivery statement until approved. POS deliveries have no `requested_by`, so they stay as
 * they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_invoice_shipments', function (Blueprint $table) {
            $table->foreignId('requested_by')->nullable()->after('fee')->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('requested_by');
        });
    }

    public function down(): void
    {
        Schema::table('service_invoice_shipments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('requested_by');
            $table->dropColumn('approved_at');
        });
    }
};
