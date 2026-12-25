<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 241 — pricing tiers by quantity: [{to, price, min_price, max_price}] ordered by "to", and
 * the last may have no "to". null = no tiers, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_services', function (Blueprint $table) {
            $table->json('price_tiers')->nullable()->after('price_per_sqm');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->json('price_tiers')->nullable()->after('selling_price');
        });
    }

    public function down(): void
    {
        Schema::table('branch_services', fn (Blueprint $table) => $table->dropColumn('price_tiers'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('price_tiers'));
    }
};
