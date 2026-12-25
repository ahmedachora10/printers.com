<?php

namespace App\Actions\PaymentMethod;

use App\Models\PaymentMethod;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class UpdatePaymentMethodAction
{
    /** @param array<string, mixed> $data */
    public function handle(PaymentMethod $paymentMethod, array $data): PaymentMethod
    {
        return DB::transaction(function () use ($paymentMethod, $data) {
            $paymentMethod->update(Arr::except($data, 'branch_ids'));

            // Task 242: [] = general; the status toggle does not send branch_ids, so it leaves them
            // alone.
            if (array_key_exists('branch_ids', $data)) {
                $paymentMethod->branches()->sync($data['branch_ids']);
            }

            return $paymentMethod;
        });
    }
}
