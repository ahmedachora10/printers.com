<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 97 — the "cash method" flag: the sales report subtracts expenses from cash alone, and
 * nothing but the name indicated cash — and the client edits the name. Existing ones are flagged by
 * a name starting with the Arabic word for cash, and later ones are set from the payment methods
 * screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->boolean('is_cash')->default(false)->after('requires_attachment');
        });

        DB::table('payment_methods')->where('name', 'like', 'نقد%')->update(['is_cash' => true]);
    }

    public function down(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropColumn('is_cash');
        });
    }
};
