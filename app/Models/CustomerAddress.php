<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Task 93 — an address in the customer's address book, carrying its delivery zone.
 *
 * Holding `delivery_zone_id` here is the essence of "linking the address to the delivery distance":
 * choosing the address in the POS fills the price by itself, so the cashier does not guess a
 * distance.
 */
class CustomerAddress extends Model
{
    use HasFactory, LogsActivity, SoftDeletes;

    protected $fillable = [
        'customer_id',
        'branch_id',
        'label',
        'address',
        'location_url',
        'delivery_zone_id',
        'is_default',
    ];

    protected $casts = [
        'is_default' => 'boolean',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class);
    }

    /** What the picker shows: "Office — King Fahd Road". */
    public function displayLabel(): string
    {
        return $this->label ? "{$this->label} — {$this->address}" : (string) $this->address;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->useLogName('customer');
    }
}
