<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 93 — the delivery fee on a service invoice.
 *
 * `shipping_fee` **includes VAT** like every price in the system (Task 37), and enters
 * `total_amount`, `vat_amount` and the ZATCA code — delivery is a taxable service.
 *
 * But it is **excluded from every commission base and from loyalty points**, in the client's own
 * words in red: "computing commissions after deducting the delivery value". The exclusion is in
 * `CalculateServiceInvoiceAction`, by separating `$servicesNet` from `$netBeforeVat`.
 *
 * The default is zero, so every existing invoice keeps its figures to the letter: no data
 * migration, no recalculation and no effect on commission already paid.
 *
 * `shipping_address` is a text snapshot, not a reference: editing the customer's address book later
 * does not change what was printed on an invoice. `customer_address_id` stays as a reference for
 * analysis only, and becomes null if the address is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_invoices', function (Blueprint $table) {
            $table->decimal('shipping_fee', 12, 2)->default(0)->after('points_discount');
            $table->foreignId('shipping_provider_id')->nullable()->after('shipping_fee')
                ->constrained('delivery_providers')->nullOnDelete();
            $table->foreignId('shipping_zone_id')->nullable()->after('shipping_provider_id')
                ->constrained('delivery_zones')->nullOnDelete();
            $table->decimal('shipping_distance_km', 8, 2)->nullable()->after('shipping_zone_id');
            $table->foreignId('customer_address_id')->nullable()->after('shipping_distance_km')
                ->constrained('customer_addresses')->nullOnDelete();
            $table->text('shipping_address')->nullable()->after('customer_address_id');
        });
    }

    public function down(): void
    {
        Schema::table('service_invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignKey('shipping_provider_id');
            $table->dropConstrainedForeignKey('shipping_zone_id');
            $table->dropConstrainedForeignKey('customer_address_id');
            $table->dropColumn(['shipping_fee', 'shipping_distance_km', 'shipping_address']);
        });
    }
};
