<?php

namespace App\Models\Concerns;

/**
 * POS prices include VAT (Task 37): the total is what the customer pays, and VAT is a part of it,
 * not an addition to it. So the net is always derived by subtraction — not by dividing the total by
 * the rate — to stay identical to what was stored in vat_amount.
 */
trait HasVatBreakdown
{
    /** The invoice's value net of VAT. */
    public function netAmount(): float
    {
        return round((float) $this->total_amount - (float) $this->vat_amount, 2);
    }

    /** The delivery fee if this type has one; a product invoice has no column, so it reads as zero. */
    public function shippingFee(): float
    {
        return round((float) ($this->shipping_fee ?? 0), 2);
    }

    /**
     * The **sale's** value net of VAT and of the delivery fee — the basis for loyalty points and
     * cumulative spend (Task 93).
     *
     * Shipping money is not a rewardable sale: the customer earns no points on the driver's wage,
     * nor does it bring them closer to the gold tier.
     *
     * The derivation is literally the `$servicesNet` equation in `CalculateServiceInvoiceAction` —
     * dividing by the rate after subtracting shipping — so it does not drift from it by a cent. On
     * an invoice without shipping it equals `netAmount()` exactly, so all existing invoices read as
     * they did.
     */
    public function salesNetAmount(): float
    {
        $sales = (float) $this->total_amount - $this->shippingFee();

        return round($sales / (1 + (float) $this->vat_pct / 100), 2);
    }
}
