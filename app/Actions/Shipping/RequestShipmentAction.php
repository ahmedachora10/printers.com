<?php

namespace App\Actions\Shipping;

use App\Actions\ServiceInvoice\CalculateServiceInvoiceAction;
use App\Actions\ServiceInvoice\Concerns\SyncsServiceInvoiceShipments;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceShipment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A delivery the customer asks for after their invoice was approved ("I was going to pick it up,
 * send it instead"). Saved as a pending request that does not touch the invoice until the
 * accountant approves it (ApproveShipmentAction).
 *
 * The value is settled by the same POS rules: the employee gets the zone price, management types
 * it.
 */
class RequestShipmentAction
{
    use SyncsServiceInvoiceShipments;

    public function __construct(private readonly CalculateServiceInvoiceAction $calculator) {}

    /** @param array<string, mixed> $data One delivery with the `shipments.*` fields */
    public function handle(ServiceInvoice $invoice, array $data, User $actor): ServiceInvoiceShipment
    {
        $shipment = $this->calculator->resolveShipment($data, 'shipments.0', (int) $invoice->branch_id, $invoice->customer_id);

        // The delivery log and settlement revolve around the driver, so there is no delivery
        // without one.
        if ($shipment === null || $shipment['provider_id'] === null) {
            throw ValidationException::withMessages(['shipments.0.provider_id' => 'اختر السائق أو شركة التوصيل.']);
        }

        return DB::transaction(function () use ($invoice, $shipment, $actor) {
            $row = $invoice->pendingShipments()->create([
                ...collect($shipment)->only(['provider_id', 'zone_id', 'distance_km', 'customer_address_id', 'address', 'fee'])->all(),
                'requested_by' => $actor->id,
            ]);

            $this->saveShippingAddress($invoice, $row, $shipment);

            return $row;
        });
    }
}
