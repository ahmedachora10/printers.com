<?php

namespace App\Models;

use App\Enums\ReturnRequestStatusEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/**
 * Task 135 — a request to return a service invoice on which an amount was collected. The employee
 * raises it, and the approver chooses the refund method, so the existing return is carried out
 * (ReturnServiceInvoiceAction).
 */
class InvoiceReturnRequest extends Model
{
    protected $fillable = [
        'service_invoice_id',
        'branch_id',
        'requested_by',
        'reason',
        'status',
        'decided_by',
        'decided_at',
        'rejection_reason',
        'refund_id',
    ];

    protected $casts = [
        'status' => ReturnRequestStatusEnum::class,
        'decided_at' => 'datetime',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(ServiceInvoice::class, 'service_invoice_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function refund(): BelongsTo
    {
        return $this->belongsTo(Refund::class);
    }

    /** Locks the request inside the transaction and refuses one already decided — no decision twice. */
    public function lockPending(): self
    {
        $request = self::query()->lockForUpdate()->findOrFail($this->id);

        throw_if($request->status !== ReturnRequestStatusEnum::PENDING, ValidationException::withMessages(['status' => 'تم البتّ في هذا الطلب بالفعل.']));

        return $request;
    }
}
