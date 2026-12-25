<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 100 — the internal thread on a service invoice, replacing Task 95's field, which gets
 * overwritten. Product invoices stay on their field.
 *
 * - invoice_messages: one message per row, never replaced. Who edited or deleted it and its old
 *   text are in activity_log, not in columns here.
 * - invoice_thread_participants: whoever sent, was mentioned or opened the thread, with their read
 *   position — unread and "read" are derived from it, and it is what lets a mentioned employee in.
 * - Closing is two columns on the invoice: a threads table would be 1:1 for two columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_invoice_id')->constrained()->cascadeOnDelete();
            // NULL = the Task 95 note migrated below, with no known author.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Empty when the message is an attachment alone.
            $table->text('body')->nullable();
            $table->timestamp('actioned_at')->nullable();
            $table->foreignId('actioned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['service_invoice_id', 'id']);
        });

        Schema::create('invoice_thread_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_invoice_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('last_read_message_id')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'service_invoice_id']);
        });

        Schema::table('service_invoices', function (Blueprint $table) {
            $table->timestamp('messages_closed_at')->nullable();
            $table->foreignId('messages_closed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        // What was written in the old field becomes the first message in its invoice's thread,
        // dated at the invoice's last update. The column itself stays until the migration is
        // confirmed in production.
        DB::table('service_invoices')
            ->whereNotNull('internal_notes')
            ->where('internal_notes', '!=', '')
            ->orderBy('id')
            ->select(['id', 'internal_notes', 'updated_at'])
            ->chunk(500, function ($invoices) {
                DB::table('invoice_messages')->insert($invoices->map(fn ($invoice) => [
                    'service_invoice_id' => $invoice->id,
                    'user_id' => null,
                    'body' => $invoice->internal_notes,
                    'created_at' => $invoice->updated_at,
                    'updated_at' => $invoice->updated_at,
                ])->all());
            });
    }

    public function down(): void
    {
        Schema::table('service_invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('messages_closed_by');
            $table->dropColumn('messages_closed_at');
        });

        Schema::dropIfExists('invoice_thread_participants');
        Schema::dropIfExists('invoice_messages');
    }
};
