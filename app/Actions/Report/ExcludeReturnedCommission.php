<?php

namespace App\Actions\Report;

use App\Enums\InvoiceStatusEnum;
use App\Models\ServiceInvoiceHelper;
use App\Models\ServiceInvoiceLine;
use Illuminate\Database\Query\Builder;

/**
 * The shared rule for treating a returned invoice's commission (Task 10), called by both the
 * commission report and the daily report so they do not give two different figures for the same
 * day.
 *
 * A return writes an opposite negative row instead of modifying the ledger (an insert-only table),
 * so offsetting alone only works if the report window happens to include both the earning and the
 * return. Dropping both rows makes "due" correct in every window.
 *
 * What was actually **paid**, however, stays counted: that money left the drawer and is not
 * recovered (M14).
 *
 * Task 283: unpaid rows whose sum on the line is negative stay as well — a decrease carried to the
 * next payout by revising a refund after its commission was paid, and dropping it would show more
 * due than will be paid.
 */
class ExcludeReturnedCommission
{
    /**
     * Drop the unpaid ledger rows of returned service invoices from a
     * commission_ledger query, in place.
     *
     * @param  Builder  $query  a query already rooted at commission_ledger
     */
    public static function apply(Builder $query): Builder
    {
        return $query->where(
            fn (Builder $q) => $q
                ->whereNotNull('commission_ledger.paid_at')
                ->orWhereNotExists(fn (Builder $sub) => self::returnedInvoice($sub))
                ->orWhereExists(fn (Builder $sub) => $sub->selectRaw('1')
                    ->from('commission_ledger as carried')
                    ->whereColumn('carried.invoice_line_id', 'commission_ledger.invoice_line_id')
                    ->whereColumn('carried.invoice_line_type', 'commission_ledger.invoice_line_type')
                    ->whereColumn('carried.user_id', 'commission_ledger.user_id')
                    ->whereNull('carried.paid_at')
                    ->groupBy('carried.user_id')
                    ->havingRaw('SUM(carried.amount) < 0')),
        );
    }

    /**
     * Correlated subquery: does this ledger row belong to a returned invoice?
     * Written as EXISTS rather than a join so it composes with every caller.
     */
    public static function returnedInvoice(Builder $query): Builder
    {
        // The row belongs to an invoice line (its owner) or to one of its helpers.
        return $query->selectRaw('1')
            ->from('service_invoices')
            ->where('service_invoices.status', InvoiceStatusEnum::RETURNED->value)
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q
                    ->where('commission_ledger.invoice_line_type', ServiceInvoiceLine::class)
                    ->whereExists(fn (Builder $s) => $s->selectRaw('1')->from('service_invoice_lines')
                        ->whereColumn('service_invoice_lines.id', 'commission_ledger.invoice_line_id')
                        ->whereColumn('service_invoice_lines.invoice_id', 'service_invoices.id')))
                ->orWhere(fn (Builder $q) => $q
                    ->where('commission_ledger.invoice_line_type', ServiceInvoiceHelper::class)
                    ->whereExists(fn (Builder $s) => $s->selectRaw('1')->from('service_invoice_helpers')
                        ->whereColumn('service_invoice_helpers.id', 'commission_ledger.invoice_line_id')
                        ->whereColumn('service_invoice_helpers.service_invoice_id', 'service_invoices.id'))));
    }
}
