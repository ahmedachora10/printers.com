<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The invoice list is filtered by branch and creation date range together, so the composite index
 * saves scanning all of a branch's invoices. The single branch_id index stays: it backs the foreign
 * key in MySQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['service_invoices', 'product_invoices'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->index(['branch_id', 'created_at']));
        }
    }

    public function down(): void
    {
        foreach (['service_invoices', 'product_invoices'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropIndex(['branch_id', 'created_at']));
        }
    }
};
