<?php

namespace App\Http\Requests\Quotation;

use App\Http\Requests\ServiceInvoice\StoreServiceInvoiceRequest;
use Illuminate\Support\Arr;

/** Service quotation: the service invoice form itself without payment, status or points. */
class StoreServiceQuotationRequest extends StoreServiceInvoiceRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return Arr::except(parent::rules(), StoreProductQuotationRequest::NOT_QUOTED);
    }
}
