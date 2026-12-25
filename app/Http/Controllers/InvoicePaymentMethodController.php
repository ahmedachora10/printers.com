<?php

namespace App\Http\Controllers;

use App\Actions\InvoicePayment\ChangePaymentMethodAction;
use App\Http\Requests\ServiceInvoice\UpdateInvoicePaymentMethodRequest;
use App\Models\InvoicePayment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * The payment method — on the invoice or on one of its payment rows, for both invoice types, before
 * and after approval (Task 99). back() rather than a fixed destination: the accountant corrects it
 * from the review queue and from the invoice screen, and stays where they were.
 */
class InvoicePaymentMethodController extends Controller
{
    public function update(UpdateInvoicePaymentMethodRequest $request, ChangePaymentMethodAction $action): RedirectResponse
    {
        $target = $request->target();
        $invoice = $target instanceof InvoicePayment ? $target->invoice : $target;
        abort_if($invoice === null, 404);
        Gate::authorize('changePaymentMethod', $invoice);

        $action->handle($target, (int) $request->validated('payment_method_id'), $request->file('receipts', []), $request->user());

        return back(fallback: route('invoices.index'))
            ->with('success', "تم تحديث طريقة الدفع للفاتورة {$invoice->invoice_number}");
    }
}
