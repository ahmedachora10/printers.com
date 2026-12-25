<?php

namespace App\Models;

use App\Models\Concerns\HasReceiptMedia;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * A single payment on an invoice (a deposit or a later payment).
 *
 * The table is insert-only, along the lines of commission_ledger: no row is updated or deleted
 * after insertion. A wrong payment is corrected by inserting an opposite negative payment through
 * RecordInvoicePaymentAction, not by an UPDATE.
 *
 * ⚠️ One exception (Task 99): `payment_method_id` is corrected in place through
 * ChangePaymentMethodAction with an activity log — the method is not money. The amount and date are
 * not touched.
 *
 * A payment carries its own receipt: a payment method that requires proof (a bank transfer, for
 * example) demands uploading the receipt with each payment separately, not once on the invoice —
 * since the invoice may be settled in two payments by two different transfers. The file is on the
 * private disk and is served only through the protected route.
 */
class InvoicePayment extends Model implements HasMedia
{
    use HasReceiptMedia, InteractsWithMedia;

    protected $fillable = [
        'invoice_id',
        'invoice_type',
        'branch_id',
        'payment_method_id',
        'amount',
        'paid_at',
        'recorded_by',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_at' => 'datetime',
    ];

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::RECEIPT_COLLECTION)
            ->useDisk('local')
            ->acceptsMimeTypes(self::RECEIPT_MIME_TYPES);
    }

    /**
     * The payment method as the sales report reads it: an invoice settled by payments has its
     * payments' methods as its method (and the invoice's method for an old payment without one),
     * otherwise the invoice's method. Without this a deposit invoice showed "payment method: —"
     * while it was settled by card.
     *
     * @param  Collection<int, ?string>  $paymentNames  the payments' method names in order
     */
    public static function methodLabel(Collection $paymentNames, ?string $own): ?string
    {
        return $paymentNames->map(fn (?string $name) => $name ?? $own)->filter()->unique()->implode(' + ') ?: $own;
    }

    /** @return MorphTo<Model, $this> */
    public function invoice(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'invoice_type', 'invoice_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<PaymentMethod, $this> */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
