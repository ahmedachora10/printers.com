<?php

namespace App\Http\Requests\Refund;

use App\Enums\InvoiceTypeEnum;
use App\Models\PaymentMethod;
use App\Models\ServiceInvoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'source_type' => ['required', 'string', Rule::in(InvoiceTypeEnum::all())],
            'invoice_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['required', 'string', 'max:1000'],
            // Product invoices return their goods, and service invoices their materials.
            'reverse_stock' => ['nullable', 'boolean'],
            // Task 93: is the delivery value refunded to the customer? The accountant decides case
            // by case, and it is written on the refund row instead of being inferred from the
            // amount.
            'refund_shipping' => ['nullable', 'boolean'],
            // Task 131: the method the amount was refunded by — which is where it is subtracted in
            // the sales report.
            'payment_method_id' => ['required', 'integer', Rule::in($this->enabledPaymentMethodIds())],
            // Task 300: only the two managers choose the refund's day; anyone else records it today.
            'refund_date' => $this->user()->roleName?->isSuperAdmin() || $this->user()->roleName?->isBranchAdmin()
                ? ['nullable', 'date_format:Y-m-d', 'before_or_equal:today']
                : ['exclude'],
            // Task 213: the transfer receipt when the refund method requires it.
            ...ServiceInvoice::receiptRules(PaymentMethod::requiresReceipt($this->input('payment_method_id'))),
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'سبب الإرجاع مطلوب.',
            'amount.min' => 'مبلغ المرتجع يجب أن يكون أكبر من صفر.',
            'refund_date.before_or_equal' => 'تاريخ المرتجع لا يكون في المستقبل.',
            'payment_method_id.required' => 'طريقة ردّ المبلغ مطلوبة.',
            'payment_method_id.in' => 'طريقة الردّ غير متاحة لفرع الفاتورة.',
        ];
    }

    /**
     * The invoice branch's enabled methods — the same rule as payments
     * (StoreInvoicePaymentRequest).
     *
     * @return array<int, int>
     */
    private function enabledPaymentMethodIds(): array
    {
        $invoice = InvoiceTypeEnum::tryFrom((string) $this->input('source_type'))
            ?->modelClass()::find($this->input('invoice_id'));

        return $invoice?->branch?->enabledPaymentMethods()->pluck('id')->all() ?? [];
    }
}
