<?php

namespace App\Actions\Expense;

use App\Models\DeliveryProvider;
use App\Models\Expense;
use App\Models\ServiceInvoice;
use Illuminate\Support\Facades\DB;

class UpdateExpenseAction
{
    /** @param array<string, mixed> $data */
    public function handle(Expense $expense, array $data): Expense
    {
        $qty = $data['qty'] ?? $expense->qty;
        $unitPrice = $data['unit_price'] ?? $expense->unit_price;
        $data['total'] = bcmul((string) $qty, (string) $unitPrice, 2);
        $attachments = $data['attachments'] ?? [];
        $removeIds = $data['remove_attachment_ids'] ?? [];
        // The dialog always sends the full set of links, and an empty list is not sent in multipart
        // — so absent = no links.
        $invoices = $data['invoices'] ?? [];
        unset($data['attachments'], $data['remove_attachment_ids'], $data['invoices']);

        // Task 198: a settlement's link to its order and invoice is fixed, and its supplier is the
        // driver's name.
        $isSettlement = $expense->delivery_provider_id !== null;
        if ($isSettlement) {
            $data['supplier_name'] = DeliveryProvider::whereKey($data['delivery_provider_id'])->value('name');
        }

        return DB::transaction(function () use ($expense, $data, $attachments, $removeIds, $invoices, $isSettlement) {
            $before = $this->invoicesLabel($expense);

            $expense->update($data);
            if (! $isSettlement) {
                $expense->syncInvoices($invoices);
            }

            // The links live in a pivot table logFillable cannot see — logged here so the
            // post-approval log (Task 113) stays complete.
            $after = $this->invoicesLabel($expense);
            if ($before !== $after) {
                activity('expenses')->performedOn($expense)->causedBy(auth()->user())->event('updated')
                    ->withProperties(['old' => ['invoices' => $before ?: null], 'attributes' => ['invoices' => $after ?: null]])
                    ->log('updated');
            }

            $expense->attachments()->whereIn('id', $removeIds)->each->delete();

            foreach ($attachments as $attachment) {
                $expense->addMedia($attachment)->toMediaCollection(Expense::ATTACHMENT);
            }

            return $expense->fresh();
        });
    }

    /** "SINV-1 (60.00), SINV-2 (40.00)" — for comparison and for the log. */
    private function invoicesLabel(Expense $expense): string
    {
        return $expense->invoices()->orderBy('service_invoices.id')->get()
            ->map(fn (ServiceInvoice $invoice) => $invoice->invoice_number.' ('.number_format((float) $invoice->pivot->amount, 2, '.', '').')')
            ->implode('، ');
    }
}
