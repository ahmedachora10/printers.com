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
        // صاحب الفاتورة لا يكون مندوبها: لا يجمع عمولة الموظف وعمولة المندوب على البيعة نفسها.
        $notSelf = Rule::notIn([$this->route('invoice')?->user_id ?? $this->user()?->id]);

        // Employees may only raise DUE (معلق) invoices — an accountant or
        // branch admin reviews them before they are marked paid. Higher roles
        // can still settle invoices as PAID directly from the POS.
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
            // طريقة الدفع إلزامية على من يُغلق الفاتورة بنفسه — المحاسب ومدير
            // الفرع — واختيارية على الموظف: فاتورته تُحفظ معلّقة، والمحاسب هو من
            // يحدّد كيف حُصِّلت عند الاعتماد، والاعتماد نفسه لا يمرّ بلا طريقة.
            // وما يختاره الموظف مع ذلك لا يُقبل إلا أن يكون طريقةً يراها فرعه.
            'payment_method_id' => [
                $isEmployee ? 'nullable' : 'required',
                'integer', Rule::in($this->enabledPaymentMethodIds()),
            ],
            // A bank-transfer (requires-attachment) method must carry its proof.
            ...ServiceInvoice::receiptRules($this->paymentMethodRequiresAttachment()),
            'status' => ['required', Rule::in($allowedStatuses)],
            'print' => ['nullable', 'boolean'],
            // تاسك 118: أُرسلت من الشاشة السريعة — فالرجوع إليها لا إلى الشاشة الكاملة.
            'quick' => ['nullable', 'boolean'],
            // تحويل عرض سعر معتمد إلى فاتورة — الصلاحية والحالة تُفحصان في المتحكّم والإجراء.
            'quotation_id' => ['nullable', 'integer'],
            // موعد تسليم العمل للعميل — اختياري، ولا يُقبل في الماضي.
            'delivery_at' => ['nullable', 'date', 'after_or_equal:today'],
            // Invoice-level remark for the customer, printed under the lines.
            'notes' => ['nullable', 'string', 'max:1000'],
            // تاسك 95: ملاحظة داخلية للموظفين والإدارة — لا تُطبع للعميل.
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
            // تكلفة الخامات للوحدة الواحدة — داخلية، تُخصم من أساس عمولة الموظف.
            'lines.*.has_materials' => ['nullable', 'boolean'],
            'lines.*.materials_cost' => ['nullable', 'numeric', 'min:0'],
            // تاسك 251: أصحاب العمولة على السطر، ولا يتكرّر أحدهم فيه (الحاسبة تفحصه).
            'lines.*.agents' => ['nullable', 'array'],
            'lines.*.agents.*.agent_id' => ['required', 'integer', 'exists:users,id', $notSelf],
            'lines.*.agents.*.commission_type' => ['required', Rule::enum(LineAgentCommissionTypeEnum::class)],
            'lines.*.agents.*.commission_value' => ['required', 'numeric', 'min:0'],
        ];
    }

    /**
     * تاسك 93، 170 — طلبات التوصيل، لكلٍّ سائقه وعنوانه وشريحته وقيمته. الرسم يُقبل
     * من الإدارة وحدها، والوجود في الفرع يُتحقّق في CalculateServiceInvoiceAction.
     * يشاركها UpdateServiceInvoiceRequest.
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
            // الصفر مسموح: التوصيل المجّاني يبقى معه اسم السائق مسجّلاً.
            'shipments.*.fee' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'shipments.*.distance_km' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'shipments.*.customer_address_id' => ['nullable', 'integer', 'exists:customer_addresses,id'],
            'shipments.*.address' => ['nullable', 'string', 'max:1000'],
            // عنوانٌ جديد يُحفظ في دفتر العميل — إضافةً لا استبدالاً.
            'shipments.*.save_address' => ['nullable', 'boolean'],
            'shipments.*.address_label' => ['nullable', 'string', 'max:100'],
            'shipments.*.location_url' => ['nullable', 'string', 'max:2048'],
        ];
    }

    /**
     * المساعدون في الفاتورة — الفرع وصاحب الفاتورة وسقف الحصص يُحسم في
     * CalculateServiceInvoiceAction. يشاركها UpdateServiceInvoiceRequest.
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
