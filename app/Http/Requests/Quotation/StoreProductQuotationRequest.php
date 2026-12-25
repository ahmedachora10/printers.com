<?php

namespace App\Http\Requests\Quotation;

use App\Http\Requests\ProductInvoice\StoreProductInvoiceRequest;
use Illuminate\Support\Arr;

/** Product quotation: the product invoice form itself without payment, status or points. */
class StoreProductQuotationRequest extends StoreProductInvoiceRequest
{
    /** What belongs to the invoice alone — completed on conversion. */
    public const NOT_QUOTED = ['payment_method_id', 'receipts', 'receipts.*', 'status', 'print', 'quick', 'redeem_points', 'internal_notes', 'quotation_id'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return Arr::except(parent::rules(), self::NOT_QUOTED);
    }
}
