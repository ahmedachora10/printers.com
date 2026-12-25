<?php

namespace App\Http\Controllers;

use App\Actions\Shipping\SettleDeliveryAction;
use App\Http\Requests\Shipping\SettleDeliveryRequest;
use App\Models\DeliveryProvider;
use App\Models\Expense;
use App\Models\ServiceInvoiceShipment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Task 111 — settling the driver's wage per delivery (Task 170) from the delivery log, and
 * cancelling it.
 */
class DeliverySettlementController extends Controller
{
    public function store(SettleDeliveryRequest $request, ServiceInvoiceShipment $shipment, SettleDeliveryAction $action): RedirectResponse
    {
        $invoice = $shipment->invoice;
        abort_if($invoice === null, 404);
        Gate::authorize('settle', [DeliveryProvider::class, $invoice->branch_id]);
        abort_if($shipment->provider_id === null, 422, 'الطلب بلا سائق');

        $action->handle($shipment, $request->validated());

        return back()->with('success', "تمت تسوية توصيل {$invoice->invoice_number}");
    }

    /**
     * Cancelling is a soft delete of the expense with a recorded reason — an "edit" is a
     * cancellation followed by a new settlement.
     */
    public function destroy(Request $request, Expense $expense): RedirectResponse
    {
        abort_if($expense->delivery_provider_id === null, 404);
        Gate::authorize('settle', [DeliveryProvider::class, $expense->branch_id]);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        DB::transaction(function () use ($expense, $reason) {
            $expense->delete();
            activity('expenses')->performedOn($expense)->causedBy(auth()->user())
                ->withProperties(['reason' => $reason])->log('إلغاء تسوية توصيل');
        });

        return back()->with('success', 'تم إلغاء التسوية');
    }
}
