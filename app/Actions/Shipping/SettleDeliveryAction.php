<?php

namespace App\Actions\Shipping;

use App\Models\Expense;
use App\Models\ServiceInvoiceShipment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Task 111 — "hand over the delivery amount": the driver's wage is recorded as an approved expense
 * linked to the delivery and its driver. Cash comes off the drawer (Task 110), a transfer does not
 * touch it. The invoice status (customer payment) is untouched — but there is no settlement before
 * it is fully paid (Task 193).
 *
 * Task 170: settlement is per delivery — an invoice with two drivers is settled with each
 * separately.
 */
class SettleDeliveryAction
{
    /** @param array{amount: numeric, paid_from: string, bank_account_id?: ?int, expense_category_id: int} $data */
    public function handle(ServiceInvoiceShipment $shipment, array $data): Expense
    {
        return DB::transaction(function () use ($shipment, $data) {
            // Locking the delivery prevents two concurrent settlements of it.
            ServiceInvoiceShipment::whereKey($shipment->id)->lockForUpdate()->first();

            if ($shipment->isPending()) {
                throw ValidationException::withMessages(['amount' => 'طلب التوصيل لم يعتمده المحاسب بعد']);
            }

            if ($shipment->settlement()->exists()) {
                throw ValidationException::withMessages(['amount' => 'سُوّي هذا الطلب مسبقاً']);
            }

            $user = auth()->user();
            $invoice = $shipment->invoice;

            // Task 193: one place guarding both the invoice button and the delivery log.
            if ($invoice->remainingAmount() > 0) {
                throw ValidationException::withMessages(['amount' => 'لا يُسلَّم مبلغ التوصيل قبل سداد الفاتورة كاملاً']);
            }

            $expense = Expense::query()->forceCreate([
                'expense_category_id' => $data['expense_category_id'],
                'branch_id' => $invoice->branch_id,
                'service_invoice_shipment_id' => $shipment->id,
                'delivery_provider_id' => $shipment->provider_id,
                'user_id' => $user->id,
                'qty' => 1,
                'unit_price' => $data['amount'],
                'total' => $data['amount'],
                'paid_from' => $data['paid_from'],
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'supplier_name' => $shipment->provider?->name,
                'comment' => "تسوية توصيل {$invoice->invoice_number}",
                'date' => today(),
                // Whoever settles is whoever approves (branch manager/super admin), so it counts in
                // the reports immediately.
                'approved_at' => now(),
                'approved_by' => $user->id,
            ]);
            $expense->syncInvoices([['id' => $invoice->id]]);

            return $expense;
        });
    }
}
