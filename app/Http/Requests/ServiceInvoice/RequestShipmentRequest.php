<?php

namespace App\Http\Requests\ServiceInvoice;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A delivery after the invoice was approved — a single one under the POS delivery rules themselves
 * (`shipments.0.*`).
 */
class RequestShipmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...StoreServiceInvoiceRequest::shipmentRules(),
            'shipments' => ['required', 'array', 'size:1'],
        ];
    }
}
