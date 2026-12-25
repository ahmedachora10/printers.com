<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 74: a deduction management applies to an employee — underperformance, a mistake in
 * execution, not keeping to their duties, or another case — with both its reason and value.
 *
 * An independent item that rewrites no published figure: `commission_ledger` and `bonus_payments`
 * are immutable tables, and injecting the deduction into either would have distorted the commission
 * report and the settlements. So the deduction is shown next to what is due and does not touch it.
 *
 * ⚠️ IMMUTABLE after insert — like its counterpart `bonus_payments`: no edit and no deletion, and
 * cancelling is done with a reversing entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_deductions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('reason', 50);
            // Required text when the reason is "other" — the client asked for the reason and the
            // value together.
            $table->string('reason_note', 255)->nullable();
            $table->foreignId('deducted_by')->constrained('users');
            $table->timestamp('deducted_at');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'deducted_at']);
            $table->index(['user_id', 'deducted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_deductions');
    }
};
