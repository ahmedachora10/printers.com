<?php

namespace App\Actions\DeliveryProvider;

use App\Models\DeliveryProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The delete is soft, and refused once the provider is mentioned on an invoice: the printed
 * delivery statement carries its name, so deleting it leaves an invoice pointing at nothing.
 */
class DeleteDeliveryProviderAction
{
    public function handle(DeliveryProvider $provider): void
    {
        if ($this->isReferencedByInvoices($provider)) {
            throw ValidationException::withMessages([
                'delivery_provider' => 'لا يمكن حذف المزوّد لأنه مرتبط بفواتير توصيل.',
            ]);
        }

        DB::transaction(fn () => $provider->delete());
    }

    private function isReferencedByInvoices(DeliveryProvider $provider): bool
    {
        return DB::table('service_invoice_shipments')
            ->where('provider_id', $provider->id)
            ->exists();
    }
}
