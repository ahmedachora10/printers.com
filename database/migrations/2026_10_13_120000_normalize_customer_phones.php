<?php

use App\Models\Customer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Unifies existing customer mobiles to 05XXXXXXXX (Customer::normalizePhone). The mobile is unique
 * per branch (deleted ones count in the index), so customers whose mobiles become the same number
 * in the same branch keep their rows untouched, and are logged in laravel.log to be merged by hand
 * from the customer merge screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('customers')
            ->whereNotNull('phone')
            ->get(['id', 'branch_id', 'phone'])
            ->groupBy(fn ($c) => $c->branch_id.'|'.Customer::normalizePhone($c->phone))
            ->each(function ($group) {
                $phone = Customer::normalizePhone($group->first()->phone);

                if ($phone === null) {
                    return; // No digits at all: no format to unify to, and no "duplicate".
                }

                if ($group->count() > 1) {
                    Log::warning('normalize_customer_phones: same phone in one branch — merge manually', [
                        'branch_id' => $group->first()->branch_id,
                        'phone' => $phone,
                        'customer_ids' => $group->pluck('id')->all(),
                    ]);

                    return;
                }

                if ($phone !== $group->first()->phone) {
                    DB::table('customers')->where('id', $group->first()->id)->update(['phone' => $phone]);
                }
            });
    }
};
