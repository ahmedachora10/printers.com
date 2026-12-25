<?php

namespace App\Http\Requests\InvoiceReturnRequest;

use App\Actions\ServiceInvoice\ReturnServiceInvoiceAction;
use App\Models\PaymentMethod;
use App\Models\ServiceInvoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApproveInvoiceReturnRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The refund method is mandatory while something is left to refund (the Task 131 rule), and
     * must be one of the invoice branch's.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $invoice = $this->route('returnRequest')->invoice;
        $refundable = app(ReturnServiceInvoiceAction::class)->refundableCollected($invoice);

        return [
            'payment_method_id' => $refundable > 0
                ? ['required', 'integer', Rule::in($invoice->branch?->enabledPaymentMethods()->pluck('id')->all() ?? [])]
                : ['nullable'],
            // An amount below what was collected = a partial refund; empty = the full return.
            'amount' => $refundable > 0 ? ['nullable', 'numeric', 'gt:0', "max:{$refundable}"] : ['prohibited'],
            // Task 213: the transfer receipt when the refund method requires it.
            ...ServiceInvoice::receiptRules(PaymentMethod::requiresReceipt($this->input('payment_method_id'))),
        ];
    }

    public function messages(): array
    {
        return [
            'payment_method_id.required' => 'طريقة ردّ المبلغ مطلوبة.',
            'payment_method_id.in' => 'طريقة الردّ غير متاحة لفرع الفاتورة.',
            'amount.gt' => 'مبلغ الردّ يجب أن يكون أكبر من صفر.',
            'amount.max' => 'مبلغ الردّ يتجاوز ما حُصِّل من الفاتورة.',
        ];
    }
}
