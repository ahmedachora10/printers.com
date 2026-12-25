<?php

namespace App\Actions\ServiceInvoice;

use App\Actions\Incentive\RecalculateIncentivePlanAction;
use App\Actions\Loyalty\EarnLoyaltyPointsAction;
use App\Actions\Loyalty\RedeemLoyaltyPointsAction;
use App\Actions\ServiceInvoice\Concerns\WritesServiceInvoiceLines;
use App\Enums\InvoiceStatusEnum;
use App\Models\ServiceInvoice;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Settles a service invoice: marks it paid, stamps paid_at, writes the employee's commission
 * ledger, spends the points the customer redeemed on it, credits the points it earned, and draws
 * the services' materials out of stock. Commission, points (redeemed and earned) and stock are all
 * only realised once the invoice becomes paid (approved).
 *
 * This is the single approval path. It is reached either by an accountant approving the whole
 * invoice from the review queue, or by the final instalment completing an invoice that was being
 * paid off (deposit + later payments) — in which case RecordInvoicePaymentAction calls it with that
 * last payment's moment as $paidAt. Being the only path, it is where the materials sufficiency
 * check lives, not the controller: approval and payment completion both go through it. Only an
 * invoice that still awaits money (due or partially paid) can be settled here, so the ledger and
 * the points are never written twice.
 */
class MarkServiceInvoicePaidAction
{
    use WritesServiceInvoiceLines;

    public function __construct(
        private readonly EarnLoyaltyPointsAction $earnLoyaltyPoints,
        private readonly RedeemLoyaltyPointsAction $redeemLoyaltyPoints,
        private readonly ConsumeServiceMaterialsAction $consumeMaterials,
        private readonly ResolveMaterialsRequirementAction $resolveRequirement,
        private readonly RecalculateIncentivePlanAction $recalculateIncentive,
    ) {}

    public function handle(
        ServiceInvoice $invoice,
        ?CarbonInterface $paidAt = null,
        bool $confirmedShortage = false,
    ): ServiceInvoice {
        if (! $invoice->status->acceptsPayment()) {
            throw ValidationException::withMessages([
                'status' => 'لا يمكن اعتماد الدفع إلا لفاتورة آجلة أو مدفوعة جزئياً.',
            ]);
        }

        $this->assertStock($invoice, $confirmedShortage);

        return DB::transaction(function () use ($invoice, $paidAt) {
            $invoice->update([
                'status' => InvoiceStatusEnum::PAID,
                // An invoice settled in instalments: the paid date is the moment of the last
                // payment, not of approval.
                'paid_at' => $paidAt ?? now(),
            ]);

            $this->realise($invoice);

            return $invoice;
        });
    }

    /**
     * What approval writes: commission, redeemed and earned points, materials issue, and
     * incentives. Also called when editing an approved invoice after its old effect is undone. Runs
     * inside the caller's transaction.
     */
    public function realise(ServiceInvoice $invoice): void
    {
        // The invoice is now approved, so the employee earns the rest of their
        // commission — what the partial payments already wrote stays (task 191).
        $this->syncCommissionLedger($invoice, $invoice->paid_at ?? now());

        // Now that the invoice is approved, its reserved points are deducted from the customer's
        // balance: before approval the discount showed on the invoice only and the balance was
        // untouched. Deduct before earning, so earning reads an updated balance.
        $this->redeemLoyaltyPoints->handle($invoice);

        // Credit points now that the invoice is paid; no-ops for ineligible
        // customers (corporate, agent-linked, or inactive loyalty config).
        $this->earnLoyaltyPoints->handle($invoice);

        // Task 50: the service carried out consumed its materials — deducted from stock now. The
        // actor here is the approver (accountant/branch manager), not the invoice owner.
        $this->consumeMaterials->consume($invoice, (int) (auth()->id() ?? $invoice->user_id));

        // Task 160: an approved invoice enters its owner's incentive achieved amount.
        $this->recalculateIncentive->refreshForInvoice($invoice);
    }

    /**
     * A product sold as a service leaves stock with the first payment — the customer took it — not
     * at full settlement like service materials. Runs inside the payment's transaction.
     */
    public function drawProductLines(ServiceInvoice $invoice, bool $confirmedShortage = false): void
    {
        $this->assertStock($invoice, $confirmedShortage, productLinesOnly: true);

        $this->consumeMaterials->consume($invoice, (int) (auth()->id() ?? $invoice->user_id), productLinesOnly: true);
    }

    /**
     * Stock sufficiency for what will be issued now: a shortage is not a block but a pause the
     * approver acknowledges explicitly, since the work was already handed to the customer and
     * refusing approval would strand the invoice in the review queue. Passing silently, however,
     * would hide a balance going negative.
     */
    private function assertStock(ServiceInvoice $invoice, bool $confirmedShortage, bool $productLinesOnly = false): void
    {
        $requirement = $this->resolveRequirement->forInvoiceLines(
            $this->consumeMaterials->pendingLines($invoice, $productLinesOnly),
        );

        if (! $confirmedShortage && $requirement->hasShortage()) {
            throw ValidationException::withMessages([
                'materials_shortage' => $requirement->message(),
            ]);
        }

        if ($requirement->hasShortage()) {
            activity('inventory')
                ->performedOn($invoice)
                ->causedBy(auth()->user())
                ->withProperties(['shortages' => $requirement->shortages()->all()])
                ->log("اعتماد الفاتورة {$invoice->invoice_number} رغم عجز الخامات");
        }
    }
}
