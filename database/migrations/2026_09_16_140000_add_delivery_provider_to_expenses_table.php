<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Task 111 — settling the driver's wage is an expense linked to the order (service_invoice_id)
     * and its driver. The presence of delivery_provider_id is what makes an expense a "delivery
     * settlement": no second table to carry the amount, the source, who and when all over again.
     */
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('delivery_provider_id')->nullable()->after('service_invoice_id')->constrained();
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_provider_id');
        });
    }
};
