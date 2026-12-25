<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Task 187 — an expense is linked to more than one invoice, each with its share of the amount.
     * The old link (`expenses.service_invoice_id`, Task 112) is moved to a row with the full amount
     * and the column is then dropped — a single source for the link.
     *
     * The order is deliberate: SQLite rebuilds `expenses` when the column is dropped, and inside
     * the transaction that fires the cascading delete of rows from a table referencing it — so the
     * pivot table is created after the rebuild, and the links are held in memory in between.
     */
    public function up(): void
    {
        $links = DB::table('expenses')->whereNotNull('service_invoice_id')->get(['id', 'service_invoice_id', 'total']);

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('service_invoice_id');
        });

        Schema::create('expense_service_invoice', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_invoice_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->unique(['expense_id', 'service_invoice_id']);
        });

        $links->chunk(500)->each(fn ($chunk) => DB::table('expense_service_invoice')->insert($chunk->map(fn ($row) => [
            'expense_id' => $row->id,
            'service_invoice_id' => $row->service_invoice_id,
            'amount' => $row->total,
        ])->all()));
    }

    public function down(): void
    {
        // An expense with several invoices goes back to the first of them.
        $links = DB::table('expense_service_invoice')
            ->selectRaw('expense_id, MIN(service_invoice_id) as invoice_id')
            ->groupBy('expense_id')
            ->get();

        Schema::dropIfExists('expense_service_invoice');

        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('service_invoice_id')->nullable()->after('branch_id')->constrained()->nullOnDelete();
        });

        $links->each(fn ($row) => DB::table('expenses')->where('id', $row->expense_id)->update(['service_invoice_id' => $row->invoice_id]));
    }
};
