<?php

namespace App\Http\Requests\Refund;

use App\Models\PaymentMethod;
use App\Models\Refund;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Editing a refund (PATCH: amount, method and day) or undoing it (DELETE) — the reason is mandatory in
 * both cases, since it is what gets read in the activity log.
 */
class ReviseRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $reason = ['reason' => ['required', 'string', 'max:1000']];

        if ($this->isMethod('delete')) {
            return $reason;
        }

        /** @var Refund $refund */
        $refund = $this->route('refund');
        $methodId = $this->input('payment_method_id');

        return [
            ...$reason,
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_method_id' => ['required', 'integer', Rule::in($refund->branch?->enabledPaymentMethods()->pluck('id')->all() ?? [])],
            // Task 300: the refund's day — it stays as it is when not sent.
            'refund_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            // Task 213: a method requiring a receipt the refund does not carry yet ⇒ the receipt is
            // mandatory.
            ...Refund::receiptRules(PaymentMethod::requiresReceipt($methodId) && $refund->receipt() === null),
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'سبب التعديل مطلوب.',
            'amount.min' => 'مبلغ المرتجع يجب أن يكون أكبر من صفر.',
            'refund_date.before_or_equal' => 'تاريخ المرتجع لا يكون في المستقبل.',
            'payment_method_id.required' => 'طريقة ردّ المبلغ مطلوبة.',
            'payment_method_id.in' => 'طريقة الردّ غير متاحة لفرع الفاتورة.',
        ];
    }
}
