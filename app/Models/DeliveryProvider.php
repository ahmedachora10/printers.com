<?php

namespace App\Models;

use App\Enums\DeliveryProviderTypeEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Task 93 — a driver or delivery company owned by a branch.
 *
 * No dues and no settlement at this stage: the delivery value is recorded on the invoice and
 * attributed to the provider, and the dues statement stays a separate task — otherwise this becomes
 * a whole second agent system (M26) inside a single item.
 */
class DeliveryProvider extends Model
{
    use HasFactory, LogsActivity, SoftDeletes;

    protected $fillable = [
        'branch_id',
        'name',
        'type',
        'phone',
        'notes',
        'is_active',
    ];

    protected $casts = [
        'type' => DeliveryProviderTypeEnum::class,
        'is_active' => 'boolean',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->useLogName('shipping');
    }

    /**
     * The branch's active delivery providers (Task 93).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function posOptions(?int $branchId): Collection
    {
        if ($branchId === null) {
            return collect();
        }

        return DeliveryProvider::query()
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (DeliveryProvider $provider) => [
                'id' => $provider->id,
                'name' => $provider->name,
                'typeLabel' => $provider->type->label(),
            ]);
    }
}
