<?php

namespace App\Actions\InvoiceReturnRequest;

use App\Actions\ServiceInvoice\ReturnServiceInvoiceAction;
use App\Enums\ReturnRequestStatusEnum;
use App\Models\InvoiceReturnRequest;
use App\Models\ServiceInvoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Task 135 — an employee does not return an invoice with collected money themselves: they raise a
 * request, and the invoice does not change until the accountant or management approves it.
 */
class CreateInvoiceReturnRequestAction
{
    public function __construct(private readonly ReturnServiceInvoiceAction $returnInvoice) {}

    public function handle(ServiceInvoice $invoice, User $requester, ?string $reason): InvoiceReturnRequest
    {
        $this->returnInvoice->assertReturnable($invoice);

        return DB::transaction(function () use ($invoice, $requester, $reason) {
            $hasOpen = $invoice->returnRequests()
                ->where('status', ReturnRequestStatusEnum::PENDING)
                ->lockForUpdate()
                ->exists();

            if ($hasOpen) {
                throw ValidationException::withMessages([
                    'invoice' => 'يوجد طلب استرجاع لهذه الفاتورة تحت المراجعة.',
                ]);
            }

            return InvoiceReturnRequest::create([
                'service_invoice_id' => $invoice->id,
                'branch_id' => $invoice->branch_id,
                'requested_by' => $requester->id,
                'reason' => $reason ?: null,
                'status' => ReturnRequestStatusEnum::PENDING,
            ]);
        });
    }
}
