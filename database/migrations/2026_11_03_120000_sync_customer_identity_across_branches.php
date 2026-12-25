<?php

use App\Models\Customer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The same customer in more than one branch (same mobile) became one identity: the identity fields
 * (Customer::IDENTITY_FIELDS) are unified on their rows from a reference row — a name other than
 * the walk-in customer's first, then the most recently edited. Each branch's transactions, points
 * and tier are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('customers')
            ->whereNotNull('phone')
            ->whereNull('deleted_at')
            ->get(['id', 'updated_at', ...Customer::IDENTITY_FIELDS])
            ->groupBy('phone')
            ->filter(fn ($group) => $group->count() > 1)
            ->each(function ($group) {
                $reference = $group
                    ->sortByDesc(fn ($c) => [$c->full_name !== Customer::WALK_IN_NAME, (string) $c->updated_at])
                    ->first();

                DB::table('customers')
                    ->whereIn('id', $group->pluck('id')->reject(fn ($id) => $id === $reference->id))
                    ->update(collect($reference)->only(Customer::IDENTITY_FIELDS)->all());
            });
    }
};
