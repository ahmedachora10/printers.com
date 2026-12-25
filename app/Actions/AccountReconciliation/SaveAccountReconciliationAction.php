<?php

namespace App\Actions\AccountReconciliation;

use App\Models\AccountReconciliation;
use App\Models\NetworkDevice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Task 121 — save the device balances of one day and branch. An approved one is locked. */
class SaveAccountReconciliationAction
{
    /**
     * @param  list<array{network_device_id: int, card_type_id: int, amount: numeric-string|float}>  $devices
     */
    public function handle(int $branchId, string $date, array $devices, ?string $notes, User $actor): AccountReconciliation
    {
        return DB::transaction(function () use ($branchId, $date, $devices, $notes, $actor) {
            // withTrashed: the unique constraint does not see soft deletes (same as
            // SettlementFileController).
            $reconciliation = AccountReconciliation::withTrashed()->lockForUpdate()->firstOrCreate(
                ['branch_id' => $branchId, 'date' => $date],
                ['created_by' => $actor->id],
            );
            $reconciliation->restore();

            if ($reconciliation->isApproved()) {
                throw ValidationException::withMessages(['devices' => 'المطابقة معتمدة — ألغِ الاعتماد أولاً']);
            }

            // Task 146: the payment method and device number are a snapshot of the device at save
            // time.
            $known = NetworkDevice::query()->whereKey(array_column($devices, 'network_device_id'))->get()->keyBy('id');

            // ponytail: rows from before Task 146 (no device) stay as they are and cannot be edited
            // from the UI; add a migration linking them to a device if the client needs to correct
            // an old day.
            $reconciliation->devices()->whereNotNull('network_device_id')->delete();
            $reconciliation->devices()->createMany(array_map(fn (array $d) => [
                ...$d,
                'payment_method_id' => $known[$d['network_device_id']]->payment_method_id,
                'device_label' => $known[$d['network_device_id']]->number,
            ], $devices));
            $reconciliation->update([
                'devices_total' => round((float) $reconciliation->devices()->sum('amount'), 2),
                'notes' => $notes,
            ]);

            return $reconciliation;
        });
    }
}
