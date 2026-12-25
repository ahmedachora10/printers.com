<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Loyalty points are only deducted from the customer's balance when the invoice is approved. This
 * column is the moment of the actual deduction: as long as it is empty, the points recorded on the
 * invoice are **reserved**, not deducted — subtracted from the balance available to any other
 * invoice, and untouched in the customers table.
 *
 * Invoices from before this change deducted the points at creation, so they are all stamped with
 * their creation date: their balances were actually deducted, and the new rule applies to what
 * comes after.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['service_invoices', 'product_invoices'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->timestamp('points_redeemed_at')->nullable()->after('points_discount');
            });

            DB::table($table)
                ->where('points_redeemed', '>', 0)
                ->update(['points_redeemed_at' => DB::raw('created_at')]);
        }
    }

    public function down(): void
    {
        foreach (['service_invoices', 'product_invoices'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn('points_redeemed_at');
            });
        }
    }
};
