<?php

namespace App\Http\Requests\ServiceInvoice;

use App\Enums\InvoiceStatusEnum;
use App\Enums\LineAgentCommissionTypeEnum;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\ServiceInvoice;
use App\Rules\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreServiceInvoiceRequest extends FormRequest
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
        // The invoice owner is not its agent: nobody earns both the employee and the agent
        // commission on the same sale.
        $notSelf = Rule::notIn([$this->route('invoice')?->user_id ?? $this->user()?->id]);

        // Employees may only raise DUE (pending) invoices — an accountant or branch admin reviews
        // them before they are marked paid. Higher roles can still settle invoices as PAID directly
        // from the POS.
        $isEmployee = (bool) $this->user()?->roleName?->isEmployee();

        $allowedStatuses = $isEmployee
            ? [InvoiceStatusEnum::DUE->value]
            : [InvoiceStatusEnum::PAID->value, InvoiceStatusEnum::DUE->value];

        return [
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'agent_ids' => ['nullable', 'array'],
            'agent_ids.*' => ['integer', 'distinct', 'exists:users,id', $notSelf],
            'walkin_name' => ['nullable', 'string', 'max:255'],
            'walkin_phone' => ['nullable', new PhoneNumber],
            'walkin_tax_number' => ['nullable', 'string', 'digits:15'],
            'coupon_code' => ['nullable', 'string', 'max:100'],
            'redeem_points' => ['nullable', 'integer', 'min:0'],
            // The payment method is mandatory for whoever closes the invoice themselves — the
            // accountant and branch manager — and optional for the employee: their invoice is saved
            // as pending, the accountant determines how it was collected at approval, and approval
            // itself does not pass without a method. What the employee does choose is still
            // accepted only if it is a method their branch can see.
            'payment_method_id' => [
                $isEmployee ? 'nullable' : 'required',
                'integer', Rule::in($this->enabledPaymentMethodIds()),
            ],
            // A bank-transfer (requires-attachment) method must carry its proof.
            ...ServiceInvoice::receiptRules($this->paymentMethodRequiresAttachment()),
            'status' => ['required', Rule::in($allowedStatuses)],
            'print' => ['nullable', 'boolean'],
            // Task 118: sent from the quick screen — so return to it rather than the full screen.
            'quick' => ['nullable', 'boolean'],
            // Converting an approved quotation to an invoice — permission and status are checked in
            // the controller and the action.
            'quotation_id' => ['nullable', 'integer'],
            // The date the work is due to the customer — optional, and not accepted in the past.
            'delivery_at' => ['nullable', 'date', 'after_or_equal:today'],
            // Invoice-level remark for the customer, printed under the lines.
            'notes' => ['nullable', 'string', 'max:1000'],
            // Task 95: an internal note for employees and management — not printed for the
            // customer.
            'internal_notes' => ['nullable', 'string', 'max:1000'],
            ...self::shipmentRules(),
            ...self::helperRules(),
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
     * Tasks 93, 170 — the deliveries, each with its driver, address, zone and value. The fee is
     * accepted from management only, and existence in the branch is checked in
     * CalculateServiceInvoiceAction. Shared with UpdateServiceInvoiceRequest.
     *
     * @return array<string, mixed>
     */
    public static function shipmentRules(): array
    {
        return [
            'shipments' => ['nullable', 'array', 'max:20'],
            'shipments.*.id' => ['nullable', 'integer'],
            'shipments.*.provider_id' => ['nullable', 'integer', 'exists:delivery_providers,id'],
            'shipments.*.zone_id' => ['nullable', 'integer', 'exists:delivery_zones,id'],
            // Zero is allowed: free delivery still records the driver's name.
            'shipments.*.fee' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'shipments.*.distance_km' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'shipments.*.customer_address_id' => ['nullable', 'integer', 'exists:customer_addresses,id'],
            'shipments.*.address' => ['nullable', 'string', 'max:1000'],
            // A new address saved in the customer's book — added, not replacing.
            'shipments.*.save_address' => ['nullable', 'boolean'],
            'shipments.*.address_label' => ['nullable', 'string', 'max:100'],
            'shipments.*.location_url' => ['nullable', 'string', 'max:2048'],
        ];
    }

    /**
     * The invoice's helpers — branch, invoice owner and share ceiling are settled in
     * CalculateServiceInvoiceAction. Shared with UpdateServiceInvoiceRequest.
     *
     * @return array<string, mixed>
     */
    public static function helperRules(): array
    {
        return [
            'helpers' => ['nullable', 'array', 'max:20'],
            'helpers.*.user_id' => ['required', 'integer', 'exists:users,id'],
            'helpers.*.branch_service_id' => ['required', 'integer', 'exists:branch_services,id'],
            'helpers.*.share_type' => ['required', Rule::in(['amount', 'percentage'])],
            'helpers.*.share_value' => ['required', 'numeric', 'gt:0', 'max:999999.99'],
        ];
    }

    /**
     * The payment methods enabled for the branch this invoice is raised in —
     * the very list the POS screen offered the operator.
     *
     * @return array<int, int>
     */
    private function enabledPaymentMethodIds(): array
    {
        $branch = Branch::find($this->user()?->branchId);

        return $branch ? $branch->enabledPaymentMethods()->pluck('id')->all() : [];
    }

    /**
     * Whether the chosen payment method mandates a receipt upload.
     */
    private function paymentMethodRequiresAttachment(): bool
    {
        $id = $this->input('payment_method_id');

        return $id !== null && (bool) PaymentMethod::find($id)?->requires_attachment;
    }

    public function messages(): array
    {
        return [
            'agent_ids.*.not_in' => 'لا يمكن اختيار صاحب الفاتورة مندوباً عليها.',
            'lines.*.agents.*.agent_id.not_in' => 'لا يمكن اختيار صاحب الفاتورة صاحبَ عمولة على سطرها.',
            'walkin_tax_number.digits' => 'الرقم الضريبي يجب أن يكون 15 رقماً.',
            'payment_method_id.required' => 'طريقة الدفع مطلوبة — اخترها قبل حفظ الفاتورة.',
            'payment_method_id.in' => 'طريقة الدفع غير متاحة لهذا الفرع.',
            'status.in' => 'لا يمكنك إصدار فاتورة مدفوعة. يتم حفظ الفاتورة كمعلقة ليراجعها المحاسب.',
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
