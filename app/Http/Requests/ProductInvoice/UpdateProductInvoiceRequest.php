<?php

namespace App\Http\Requests\ProductInvoice;

use App\Models\Branch;
use Illuminate\Support\Arr;

/**
 * Editing a product invoice: the creation rules themselves, except that the status is not editable,
 * payment methods are read from the **invoice's** branch rather than the editor's (a super admin
 * has none), and the receipt is not required again if already attached.
 */
class UpdateProductInvoiceRequest extends StoreProductInvoiceRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return Arr::except(parent::rules(), ['status']);
    }

    /** @return array<int, int> */
    protected function enabledPaymentMethodIds(): array
    {
        $invoice = $this->route('invoice');
        $branch = Branch::find($invoice?->branch_id);
        $ids = $branch ? $branch->enabledPaymentMethods()->pluck('id')->all() : [];

        if ($invoice?->payment_method_id !== null) {
            $ids[] = (int) $invoice->payment_method_id;
        }

        return array_values(array_unique($ids));
    }

    protected function paymentMethodRequiresAttachment(): bool
    {
        return parent::paymentMethodRequiresAttachment() && ! $this->route('invoice')?->hasReceipt();
    }
}
