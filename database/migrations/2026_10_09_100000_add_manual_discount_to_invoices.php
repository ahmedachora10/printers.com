<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A discount the accountant or manager adds to an invoice whose settlement is not complete —
 * usually after a deposit, when less than the recorded amount is agreed with the customer. It is
 * subtracted after points and before shipping.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['service_invoices', 'product_invoices'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->decimal('manual_discount', 12, 2)->default(0)->after('points_discount');
            });
        }
    }

    public function down(): void
    {
        foreach (['service_invoices', 'product_invoices'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('manual_discount'));
        }
    }
};
