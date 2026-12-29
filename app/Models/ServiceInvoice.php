<?php

namespace App\Models;

use App\Enums\DeliveryStatusEnum;
use App\Enums\InvoiceStatusEnum;
use App\Enums\InvoiceTypeEnum;
use App\Models\Concerns\HasInvoicePayments;
use App\Models\Concerns\HasReceiptMedia;
use App\Models\Concerns\HasVatBreakdown;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class ServiceInvoice extends Model implements HasMedia
{
    use HasInvoicePayments, HasReceiptMedia, HasVatBreakdown, InteractsWithMedia, LogsActivity, SoftDeletes;

    protected $fillable = [
        'invoice_number',
        'branch_id',
        'user_id',
        'customer_id',
        'coupon_id',
        'payment_method_id',
        'subtotal',
        'tier_discount_pct',
        'tier_discount_amount',
        'coupon_discount',
        'agent_discount',
        'points_redeemed',
        'points_discount',
        'points_redeemed_at',
        'manual_discount',
        'shipping_fee',
        'vat_pct',
        'vat_amount',
        'total_amount',
        'employee_commission',
        'notes',
        'internal_notes',
        'delivery_at',
        'delivered_at',
        'delivered_by',
        'status',
        'paid_at',
        'commission_earned_at',
        'cancellation_reason',
        'return_reason',
        'cancelled_by',
        'cancelled_at',
        'messages_closed_at',
        'messages_closed_by',
    ];

    protected $casts = [
        'status' => InvoiceStatusEnum::class,
        'subtotal' => 'decimal:2',
        'tier_discount_pct' => 'decimal:2',
        'tier_discount_amount' => 'decimal:2',
        'coupon_discount' => 'decimal:2',
        'agent_discount' => 'decimal:2',
        'points_redeemed' => 'integer',
        'points_discount' => 'decimal:2',
        'manual_discount' => 'decimal:2',
        'points_redeemed_at' => 'datetime',
        'shipping_fee' => 'decimal:2',
        'vat_pct' => 'decimal:2',
        'vat_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'employee_commission' => 'decimal:2',
        'paid_at' => 'datetime',
        'commission_earned_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'delivery_at' => 'datetime',
        'delivered_at' => 'datetime',
        'messages_closed_at' => 'datetime',
    ];

    /**
     * The delivery date's status — delivered / overdue / today / upcoming, or null if no date was
     * set and it was not delivered, or the invoice is cancelled or returned (it no longer has work
     * to deliver).
     */
    public function deliveryStatus(): ?DeliveryStatusEnum
    {
        return DeliveryStatusEnum::forInvoice($this->delivered_at, $this->delivery_at, $this->status);
    }

    /**
     * Task 109 — does the invoice have delivery? At least one shipment (Task 170) — not
     * shipping_fee, since it defaults to 0 and free delivery is allowed.
     */
    public function hasShipping(): bool
    {
        return $this->shipments->isNotEmpty();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->useLogName('sales');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::RECEIPT_COLLECTION)
            ->useDisk('local')
            ->acceptsMimeTypes(self::RECEIPT_MIME_TYPES);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The reviewer who cancelled the invoice — shown to the employee beside the
     * cancellation reason.
     *
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Who delivered the work to the customer — shown next to the delivery stamp in the invoice
     * details.
     *
     * @return BelongsTo<User, $this>
     */
    public function deliveredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delivered_by');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * The agents attached to this invoice (shared rebate), each carrying its own
     * snapshot of terms and rebate settlement on the pivot.
     *
     * @return HasMany<ServiceInvoiceAgent, $this>
     */
    public function invoiceAgents(): HasMany
    {
        return $this->hasMany(ServiceInvoiceAgent::class, 'service_invoice_id');
    }

    /** @return BelongsToMany<Agent, $this> */
    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class, 'service_invoice_agent', 'service_invoice_id', 'agent_id')
            ->withPivot(['discount_mode', 'discount_type', 'rate', 'discount_amount', 'rebate_amount', 'line_commission_amount', 'agent_payment_id']);
    }

    /**
     * Task 170 — the deliveries, each with its driver, address and value.
     *
     * @return HasMany<ServiceInvoiceShipment, $this>
     */
    public function shipments(): HasMany
    {
        // A request awaiting the accountant's approval is not a delivery yet: no fee, no statement
        // and no edit.
        return $this->hasMany(ServiceInvoiceShipment::class)->approved()->orderBy('id');
    }

    /**
     * A delivery requested after the invoice was approved and not approved by the accountant yet.
     *
     * @return HasMany<ServiceInvoiceShipment, $this>
     */
    public function pendingShipments(): HasMany
    {
        return $this->hasMany(ServiceInvoiceShipment::class)->pending()->orderBy('id');
    }

    /**
     * Task 196 — invoices with a delivery request awaiting the accountant, and that still accept it
     * (ServiceInvoicePolicy::requestShipment). The sidebar counter and the invoices filter alike.
     *
     * @param  Builder<self>  $query
     */
    public function scopeAwaitingShipmentApproval(Builder $query): void
    {
        $query->whereIn('status', [InvoiceStatusEnum::PAID, InvoiceStatusEnum::PARTIALLY_PAID])->whereHas('pendingShipments');
    }

    /** @return BelongsTo<PaymentMethod, $this> */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /**
     * Task 112 — the expenses linked to this order (delivery, materials, purchases), and
     * `pivot->amount` is its share of each (Task 187: a single expense is spread over several
     * invoices).
     *
     * @return BelongsToMany<Expense, $this>
     */
    public function expenses(): BelongsToMany
    {
        return $this->belongsToMany(Expense::class, 'expense_service_invoice')->withPivot('amount');
    }

    /** The quotation the invoice was converted from, if any. */
    public function quotation(): HasOne
    {
        return $this->hasOne(Quotation::class, 'invoice_id')->where('type', InvoiceTypeEnum::SERVICE);
    }

    /** @return HasMany<ServiceInvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ServiceInvoiceLine::class, 'invoice_id');
    }

    /** What the invoice list reads as `line_mix`, for a single invoice ({@see InvoiceTypeEnum::label()}). */
    public function lineMix(): ?string
    {
        $isProduct = $this->lines()
            ->leftJoin('branch_services', 'branch_services.id', '=', 'service_invoice_lines.branch_service_id')
            ->pluck('branch_services.product_id')
            ->map(fn ($id) => $id !== null);

        return match (true) {
            ! $isProduct->contains(true) => null,
            $isProduct->contains(false) => 'some',
            default => 'all',
        };
    }

    /** @return HasMany<ServiceInvoiceHelper, $this> */
    public function helpers(): HasMany
    {
        return $this->hasMany(ServiceInvoiceHelper::class);
    }

    /**
     * This invoice's commission rows in commission_ledger: its lines' rows for its owner, and its
     * helpers' rows for each of them. Every commission reversal or check goes through here, so no
     * helper is forgotten.
     *
     * @return Builder<CommissionLedger>
     */
    public function ledgerEntries(): Builder
    {
        return CommissionLedger::query()->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->where('invoice_line_type', ServiceInvoiceLine::class)
                ->whereIn('invoice_line_id', $this->lines()->select('id')))
            ->orWhere(fn (Builder $q) => $q->where('invoice_line_type', ServiceInvoiceHelper::class)
                ->whereIn('invoice_line_id', $this->helpers()->select('id'))));
    }

    /**
     * Task 192: the least the collected amount must reach before a partial payment is accepted —
     * the materials cost alone (commission is written by the collected ratio, Task 191). Read from
     * the saved invoice, and never above the total — so the completing payment is always accepted.
     */
    public function paymentFloor(): float
    {
        // What is loaded is read as is (the review queue), otherwise from the database — so the
        // payment reads the figures of the discount that preceded it in the same transaction.
        $lines = $this->relationLoaded('lines') ? $this->lines : $this->lines()->get(['materials_total']);

        return round(min((float) $lines->sum('materials_total'), (float) $this->total_amount), 2);
    }

    /**
     * The smallest partial payment accepted now, or null when any amount is accepted (the collected
     * amount reached the floor).
     */
    public function minimumPayment(): ?float
    {
        if (! $this->status->acceptsPayment()) {
            return null;
        }

        $min = round($this->paymentFloor() - $this->paidAmount(), 2);

        return $min > 0 ? $min : null;
    }

    /**
     * The unpaid commission rows, locked and grouped per line (and helper) — what a return or an
     * edit reverses by its net, not by its positive rows (Task 182).
     *
     * @return Collection<string, Collection<int, CommissionLedger>>
     */
    public function unpaidLedgerByLine(): Collection
    {
        return $this->ledgerEntries()
            ->whereNull('paid_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->groupBy(fn (CommissionLedger $e) => $e->invoice_line_type.'#'.$e->invoice_line_id.'#'.$e->user_id);
    }

    /** @return MorphMany<Refund, $this> */
    public function refunds(): MorphMany
    {
        return $this->morphMany(Refund::class, 'invoice');
    }

    /** Task 135 — the employee's return requests; newest first. */
    public function returnRequests(): HasMany
    {
        return $this->hasMany(InvoiceReturnRequest::class)->latest('id');
    }

    /** The internal thread (Task 100). @return HasMany<InvoiceMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(InvoiceMessage::class, 'service_invoice_id');
    }

    /** @return BelongsTo<User, $this> */
    public function messagesClosedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'messages_closed_by');
    }
}
