<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * أجوبة العميل (السؤال 5): عمولة الموظف مبلغٌ ثابت للوحدة بدل النسبة — والسطر
 * يحفظ لقطته، فإعادة الحساب (خصمٌ إضافي، تعديل) تعرف أنه ثابت.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_services', function (Blueprint $table) {
            // null = نسبة (commission_override_pct)؛ قيمةٌ = مبلغٌ ثابت لكل وحدة.
            $table->decimal('commission_amount', 12, 2)->nullable()->after('commission_override_pct');
        });

        Schema::table('service_invoice_lines', function (Blueprint $table) {
            $table->decimal('commission_fixed', 12, 2)->nullable()->after('commission_pct');
        });
    }

    public function down(): void
    {
        Schema::table('service_invoice_lines', fn (Blueprint $table) => $table->dropColumn('commission_fixed'));
        Schema::table('user_services', fn (Blueprint $table) => $table->dropColumn('commission_amount'));
    }
};
