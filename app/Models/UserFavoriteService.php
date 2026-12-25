<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An employee's preference for a service, which raises it to the top of the POS list (Task 76). A
 * pure pivot table: the row's existence is the preference, and deleting it cancels it.
 */
class UserFavoriteService extends Model
{
    protected $fillable = [
        'user_id',
        'branch_service_id',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<BranchService, $this> */
    public function branchService(): BelongsTo
    {
        return $this->belongsTo(BranchService::class);
    }
}
