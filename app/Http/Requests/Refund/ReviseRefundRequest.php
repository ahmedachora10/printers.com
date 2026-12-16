<?php

namespace App\Http\Requests\Refund;

use App\Models\PaymentMethod;
use App\Models\Refund;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * تعديل مرتجع (PATCH: المبلغ والطريقة) أو التراجع عنه (DELETE) — والسبب إلزاميّ
 * في الحالتين، فهو ما يُقرأ في سجلّ العمليات.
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
            // تاسك 213: طريقةٌ تشترط إيصالاً لم يحمله المرتجع بعد ⇒ الإيصال إلزامي.
            ...Refund::receiptRules(PaymentMethod::requiresReceipt($methodId) && $refund->receipt() === null),
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'سبب التعديل مطلوب.',
            'amount.min' => 'مبلغ المرتجع يجب أن يكون أكبر من صفر.',
            'payment_method_id.required' => 'طريقة ردّ المبلغ مطلوبة.',
            'payment_method_id.in' => 'طريقة الردّ غير متاحة لفرع الفاتورة.',
        ];
    }
}
