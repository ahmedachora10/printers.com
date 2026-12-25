<?php

namespace App\Actions\ServiceInvoice;

use App\Actions\InvoiceMessage\PostInvoiceMessageAction;
use App\Actions\Loyalty\EarnLoyaltyPointsAction;
use App\Actions\Loyalty\RedeemLoyaltyPointsAction;
use App\Actions\ServiceInvoice\Concerns\LogsAuthoredMaterialsCost;
use App\Actions\ServiceInvoice\Concerns\SyncsServiceInvoiceAgents;
use App\Actions\ServiceInvoice\Concerns\SyncsServiceInvoiceShipments;
use App\Actions\ServiceInvoice\Concerns\WritesServiceInvoiceLines;
use App\Enums\InvoiceStatusEnum;
use App\Models\Branch;
use App\Models\Quotation;
use App\Models\ServiceInvoice;
use Illuminate\Support\Facades\DB;

class CreateServiceInvoiceAction
{
    use LogsAuthoredMaterialsCost, SyncsServiceInvoiceAgents, SyncsServiceInvoiceShipments, WritesServiceInvoiceLines;

    public function __construct(
        private readonly CalculateServiceInvoiceAction $calculator,
        private readonly RedeemLoyaltyPointsAction $redeemLoyaltyPoints,
        private readonly EarnLoyaltyPointsAction $earnLoyaltyPoints,
        private readonly ConsumeServiceMaterialsAction $consumeMaterials,
        private readonly PostInvoiceMessageAction $postMessage,
    ) {}

    /** @param array<string, mixed> $data */
    public function handle(array $data, array $receipts = []): ServiceInvoice
    {
        $user = auth()->user();
        $branchId = $user->branchId;
        $branch = Branch::findOrFail($branchId);
        $vatPct = (float) $branch->vat_rate_override;

        return DB::transaction(function () use ($data, $user, $branchId, $vatPct, $receipts) {
            $calc = $this->calculator->handle($data, $user, $branchId, $vatPct);

            $status = InvoiceStatusEnum::from($data['status']);

            $invoice = ServiceInvoice::create([
                'invoice_number' => $this->generateInvoiceNumber($branchId),
                'branch_id' => $branchId,
                'user_id' => $user->id,
                'status' => $status,
                'paid_at' => $status === InvoiceStatusEnum::PAID ? now() : null,
                ...$calc['attributes'],
            ]);

            $invoice->addReceipts($receipts);

            // Task 100: the "internal notes" field opens the invoice's internal thread.
            if (filled($data['internal_notes'] ?? null)) {
                $this->postMessage->handle($invoice, $user, $data['internal_notes']);
            }

            $this->writeLines($invoice, $calc['lines']);
            $this->writeHelpers($invoice, $calc['helpers']);
            // Task 93: a new address is added to the customer's book inside the same transaction,
            // so either the invoice and its address are saved together or nothing is.
            $this->syncShipments($invoice, $calc['shipments']);
            $this->logAuthoredMaterialsCost($invoice, $calc['lines']);

            if (! empty($data['quotation_id'])) {
                Quotation::markConverted((int) $data['quotation_id'], $invoice);
            }

            // Before commission: the agent ledger (Task 217) is written from their rows along with
            // the employee's.
            $this->syncInvoiceAgents($invoice, $calc['agents']);

            // Commission is earned only once the invoice is approved (paid). A due invoice — every
            // employee-raised one — writes no ledger row yet; it is written when the accountant
            // settles it (MarkServiceInvoicePaidAction). Stock materials follow the same rule (Task
            // 50): an invoice created as paid deducts them immediately, a due one waits for
            // approval.
            if ($status === InvoiceStatusEnum::PAID) {
                $this->syncCommissionLedger($invoice, $invoice->paid_at ?? now());
                $this->consumeMaterials->consume($invoice, (int) $user->id);
            }

            if ($calc['coupon']) {
                $calc['coupon']->increment('used_count');
            }

            // Points follow the same rule: they are deducted from the customer's balance only on
            // approval. An invoice created as paid has its points deducted now, while a due one
            // keeps them reserved on it (points_redeemed without a stamp) until the accountant
            // approves it. Earning comes next, and only ever happens on a paid invoice.
            if ($status === InvoiceStatusEnum::PAID) {
                $this->redeemLoyaltyPoints->handle($invoice);
            }

            $this->earnLoyaltyPoints->handle($invoice);

            return $invoice;
        });
    }

    private function generateInvoiceNumber(int $branchId): string
    {
        $seq = ServiceInvoice::withTrashed()
            ->where('branch_id', $branchId)
            ->lockForUpdate()
            ->count() + 1;

        return sprintf('SINV-%03d-%05d', $branchId, $seq);
    }
}
