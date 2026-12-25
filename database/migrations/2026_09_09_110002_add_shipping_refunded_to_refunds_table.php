<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 93 — the accountant's decision on refunding the delivery value, written on the refund
 * itself.
 *
 * The client settled that the refund is **the accountant's decision in each case**: the driver may
 * have gone and paid for fuel, or the order may not have been shipped at all.
 *
 * Inferring the shipping share proportionally from the refund amount is not enough: the inference
 * contradicts the accountant's decision every time — either it subtracts from cumulative spend
 * shipping that was not refunded, or it keeps in it shipping that was. The decision is written
 * explicitly and read explicitly.
 *
 * The default is zero, so every existing refund stays as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            // How much of `amount` was a refund of the delivery value — a part of it, not an
            // addition to it.
            $table->decimal('shipping_refunded', 12, 2)->default(0)->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn('shipping_refunded');
        });
    }
};
