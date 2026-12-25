<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 182: an invoice's commission may be written before its settlement is complete (when the
 * collected amount covers the floor). This stamp alone says "its commission was written" — the
 * existence of ledger rows is no marker, since an edit reverses and rewrites them. Its value is the
 * date it was earned (earned_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_invoices', function (Blueprint $table) {
            $table->timestamp('commission_earned_at')->nullable()->after('paid_at');
        });
    }

    public function down(): void
    {
        Schema::table('service_invoices', function (Blueprint $table) {
            $table->dropColumn('commission_earned_at');
        });
    }
};
