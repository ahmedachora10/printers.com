<?php

namespace App\Actions\ServiceInvoice;

use App\Enums\InvoiceStatusEnum;
use App\Models\ServiceInvoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The "work delivered" stamp on a service invoice (Task 31).
 *
 * It touches neither money nor the invoice's accounting status: a due invoice stays due after its
 * work is delivered, collection being another matter. All that changes is the delivery stamp and
 * who delivered it, which is what flips the delivery date column to "work delivered".
 */
class MarkServiceInvoiceDeliveredAction
{
    public function handle(ServiceInvoice $invoice, User $actor): ServiceInvoice
    {
        if ($invoice->delivered_at !== null) {
            throw ValidationException::withMessages([
                'delivered_at' => 'سُلّم عمل هذه الفاتورة مسبقاً.',
            ]);
        }

        if ($invoice->status === InvoiceStatusEnum::CANCELLED) {
            throw ValidationException::withMessages([
                'delivered_at' => 'لا يمكن تسليم عمل فاتورة ملغاة.',
            ]);
        }

        if ($invoice->status === InvoiceStatusEnum::RETURNED) {
            throw ValidationException::withMessages([
                'delivered_at' => 'لا يمكن تسليم عمل فاتورة مرتجعة.',
            ]);
        }

        return DB::transaction(function () use ($invoice, $actor) {
            $invoice->update([
                'delivered_at' => now(),
                'delivered_by' => $actor->id,
            ]);

            return $invoice;
        });
    }
}
