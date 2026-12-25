<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Independent quotations (services and products) — separate from invoices, so they enter
     * neither sales nor commission. `data` is a snapshot of the invoice calculator as the quotation
     * was computed (lines and totals), from which it is printed and reopened in the POS.
     */
    public function up(): void
    {
        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->string('quotation_number');
            $table->string('type');
            $table->foreignId('branch_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('customer_id')->nullable()->constrained();
            $table->string('status')->default('new');
            $table->json('data');
            $table->decimal('total_amount', 12, 2);
            $table->text('rejection_reason')->nullable();
            // The invoice resulting from the conversion — its table is known from `type`.
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->string('invoice_number')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['branch_id', 'quotation_number']);
            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quotations');
    }
};
