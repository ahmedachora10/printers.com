<?php

namespace App\Actions\InvoiceReturnRequest;

use App\Enums\ReturnRequestStatusEnum;
use App\Models\InvoiceReturnRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Task 135 — a rejection does not touch the invoice, and its reason reaches the employee. */
class RejectInvoiceReturnRequestAction
{
    public function handle(InvoiceReturnRequest $request, User $actor, string $reason): InvoiceReturnRequest
    {
        return DB::transaction(function () use ($request, $actor, $reason) {
            $request = $request->lockPending();

            $request->update([
                'status' => ReturnRequestStatusEnum::REJECTED,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'rejection_reason' => $reason,
            ]);

            return $request;
        });
    }
}
