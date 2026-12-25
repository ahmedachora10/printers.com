<?php

namespace App\Http\Requests\InvoicePayment;

use App\Enums\InvoiceTypeEnum;
use App\Models\Branch;
use App\Models\PaymentMethod;
use App\Models\ServiceInvoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A new payment on an invoice (a deposit or a later one). The amount is always positive from the UI
 * — correcting with a negative payment goes through RecordInvoicePaymentAction directly, not here.
 * The amount's ceiling (the remainder) is checked by the same Action inside the transaction, where
 * the invoice row is locked so two concurrent payments cannot slip past the total.
 *
 * The payment method is **mandatory**: a payment without one drops out of the reports' payment
 * method breakdown, showing less collected for no visible reason. The receipt is mandatory too when
 * the chosen method requires it — the same rule as StoreServiceInvoiceRequest, applied to the
 * payment this time.
 */
class StoreInvoicePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999.99'],
            // A discount accompanying the payment; its limits (below the total, above the collected
            // amount) are in ApplyInvoiceDiscountAction.
            'discount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'payment_method_id' => ['required', 'integer', Rule::in($this->enabledPaymentMethodIds())],
            ...ServiceInvoice::receiptRules($this->paymentMethodRequiresAttachment()),
            'paid_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
            // The accountant's acknowledgement of a stock materials shortage when this payment
            // closes the invoice.
            'confirm_materials_shortage' => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'amount.required' => 'مبلغ الدفعة مطلوب.',
            'amount.numeric' => 'مبلغ الدفعة يجب أن يكون رقماً.',
            'amount.min' => 'مبلغ الدفعة يجب أن يكون أكبر من صفر.',
            'payment_method_id.required' => 'طريقة الدفع مطلوبة.',
            'payment_method_id.in' => 'طريقة الدفع غير متاحة لهذا الفرع.',
            'discount.numeric' => 'الخصم يجب أن يكون رقماً.',
            'discount.min' => 'الخصم لا يكون سالباً هنا — صحّحه من زر «إضافة خصم».',
            'paid_at.date' => 'تاريخ الدفعة غير صالح.',
            'notes.max' => 'الملاحظة يجب ألا تتجاوز 500 حرف.',
        ];
    }

    /**
     * Whether the chosen payment method mandates a receipt upload.
     */
    private function paymentMethodRequiresAttachment(): bool
    {
        $id = $this->input('payment_method_id');

        return $id !== null && (bool) PaymentMethod::find($id)?->requires_attachment;
    }

    /**
     * The payment methods enabled for the invoice's own branch — a payment may
     * be collected by a different method than the invoice was raised with.
     *
     * @return array<int, int>
     */
    private function enabledPaymentMethodIds(): array
    {
        $type = InvoiceTypeEnum::tryFrom((string) $this->route('type'));

        if ($type === null) {
            return [];
        }

        $invoice = $type->modelClass()::find($this->route('id'));
        $branch = $invoice ? Branch::find($invoice->branch_id) : null;

        return $branch ? $branch->enabledPaymentMethods()->pluck('id')->all() : [];
    }
}
