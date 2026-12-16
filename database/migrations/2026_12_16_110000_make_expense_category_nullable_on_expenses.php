<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تاسك 259 — طلب الموظف يصل بلا فئة، ويختارها المحاسب عند قبوله. null لا يوجد
 * إلا على طلبٍ معلّق، والمعلّق خارج كل حساب (Expense::counted()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('expense_category_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('expense_category_id')->nullable(false)->change();
        });
    }
};
