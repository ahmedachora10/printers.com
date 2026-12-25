<?php

namespace App\Http\Requests\InvoiceMessage;

use App\Models\InvoiceMessage;
use App\Models\ServiceInvoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Task 100 — a message in the internal thread. The permission (postMessage) is in the controller. */
class StoreInvoiceMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        /** @var ServiceInvoice $invoice */
        $invoice = $this->route('invoice');

        $tokens = InvoiceMessage::mentionables($invoice)->pluck('token')->all();

        return [
            'body' => ['nullable', 'string', 'max:2000', 'required_without:attachments'],
            'mentions' => ['array'],
            // Only the two reviewer roles and the users of the invoice's branch can be mentioned.
            'mentions.*' => ['string', Rule::in($tokens)],
            // Task 208: a private message goes to one person from the same list.
            'private_to' => ['nullable', 'string', Rule::in($tokens)],
            'attachments' => ['array', 'max:3'],
            'attachments.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'body.required_without' => 'اكتب الرسالة أو أرفق ملفاً.',
            'body.max' => 'الرسالة يجب ألا تتجاوز 2000 حرف.',
            'mentions.*.in' => 'لا يمكن الإشارة إلى هذا المستخدم في هذه الفاتورة.',
            'private_to.in' => 'لا يمكن إرسال رسالة خاصة لهذا المستخدم في هذه الفاتورة.',
            'attachments.max' => 'ثلاثة مرفقات على الأكثر في الرسالة الواحدة.',
            'attachments.*.mimes' => 'المرفق يجب أن يكون صورة (JPG أو PNG أو WEBP) أو ملف PDF.',
            'attachments.*.max' => 'حجم المرفق يجب ألا يتجاوز 5 ميجابايت.',
        ];
    }
}
