<?php

namespace App\Actions\InvoicePayment;

use App\Actions\Agent\ResolveInvoiceAgentAction;
use App\Actions\Agent\SyncAgentCommissionAction;
use App\Actions\Incentive\RecalculateIncentivePlanAction;
use App\Actions\ProductInvoice\CreateProductInvoiceAction;
use App\Actions\ServiceInvoice\CalculateServiceInvoiceAction;
use App\Actions\ServiceInvoice\Concerns\WritesServiceInvoiceLines;
use App\Enums\AgentDiscountModeEnum;
use App\Enums\InvoiceStatusEnum;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
use App\Support\PriceTiers;
use Illuminate\Validation\ValidationException;

/**
 * An extra discount on an invoice not fully paid yet — the client's example: a 200 invoice with a
 * 100 deposit, then 180 was agreed and 80 was paid. It is subtracted after points and before
 * shipping, so VAT is recomputed on the new total, and the employee commission and agent rebate on
 * the new net — like any other discount in the chain.
 *
 * Recomputed from the stored figures rather than by rerunning the whole calculator: a coupon that
 * expired or a price that changed after the sale has nothing to do with a discount agreed at
 * collection.
 *
 * `$delta` is added to the existing discount, and a negative one corrects it — like payment
 * corrections. The total may not drop below what was collected: that is a refund, not a discount.
 *
 * No transaction or lock here: the caller (RecordInvoicePaymentAction) locks the invoice row and
 * decides on closing it if the collected amount covers the new total.
 */
class ApplyInvoiceDiscountAction
{
    use WritesServiceInvoiceLines;

    public function __construct(
        private readonly CalculateServiceInvoiceAction $serviceCalculator,
        private readonly CreateProductInvoiceAction $productCalculator,
        private readonly ResolveInvoiceAgentAction $resolveAgent,
        private readonly RecalculateIncentivePlanAction $recalculateIncentive,
        private readonly SyncAgentCommissionAction $syncAgentCommission,
    ) {}

    public function handle(ProductInvoice|ServiceInvoice $invoice, float $delta): void
    {
        if (! $invoice->status->acceptsPayment()) {
            throw ValidationException::withMessages([
                'discount' => 'لا يُضاف خصم إلا على فاتورة آجلة أو مدفوعة جزئياً.',
            ]);
        }

        // A rebate already included in an agent payout is not recomputed from under it.
        if ($invoice->hasPaidAgentCommission()) {
            throw ValidationException::withMessages([
                'discount' => 'لا يمكن الخصم على فاتورة مُدرجة ضمن دفعة مندوب.',
            ]);
        }

        // Shipping does not move, so the new total = the old − the difference.
        $manual = round((float) $invoice->manual_discount + $delta, 2);
        $total = round((float) $invoice->total_amount - $delta, 2);
        $servicesTotal = round($total - (float) ($invoice->shipping_fee ?? 0), 2);

        if ($manual < 0 || $servicesTotal < 0) {
            throw ValidationException::withMessages([
                'discount' => 'الخصم يجب أن يكون بين صفر و'.number_format($invoice->discountBase(), 2).' ر.س.',
            ]);
        }

        $vatPct = (float) $invoice->vat_pct;
        $collected = round((float) $invoice->payments()->sum('amount'), 2);

        if ($total < $collected) {
            throw ValidationException::withMessages([
                'discount' => 'الإجمالي بعد الخصم أقل مما حُصِّل ('.number_format($collected, 2).' ر.س) — هذا استرجاع لا خصم.',
            ]);
        }

        // An employee may not discount a line below its service's price floor — the same rule as in
        // the POS. Each line carries its share of the discount in the ratio of what remains after
        // it to what was there before.
        if ($invoice instanceof ServiceInvoice && auth()->user()?->roleName?->isEmployee()) {
            $share = $invoice->discountBase() > 0 ? $servicesTotal / $invoice->discountBase() : 0.0;

            $invoice->lines()->with('branchService.serviceTemplate')->get()->filter->branchService->each(fn ($line) => $this->serviceCalculator->assertPriceAboveFloor(
                $line->branchService, (float) $line->unit_price * $share, (float) $line->discount_pct, (float) $line->materials_cost, $vatPct,
                PriceTiers::tierFor($line->branchService->price_tiers, $line->billableQty()),
            ));
        }

        $net = round($total / (1 + $vatPct / 100), 2);

        $invoice->fill([
            'manual_discount' => $manual,
            'total_amount' => $total,
            'vat_amount' => round($total - $net, 2),
        ]);

        $invoice instanceof ServiceInvoice
            ? $this->repriceService($invoice, round($servicesTotal / (1 + $vatPct / 100), 2))
            : $this->repriceProduct($invoice, $net);

        $invoice->save();

        // Task 191: the commission written in proportion to collection follows the new pricing by
        // its difference only, so it is never paid twice and what was paid is not clawed back. Task
        // 160: the achieved amount follows the total.
        if ($invoice instanceof ServiceInvoice) {
            if ($invoice->status === InvoiceStatusEnum::PARTIALLY_PAID) {
                $this->syncCommissionLedger($invoice, now());
            }

            $this->recalculateIncentive->refreshForInvoice($invoice);
        } elseif ($invoice->status === InvoiceStatusEnum::PARTIALLY_PAID) {
            // Task 217: the rebate of a repriced product invoice's agent follows collection as
            // well.
            $this->syncAgentCommission->handle($invoice, now());
        }
    }

    /** Commission and rebate are on the net service money — the same as the calculator does. */
    private function repriceService(ServiceInvoice $invoice, float $servicesNet): void
    {
        $lines = $invoice->lines()->get()->keyBy('id');
        // A percentage helper share follows the new net, a fixed one stays — and it is taken off
        // the invoice owner as at the sale.
        $helpers = $invoice->helpers()->get()->keyBy('id');
        $commissions = $this->serviceCalculator->commissions($lines, $helpers, $servicesNet, (float) $invoice->subtotal, (float) $invoice->vat_pct);

        foreach ($lines as $id => $line) {
            $line->update(['commission_amount' => $commissions['lines'][$id]]);
        }

        foreach ($helpers as $id => $helper) {
            $helper->update($commissions['helpers'][$id]);
        }

        $invoice->employee_commission = round(array_sum($commissions['lines']), 2);

        // Agent rows added from the lines alone have a zero rebate on purpose — left untouched.
        $invoice->invoiceAgents()
            ->where('discount_mode', AgentDiscountModeEnum::Rebate)
            ->where('rebate_amount', '>', 0)
            ->get()
            ->each(fn ($row) => $row->update([
                'rebate_amount' => $this->serviceCalculator->agentAmount($row->discount_type, (float) $row->rate, $servicesNet),
            ]));
    }

    /** The agent's terms are read live from the branch link, as editing a product invoice does. */
    private function repriceProduct(ProductInvoice $invoice, float $net): void
    {
        if ((float) $invoice->agent_rebate <= 0) {
            return;
        }

        [, $mode, $type, $rate] = $this->resolveAgent->handle((int) $invoice->agent_id, (int) $invoice->branch_id);

        $invoice->agent_rebate = $mode === AgentDiscountModeEnum::Rebate
            ? $this->productCalculator->agentAmount($type, $rate, $net)
            : 0.0;
    }
}
