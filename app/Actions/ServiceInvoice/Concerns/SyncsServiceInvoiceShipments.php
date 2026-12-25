<?php

namespace App\Actions\ServiceInvoice\Concerns;

use App\Models\CustomerAddress;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceShipment;
use Illuminate\Validation\ValidationException;

/**
 * Task 170 — save the deliveries as computed by CalculateServiceInvoiceAction.
 *
 * A delivery that comes back with its id is updated in place, so its driver settlement (Task 111)
 * stays linked to it through the edit; one that does not come back is deleted — except a delivery
 * already settled with its driver: that money left the drawer, so the settlement must first be
 * cancelled from the delivery log.
 */
trait SyncsServiceInvoiceShipments
{
    /** @param list<array<string, mixed>> $shipments */
    protected function syncShipments(ServiceInvoice $invoice, array $shipments): void
    {
        $existing = $invoice->shipments()->with('settlement')->get();
        $kept = [];

        foreach ($shipments as $shipment) {
            $attributes = collect($shipment)->only([
                'provider_id', 'zone_id', 'distance_km', 'customer_address_id', 'address', 'fee',
            ])->all();

            // An id that does not belong to this invoice is treated as a new delivery.
            $row = $existing->find($shipment['id'] ?? 0);
            $row ? $row->update($attributes) : $row = $invoice->shipments()->create($attributes);
            $kept[] = $row->id;

            $this->saveShippingAddress($invoice, $row, $shipment);
        }

        $removed = $existing->except($kept);

        if ($removed->contains(fn (ServiceInvoiceShipment $s) => $s->settlement !== null)) {
            throw ValidationException::withMessages([
                'shipments' => 'طلب توصيلٍ سُوّي مع سائقه لا يُحذف — ألغِ التسوية من كشف التوصيل أولاً.',
            ]);
        }

        // Eloquent's except() matches model keys but re-indexes — so modelKeys(), not keys().
        ServiceInvoiceShipment::query()->whereKey($removed->modelKeys())->delete();
        $invoice->unsetRelation('shipments');
    }

    /**
     * Task 93 — save a new delivery address in the customer's address book.
     *
     * **Adds, never replaces**: a customer who once asked for delivery to their office does not
     * have the home address saved a year ago overwritten. A row is written only when the cashier
     * explicitly asks, and for a customer with a card: a walk-in's address is just a snapshot on
     * the delivery. The `address` snapshot on the delivery remains the printed one however the book
     * changes later.
     *
     * @param  array<string, mixed>  $shipment
     */
    private function saveShippingAddress(ServiceInvoice $invoice, ServiceInvoiceShipment $row, array $shipment): void
    {
        // An address already picked from the book is not copied into a second row.
        if (! $shipment['save_address'] || $invoice->customer_id === null || $row->customer_address_id !== null) {
            return;
        }

        $address = trim((string) ($row->address ?? ''));

        if ($address === '') {
            return;
        }

        // The same address twice does not become two rows: the cashier may retype it verbatim. The
        // address book is per branch: delivery zones and their prices are specific to the branch.
        $book = CustomerAddress::query()
            ->where('customer_id', $invoice->customer_id)
            ->where('branch_id', $invoice->branch_id);

        $saved = (clone $book)->where('address', $address)->first();

        $saved ??= CustomerAddress::create([
            'customer_id' => $invoice->customer_id,
            'branch_id' => $invoice->branch_id,
            'label' => $this->trimmedOrNull($shipment['address_label']),
            'address' => $address,
            'location_url' => $this->trimmedOrNull($shipment['location_url']),
            'delivery_zone_id' => $row->zone_id,
            // A customer's first address is their default; later ones do not displace an existing
            // default.
            'is_default' => ! $book->exists(),
        ]);

        $row->update(['customer_address_id' => $saved->id]);
    }

    private function trimmedOrNull(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed === '' ? null : $trimmed;
    }
}
