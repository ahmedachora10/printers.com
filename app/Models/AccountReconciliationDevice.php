<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Task 121 — one network device's balancing. Task 146: a row = device + card type + amount;
 * payment_method_id and device_label (the device number) are a snapshot of the device at save time.
 * Older rows have neither device nor type.
 */
class AccountReconciliationDevice extends Model
{
    protected $fillable = ['payment_method_id', 'network_device_id', 'card_type_id', 'device_label', 'amount'];

    protected $casts = ['amount' => 'decimal:2'];

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class)->withTrashed();
    }
}
