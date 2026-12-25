<?php

namespace App\Actions\Setting;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;

class UpdateInventoryAlertsAction
{
    /** @param array<string, mixed> $data */
    public function handle(array $data, ?int $branchId): void
    {
        DB::transaction(function () use ($data, $branchId) {
            if (array_key_exists('min_stock_alert_threshold', $data)) {
                Setting::set('min_stock_alert_threshold', $data['min_stock_alert_threshold'], $branchId);
            }

            // Task 266: shared by all branches.
            if (array_key_exists('stock_warning_pct', $data)) {
                Setting::set('stock_warning_pct', $data['stock_warning_pct']);
            }
        });
    }
}
