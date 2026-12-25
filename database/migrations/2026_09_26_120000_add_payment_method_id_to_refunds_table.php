<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 131 — how the amount was refunded to the customer, written on the refund itself.
 *
 * Without it the sales report attributed the refund to the invoice header's method, which is null
 * for every invoice settled by a deposit and payments ⇒ subtracted from "unspecified". Old ones
 * stay null and are attributed to the invoice's method as before (COALESCE in the report).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->foreignId('payment_method_id')->nullable()->after('shipping_refunded')
                ->constrained('payment_methods')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_method_id');
        });
    }
};
