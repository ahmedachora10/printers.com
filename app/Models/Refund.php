<?php

namespace App\Models;

use App\Enums\InvoiceTypeEnum;
use App\Models\Concerns\HasReceiptMedia;
use Database\Factories\RefundFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Refund extends Model implements HasMedia
{
    /** @use HasFactory<RefundFactory> */
    // Task 213: the transfer receipt when the value is refunded by a method that requires an
    // attachment (HasReceiptMedia).
    use HasFactory, HasReceiptMedia, InteractsWithMedia, LogsActivity, SoftDeletes;

    protected $fillable = [
        'branch_id',
        'user_id',
        'source_type',
        'invoice_id',
        'invoice_type',
        'amount',
        'shipping_refunded',
        'payment_method_id',
        'reason',
        'stock_reversed',
    ];

    protected $casts = [
        'source_type' => InvoiceTypeEnum::class,
        'amount' => 'decimal:2',
        'shipping_refunded' => 'decimal:2',
        'stock_reversed' => 'boolean',
    ];

    /**
     * Task 150 — the refund note number CN-{branch}-{sequence} in the style of invoice numbers,
     * stamped on creation whatever its path (the action, a full return, the factories).
     */
    protected static function booted(): void
    {
        static::creating(function (Refund $refund) {
            $seq = static::withTrashed()->where('branch_id', $refund->branch_id)->lockForUpdate()->count() + 1;
            $refund->notice_number = sprintf('CN-%03d-%05d', $refund->branch_id, $seq);
        });
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::RECEIPT_COLLECTION)
            ->useDisk('local')
            ->acceptsMimeTypes(self::RECEIPT_MIME_TYPES);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->useLogName('refunds');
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

    /** @return BelongsTo<PaymentMethod, $this> */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /** @return MorphTo<Model, $this> */
    public function invoice(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'invoice_type', 'invoice_id');
    }
}
