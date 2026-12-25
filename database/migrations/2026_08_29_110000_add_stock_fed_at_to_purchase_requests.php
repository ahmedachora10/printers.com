<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 68: approving an internal request now feeds the stock itself.
 *
 * Before this, something reached stock through two manual steps after approval: conversion to a
 * purchase order (M29) and then receiving it. Keeping both paths together enters the quantity
 * **twice** in `stock_movements` — an insert-only table where no row is corrected or deleted, so
 * the mistake can only be fixed with an adjustment entry. So a request that fed stock is stamped
 * with `stock_fed_at` and barred from conversion; requests approved before this migration stay
 * unstamped and are converted as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->timestamp('stock_fed_at')->nullable()->after('decided_at');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->dropColumn('stock_fed_at');
        });
    }
};
