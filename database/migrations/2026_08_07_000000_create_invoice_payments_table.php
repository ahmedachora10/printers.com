<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice payments: the deposit and the payments after it on a single invoice (products or
 * services).
 *
 * The table is insert-only — along the lines of commission_ledger: no UPDATE and no DELETE after
 * insertion. A wrong payment is corrected by inserting an opposite negative payment, so the
 * collection trail stays complete and auditable. That is why the table has no deleted_at, and the
 * amount accepts a negative sign.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_payments', function (Blueprint $table) {
            $table->id();
            // A product or service invoice — the full class name is stored (there is no morph map
            // in the project).
            $table->morphs('invoice');
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            // The payment method of each payment separately: the deposit may be paid in cash and
            // the rest by transfer.
            $table->foreignId('payment_method_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->timestamp('paid_at');
            $table->foreignId('recorded_by')->constrained('users');
            $table->text('notes')->nullable();
            $table->timestamps();

            // The sales report and the daily report read realized revenue by branch and collection
            // date.
            $table->index(['branch_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_payments');
    }
};
