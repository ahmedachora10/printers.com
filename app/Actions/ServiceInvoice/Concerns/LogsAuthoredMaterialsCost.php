<?php

namespace App\Actions\ServiceInvoice\Concerns;

use App\Models\ServiceInvoice;

/**
 * Task 77: logs who typed the materials cost of an "open cost" line in the activity log.
 *
 * The number sets the selling price floor (Task 65) and comes off the commission base of whoever
 * typed it (Task 54), so having an interested party write it calls for a reviewable trace — and the
 * invoice itself has no column telling a number the employee typed from one that came from the
 * service definition.
 */
trait LogsAuthoredMaterialsCost
{
    /** @param list<array<string, mixed>> $lines rows from CalculateServiceInvoiceAction */
    protected function logAuthoredMaterialsCost(ServiceInvoice $invoice, array $lines): void
    {
        $authored = array_values(array_filter($lines, fn (array $line) => ($line['materials_cost_authored'] ?? false) === true));

        if ($authored === []) {
            return;
        }

        activity('invoices')
            ->performedOn($invoice)
            ->causedBy(auth()->user())
            ->withProperties([
                'lines' => array_map(fn (array $line) => [
                    'service' => $line['service_name'],
                    'materialsCost' => $line['materials_cost'],
                    'materialsTotal' => $line['materials_total'],
                ], $authored),
            ])
            ->log("تكلفة خامات كتبها الموظف على الفاتورة {$invoice->invoice_number}");
    }
}
