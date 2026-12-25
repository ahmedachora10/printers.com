<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Task 146 — a branch's network (POS) device; one default per branch is filled into a new
 * reconciliation.
 */
class NetworkDevice extends Model
{
    use SoftDeletes;

    protected $fillable = ['branch_id', 'payment_method_id', 'name', 'number', 'is_default'];

    protected $casts = ['is_default' => 'boolean'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class)->withTrashed();
    }
}
