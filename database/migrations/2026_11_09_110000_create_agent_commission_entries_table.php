<?php

use App\Actions\Agent\SyncAgentCommissionAction;
use App\Enums\InvoiceStatusEnum;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 217 — the agent's commission ledger: a row per collection step (payment, approval, refund)
 * at its date, like the employee's commission ledger (Task 191). A payout stamps the rows
 * (agent_payment_id) instead of stamping the invoice/the agent's row on it — the two old stamp
 * columns are no longer read.
 *
 * Sales and discount are recorded with it by the collected ratio, so everything concerning the
 * agent is dated by collection date like the sales report (Tasks 201–206).
 */
return new class extends Migration
{
    private const PAID = InvoiceStatusEnum::PAID->value;

    public function up(): void
    {
        Schema::create('agent_commission_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained('users');
            $table->foreignId('branch_id')->constrained();
            $table->morphs('invoice');
            $table->decimal('sales_amount', 12, 2)->default(0);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('rebate_amount', 12, 2)->default(0);
            $table->decimal('line_commission_amount', 12, 2)->default(0);
            $table->timestamp('earned_at');
            $table->foreignId('agent_payment_id')->nullable()->constrained();
            $table->timestamps();

            $table->index(['agent_id', 'earned_at']);
        });

        $now = now();

        // What was paid before the ledger: one row with the full amount, dated at payment and
        // stamped with its payout.
        DB::table('agent_commission_entries')->insertUsing(
            ['agent_id', 'branch_id', 'invoice_type', 'invoice_id', 'sales_amount', 'discount_amount', 'rebate_amount', 'line_commission_amount', 'earned_at', 'agent_payment_id', 'created_at', 'updated_at'],
            DB::table('service_invoice_agent as a')
                ->join('service_invoices as i', 'i.id', '=', 'a.service_invoice_id')
                ->whereNotNull('a.agent_payment_id')
                ->where('i.status', self::PAID)
                ->selectRaw('a.agent_id, i.branch_id, ?, i.id, i.total_amount, a.discount_amount, a.rebate_amount, a.line_commission_amount, COALESCE(i.paid_at, i.created_at), a.agent_payment_id, ?, ?', [ServiceInvoice::class, $now, $now]),
        );

        DB::table('agent_commission_entries')->insertUsing(
            ['agent_id', 'branch_id', 'invoice_type', 'invoice_id', 'sales_amount', 'discount_amount', 'rebate_amount', 'line_commission_amount', 'earned_at', 'agent_payment_id', 'created_at', 'updated_at'],
            DB::table('product_invoices')
                ->whereNotNull('agent_id')
                ->whereNotNull('agent_payment_id')
                ->where('status', self::PAID)
                ->selectRaw('agent_id, branch_id, ?, id, total_amount, agent_discount, agent_rebate, 0, COALESCE(paid_at, created_at), agent_payment_id, ?, ?', [ProductInvoice::class, $now, $now]),
        );

        // And what was not paid is written by the collected ratio, each payment at its date — and
        // what was paid above is not repeated.
        $sync = app(SyncAgentCommissionAction::class);
        $collected = [self::PAID, InvoiceStatusEnum::PARTIALLY_PAID->value];

        ServiceInvoice::query()->whereIn('status', $collected)->whereHas('invoiceAgents')
            ->each(fn (ServiceInvoice $invoice) => $sync->handle($invoice, $invoice->paid_at ?? $now));
        ProductInvoice::query()->whereIn('status', $collected)->whereNotNull('agent_id')
            ->each(fn (ProductInvoice $invoice) => $sync->handle($invoice, $invoice->paid_at ?? $now));
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_commission_entries');
    }
};
