<?php

namespace App\Http\Requests\ProductInvoice;

use App\Enums\InvoiceStatusEnum;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\ServiceInvoice;
use App\Rules\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductInvoiceRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['walkin_phone' => Customer::normalizePhone($this->input('walkin_phone'))]);
    }

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $notSelf = Rule::notIn([$this->route('invoice')?->user_id ?? $this->user()?->id]);

        return [
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'agent_id' => ['nullable', 'integer', 'exists:users,id', $notSelf],
            'walkin_name' => ['nullable', 'string', 'max:255'],
            'walkin_phone' => ['nullable', new PhoneNumber],
            'coupon_code' => ['nullable', 'string', 'max:100'],
            'redeem_points' => ['nullable', 'integer', 'min:0'],
            // The payment method is mandatory on every invoice, paid or due: an invoice without one
            // drops out of the reports' payment method breakdown, and later gets stuck at the
            // accountant's approval. Only a method the invoice's branch can see is accepted.
            'payment_method_id' => ['required', 'integer', Rule::in($this->enabledPaymentMethodIds())],
            // A bank-transfer (requires-attachment) method must carry its proof.
            ...ServiceInvoice::receiptRules($this->paymentMethodRequiresAttachment()),
            'status' => ['required', Rule::in([InvoiceStatusEnum::PAID->value, InvoiceStatusEnum::DUE->value])],
            'print' => ['nullable', 'boolean'],
            // Converting an approved quotation to an invoice — permission and status are checked in
            // the controller and the action.
            'quotation_id' => ['nullable', 'integer'],
            // Invoice-level remark for the customer, printed under the lines.
            'notes' => ['nullable', 'string', 'max:1000'],
            // Task 95: an internal note for employees and management — not printed for the
            // customer.
            'internal_notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'lines.*.name' => ['nullable', 'required_without:lines.*.product_id', 'string', 'max:255'],
            // A decimal quantity since Task 51 — a product priced by the meter is sold in fractions
            // of a meter. The server derives that product line's quantity from its dimensions, so
            // what arrives here is not relied on for it.
            'lines.*.qty' => ['required', 'numeric', 'min:0.01'],
            'lines.*.width_cm' => ['nullable', 'numeric', 'min:1', 'max:99999'],
            'lines.*.height_cm' => ['nullable', 'numeric', 'min:1', 'max:99999'],
            'lines.*.pieces' => ['nullable', 'integer', 'min:1'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.discount_pct' => ['nullable', 'numeric', 'between:0,100'],
        ];
    }

    /**
     * The payment methods enabled for the branch this invoice is raised in —
     * the very list the POS screen offered the cashier.
     *
     * @return array<int, int>
     */
    protected function enabledPaymentMethodIds(): array
    {
        $branch = Branch::find($this->user()?->branchId);

        return $branch ? $branch->enabledPaymentMethods()->pluck('id')->all() : [];
    }

    /**
     * Whether the chosen payment method mandates a receipt upload.
     */
    protected function paymentMethodRequiresAttachment(): bool
    {
        $id = $this->input('payment_method_id');

        return $id !== null && (bool) PaymentMethod::find($id)?->requires_attachment;
    }

    public function messages(): array
    {
        return [
            'agent_id.not_in' => 'لا يمكن اختيار صاحب الفاتورة مندوباً عليها.',
            'payment_method_id.required' => 'طريقة الدفع مطلوبة — اخترها قبل حفظ الفاتورة.',
            'payment_method_id.in' => 'طريقة الدفع غير متاحة لهذا الفرع.',
            'notes.max' => 'ملاحظات الفاتورة يجب ألا تتجاوز 1000 حرف.',
            'internal_notes.max' => 'الملاحظات الداخلية يجب ألا تتجاوز 1000 حرف.',
            'lines.required' => 'يجب إضافة منتج واحد على الأقل للفاتورة.',
            'lines.min' => 'يجب إضافة منتج واحد على الأقل للفاتورة.',
            'lines.*.qty.min' => 'الكمية يجب أن تكون أكبر من صفر.',
            'lines.*.width_cm.min' => 'العرض يجب أن يكون 1 سم على الأقل.',
            'lines.*.height_cm.min' => 'الطول يجب أن يكون 1 سم على الأقل.',
            'lines.*.product_id.exists' => 'المنتج المحدد غير موجود.',
            'lines.*.name.required_without' => 'اسم السطر اليدوي مطلوب.',
        ];
    }
}
