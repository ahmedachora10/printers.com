<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Account reconciliation for one day and branch (Tasks 121 and 122).
 *
 * The system figures (system_net, auto_total, auto_breakdown) are null until approval — computed
 * live before it and frozen at it. The status is derived from the difference.
 */
class AccountReconciliation extends Model implements HasMedia
{
    use InteractsWithMedia, SoftDeletes;

    /** Task 122 — the network devices' balancing file, on the private disk. */
    public const SETTLEMENT_FILE = 'settlement_file';

    // `date` deliberately has no cast: it stays a Y-m-d string, so firstOrCreate matches the
    // existing row on SQLite (a date cast writes a time and breaks the unique constraint).
    protected $fillable = [
        'branch_id', 'date', 'created_by',
        'system_net', 'auto_total', 'auto_breakdown', 'devices_total', 'notes',
        'approved_by', 'approved_at', 'figures_changed_at',
    ];

    protected $casts = [
        'system_net' => 'decimal:2',
        'auto_total' => 'decimal:2',
        'auto_breakdown' => 'array',
        'devices_total' => 'decimal:2',
        'approved_at' => 'datetime',
        'figures_changed_at' => 'datetime',
    ];

    public function devices(): HasMany
    {
        // Task 156: in saving order — the UI rebuilds the blocks from it.
        return $this->hasMany(AccountReconciliationDevice::class)->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::SETTLEMENT_FILE)
            ->singleFile()
            ->useDisk('local');
    }

    public function settlementFile(): ?Media
    {
        return $this->getFirstMedia(self::SETTLEMENT_FILE);
    }
}
