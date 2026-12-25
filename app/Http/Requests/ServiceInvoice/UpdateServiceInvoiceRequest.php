<?php

namespace App\Http\Requests\ServiceInvoice;

use App\Enums\LineAgentCommissionTypeEnum;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\ServiceInvoice;
use App\Rules\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates an employee's in-place edit of their own DUE service invoice. The
 * status is never submitted — an edited invoice always stays DUE until an
 * accountant approves it — so the rules mirror the store request minus status.
 */
class UpdateServiceInvoiceRequest extends FormRequest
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

        // The rule follows whoever is editing now, not the invoice owner: an employee corrects
        // their pending invoice without a payment method, whereas a reviewer — the accountant or
        // branch manager — cannot save an edit without one, since they are about to approve it.
        $isEmployee = (bool) $this->user()?->roleName?->isEmployee();

        return [
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'agent_ids' => ['nullable', 'array'],
            'agent_ids.*' => ['integer', 'distinct', 'exists:users,id', $notSelf],
            'walkin_name' => ['nullable', 'string', 'max:255'],
            'walkin_phone' => ['nullable', new PhoneNumber],
            'walkin_tax_number' => ['nullable', 'string', 'digits:15'],
            'coupon_code' => ['nullable', 'string', 'max:100'],
            'redeem_points' => ['nullable', 'integer', 'min:0'],
            // An old invoice saved without a method forces the reviewer to set one at the first
            // edit they save.
            'payment_method_id' => [
                $isEmployee ? 'nullable' : 'required',
                'integer', Rule::in($this->allowedPaymentMethodIds()),
            ],
            ...ServiceInvoice::receiptRules($this->paymentMethodRequiresAttachment()),
            // Invoice-level remark for the customer, printed under the lines.
            'notes' => ['nullable', 'string', 'max:1000'],
            // Task 95: an internal note for employees and management — not printed for the
            // customer.
            'internal_notes' => ['nullable', 'string', 'max:1000'],
            // The date the work is due to the customer — optional, and not accepted in the past: an
            // edit sets the date anew, so an elapsed one is pushed forward or cleared.
            'delivery_at' => ['nullable', 'date', 'after_or_equal:today'],
            ...StoreServiceInvoiceRequest::shipmentRules(),
            ...StoreServiceInvoiceRequest::helperRules(),
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.branch_service_id' => ['required', 'integer', 'exists:branch_services,id'],
            'lines.*.notes' => ['nullable', 'string', 'max:500'],
            'lines.*.qty' => ['required', 'integer', 'min:1'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.discount_pct' => ['nullable', 'numeric', 'between:0,100'],
            'lines.*.width_cm' => ['nullable', 'numeric', 'min:1', 'max:99999'],
            'lines.*.height_cm' => ['nullable', 'numeric', 'min:1', 'max:99999'],
            // Materials cost per unit — internal, deducted from the employee's commission base.
            'lines.*.has_materials' => ['nullable', 'boolean'],
            'lines.*.materials_cost' => ['nullable', 'numeric', 'min:0'],
            // Task 251: the line's commission owners, none repeated within it (checked by the
            // calculator).
            'lines.*.agents' => ['nullable', 'array'],
            'lines.*.agents.*.agent_id' => ['required', 'integer', 'exists:users,id', $notSelf],
            'lines.*.agents.*.commission_type' => ['required', Rule::enum(LineAgentCommissionTypeEnum::class)],
            'lines.*.agents.*.commission_value' => ['required', 'numeric', 'min:0'],
        ];
    }

    /**
     * The methods this invoice may carry: those enabled for **its own** branch —
     * not the reviewer's — plus whatever it already carries, so a method that was
     * disabled after the invoice was raised does not block a re-edit.
     *
     * @return array<int, int>
     */
    private function allowedPaymentMethodIds(): array
    {
        $invoice = $this->route('invoice');

        $branch = Branch::find($invoice?->branch_id);
        $ids = $branch ? $branch->enabledPaymentMethods()->pluck('id')->all() : [];

        // Task 249: and the one saved from the last payment when the invoice itself has no method.
        if (($saved = $invoice?->savedPaymentMethodId()) !== null) {
            $ids[] = $saved;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Whether the chosen payment method mandates a receipt upload. On edit the
     * proof is only demanded when none is already attached, so a re-edit that
     * keeps the same bank-transfer method need not re-upload it.
     */
    private function paymentMethodRequiresAttachment(): bool
    {
        $id = $this->input('payment_method_id');
        $requires = $id !== null && (bool) PaymentMethod::find($id)?->requires_attachment;

        return $requires && ! $this->route('invoice')?->hasSavedReceipt();
    }

    public function messages(): array
    {
        return [
            'agent_ids.*.not_in' => 'لا يمكن اختيار صاحب الفاتورة مندوباً عليها.',
            'lines.*.agents.*.agent_id.not_in' => 'لا يمكن اختيار صاحب الفاتورة صاحبَ عمولة على سطرها.',
            'walkin_tax_number.digits' => 'الرقم الضريبي يجب أن يكون 15 رقماً.',
            'payment_method_id.required' => 'طريقة الدفع مطلوبة — اخترها قبل حفظ الفاتورة.',
            'payment_method_id.in' => 'طريقة الدفع غير متاحة لهذا الفرع.',
            'notes.max' => 'ملاحظات الفاتورة يجب ألا تتجاوز 1000 حرف.',
            'internal_notes.max' => 'الملاحظات الداخلية يجب ألا تتجاوز 1000 حرف.',
            'delivery_at.date' => 'موعد التسليم غير صالح.',
            'delivery_at.after_or_equal' => 'موعد التسليم يجب ألا يكون قبل اليوم.',
            'lines.required' => 'يجب إضافة خدمة واحدة على الأقل للفاتورة.',
            'lines.min' => 'يجب إضافة خدمة واحدة على الأقل للفاتورة.',
            'lines.*.branch_service_id.required' => 'يجب اختيار خدمة لكل سطر.',
            'lines.*.branch_service_id.exists' => 'الخدمة المحددة غير موجودة.',
            'lines.*.qty.min' => 'الكمية يجب أن تكون 1 على الأقل.',
            'lines.*.notes.max' => 'تفاصيل الخدمة يجب ألا تتجاوز 500 حرف.',
            'lines.*.width_cm.min' => 'العرض يجب أن يكون 1 سم على الأقل.',
            'lines.*.height_cm.min' => 'الطول يجب أن يكون 1 سم على الأقل.',
            'lines.*.agents.*.agent_id.required' => 'اختر صاحب العمولة.',
            'lines.*.agents.*.commission_type.required' => 'حدد نوع عمولة صاحب العمولة.',
            'lines.*.agents.*.commission_value.required' => 'أدخل قيمة عمولة صاحب العمولة.',
        ];
    }
}
