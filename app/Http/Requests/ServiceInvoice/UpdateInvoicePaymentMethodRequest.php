<?php

namespace App\Http\Requests\ServiceInvoice;

use App\Enums\InvoiceTypeEnum;
use App\Models\Branch;
use App\Models\InvoicePayment;
use App\Models\PaymentMethod;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Editing the payment method — on the invoice (before or after approval, Task 99) or on a specific
 * payment row (a deposit or a later payment).
 *
 * The target is read from the route: `{type}/{id}` or `{payment}`.
 *
 * The receipt is mandatory here as it is in the POS: this route used to be a loophole for switching
 * the method to "bank transfer" without proof, so the invoice was then approved with no attachment
 * — and it is the accountant's most used route. It is not required when the target already carries
 * a receipt; uploading is then an optional replacement.
 */
class UpdateInvoicePaymentMethodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function target(): ServiceInvoice|ProductInvoice|InvoicePayment
    {
        return once(function () {
            if ($paymentId = $this->route('payment')) {
                return InvoicePayment::findOrFail((int) $paymentId);
            }

            $type = InvoiceTypeEnum::tryFrom((string) $this->route('type'));
            abort_if($type === null, 404);

            return $type->modelClass()::findOrFail((int) $this->route('id'));
        });
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $branch = Branch::find($this->target()->branch_id);
        $enabledIds = $branch
            ? $branch->enabledPaymentMethods()->pluck('id')->all()
            : [];

        return [
            'payment_method_id' => ['required', 'integer', Rule::in($enabledIds)],
            ...ServiceInvoice::receiptRules($this->receiptRequired()),
        ];
    }

    /**
     * An invoice with payments has its method read from their rows (the sales report prefers the
     * payment's method over the invoice's), so editing the invoice's method then changes nothing
     * anyone sees — the user is pointed to the payment row instead of it succeeding silently.
     *
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $target = $this->target();

                if (! $target instanceof InvoicePayment && $target->payments()->exists()) {
                    $validator->errors()->add(
                        'payment_method_id',
                        'هذه الفاتورة سُدّدت بدفعات — عدّل طريقة الدفعة نفسها من قائمة «الدفعات».',
                    );
                }
            },
        ];
    }

    /**
     * Does the chosen method require a receipt the target does not carry yet?
     */
    private function receiptRequired(): bool
    {
        $id = $this->input('payment_method_id');
        $requires = $id !== null && (bool) PaymentMethod::find($id)?->requires_attachment;

        return $requires && $this->target()->receipt() === null;
    }

    public function messages(): array
    {
        return [
            'payment_method_id.required' => 'طريقة الدفع مطلوبة.',
            'payment_method_id.in' => 'طريقة الدفع غير متاحة لهذا الفرع.',
        ];
    }
}
