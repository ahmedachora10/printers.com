<?php

namespace App\Actions\Report;

use App\Enums\InvoiceStatusEnum;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceHelper;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Collection events: every payment on its date, an invoice paid at the sale for its total on its
 * paid day, and a refund as a negative event on the day it was recorded. The basis of the sales
 * report, the dashboard and incentives (Tasks 201–203), so the definition of "sales" does not
 * differ between screens.
 */
class CollectionEvents
{
    /**
     * The statuses that had money collected on them. A returned invoice stays:
     * its sale belongs to the day it was collected, and the refund is its own
     * negative event on the day the money went back (task 172).
     */
    public const COLLECTED_STATUSES = [
        InvoiceStatusEnum::PAID->value,
        InvoiceStatusEnum::PARTIALLY_PAID->value,
        InvoiceStatusEnum::RETURNED->value,
    ];

    /** Sum of every discount column of one invoice table, under an alias. */
    private function discounts(string $alias): string
    {
        return "({$alias}.tier_discount_amount + {$alias}.coupon_discount + {$alias}.points_discount + {$alias}.agent_discount + {$alias}.manual_discount)";
    }

    /**
     * Task 93 — the delivery fee, read from the invoice table or zero.
     *
     * ⚠️ The report is a union of the two invoice tables, and product invoices have no shipping
     * column at this stage: their branch needs an explicit `0`, or the union's columns fall out of
     * line.
     */
    private function shipping(string $table, string $alias): string
    {
        return $table === 'service_invoices' ? "{$alias}.shipping_fee" : '0';
    }

    /**
     * And what was refunded of it on the refund — by the accountant's written decision, not a
     * proportional inference.
     */
    private function shippingRefunded(string $table, string $alias): string
    {
        return $table === 'service_invoices' ? "{$alias}.shipping_refunded" : '0';
    }

    /**
     * Every collection event of one invoice table, with the scope filters
     * applied — the base of every figure in this report.
     *
     * Two sources are unioned:
     *  A. one row per recorded payment (deposit or instalment), dated by that
     *     payment and carrying its own payment method;
     *  B. one row per paid invoice that has no payment rows at all — settled in
     *     one go at the till — worth its whole total and dated by paid_at;
     *  C. one *negative* row per refund, dated by the day the money went back.
     *
     * Because DB::table() bypasses the SoftDeletes global scope, deleted rows
     * are excluded explicitly.
     *
     * @param  array<string, mixed>  $scope
     */
    public function handle(string $table, array $scope): Builder
    {
        $morphClass = self::morphClassFor($table);
        $discounts = $this->discounts('i');
        $shipping = $this->shipping($table, 'i');
        $shippingRefunded = $this->shippingRefunded($table, 'r');
        // The payment's share of the invoice: it distributes the invoice figures (subtotal,
        // discounts, VAT) so the equation stays consistent under partial collection. Multiplying by
        // 1.0 forces decimal division — SQLite divides integers as integers, which would make the
        // share zero.
        $share = '(p.amount * 1.0) / NULLIF(i.total_amount, 0)';

        $payments = DB::table('invoice_payments as p')
            ->join($table.' as i', 'i.id', '=', 'p.invoice_id')
            ->where('p.invoice_type', $morphClass)
            ->whereNull('i.deleted_at')
            ->whereIn('i.status', self::COLLECTED_STATUSES)
            ->select([
                DB::raw('i.id as invoice_id'),
                // Task 106: a payment carries its receipt, so the event is identified by it.
                DB::raw('p.id as payment_id'),
                DB::raw('i.invoice_number as invoice_number'),
                // Task 178: the invoice creation date next to its collection day.
                DB::raw('i.created_at as invoice_created_at'),
                DB::raw('i.branch_id as branch_id'),
                DB::raw('i.user_id as user_id'),
                DB::raw('COALESCE(p.payment_method_id, i.payment_method_id) as payment_method_id'),
                DB::raw('p.paid_at as realized_at'),
                DB::raw('p.amount as realized'),
                DB::raw("i.subtotal * ({$share}) as subtotal_share"),
                DB::raw("{$discounts} * ({$share}) as discounts_share"),
                DB::raw("i.vat_amount * ({$share}) as vat_share"),
                // Delivery follows the share like the other invoice figures: a partial payment
                // carries part of the shipping as it carries part of the VAT.
                DB::raw("{$shipping} * ({$share}) as shipping_share"),
                DB::raw('0 as refunded'),
            ]);

        $direct = DB::table($table.' as i')
            ->whereNull('i.deleted_at')
            // A returned invoice that was paid at the sale remains a sale on its paid day (Task
            // 172); one returned while due has no paid_at, so the whereNotNull below drops it.
            ->whereIn('i.status', [InvoiceStatusEnum::PAID->value, InvoiceStatusEnum::RETURNED->value])
            ->whereNotExists(fn ($q) => $q->from('invoice_payments as p')
                ->where('p.invoice_type', $morphClass)
                ->whereColumn('p.invoice_id', 'i.id'))
            ->select([
                DB::raw('i.id as invoice_id'),
                DB::raw('NULL as payment_id'),
                DB::raw('i.invoice_number as invoice_number'),
                DB::raw('i.created_at as invoice_created_at'),
                DB::raw('i.branch_id as branch_id'),
                DB::raw('i.user_id as user_id'),
                DB::raw('i.payment_method_id as payment_method_id'),
                DB::raw('i.paid_at as realized_at'),
                DB::raw('i.total_amount as realized'),
                DB::raw('i.subtotal as subtotal_share'),
                DB::raw("{$discounts} as discounts_share"),
                DB::raw('i.vat_amount as vat_share'),
                DB::raw("{$shipping} as shipping_share"),
                DB::raw('0 as refunded'),
            ]);

        // C. Refunds — negative events by their share of the invoice, dated on the return day,
        // partial or full: the returned invoice's sale stayed in the two branches above.
        $refundShare = '(r.amount * 1.0) / NULLIF(i.total_amount, 0)';

        $refunds = DB::table('refunds as r')
            ->join($table.' as i', 'i.id', '=', 'r.invoice_id')
            ->where('r.invoice_type', $morphClass)
            ->whereNull('r.deleted_at')
            ->whereNull('i.deleted_at')
            ->whereIn('i.status', self::COLLECTED_STATUSES)
            ->select([
                DB::raw('i.id as invoice_id'),
                DB::raw('NULL as payment_id'),
                DB::raw('i.invoice_number as invoice_number'),
                DB::raw('i.created_at as invoice_created_at'),
                DB::raw('i.branch_id as branch_id'),
                // A refund is attributed to the invoice creator, not to whoever recorded it: it
                // affects that employee's sales. Same convention as the daily report.
                DB::raw('i.user_id as user_id'),
                // Task 131: by the refund method written on the refund — that is where the money
                // left from, so drawer cash is reduced by cash refunds only. An old refund without
                // a method stays on its invoice's method, as before.
                DB::raw('COALESCE(r.payment_method_id, i.payment_method_id) as payment_method_id'),
                DB::raw('r.created_at as realized_at'),
                DB::raw('-r.amount as realized'),
                DB::raw("-i.subtotal * ({$refundShare}) as subtotal_share"),
                DB::raw("-{$discounts} * ({$refundShare}) as discounts_share"),
                DB::raw("-i.vat_amount * ({$refundShare}) as vat_share"),
                // The refunded shipping is written on the refund row by the accountant's decision,
                // so it is not distributed proportionally like the other figures: a refund that did
                // not return shipping does not reduce the delivery total, and one that did reduces
                // it by exactly what was returned.
                DB::raw("-{$shippingRefunded} as shipping_share"),
                DB::raw('r.amount as refunded'),
            ]);

        return DB::query()
            ->fromSub($payments->unionAll($direct)->unionAll($refunds), 'events')
            ->whereNotNull('events.realized_at')
            ->when($scope['branchIds'], fn ($q) => $q->whereIn('events.branch_id', $scope['branchIds']))
            ->when($scope['from'], fn ($q) => $q->where('events.realized_at', '>=', $scope['from']))
            ->when($scope['to'], fn ($q) => $q->where('events.realized_at', '<=', $scope['to']));
    }

    /**
     * Task 204 — the same events distributed over the participants: each service invoice event is
     * split between its owner and helpers by their shares (ServiceInvoiceHelper::salesShares), so
     * `events.user_id` is whoever the sales are attributed to and `events.realized` their part.
     * Product invoices have no helpers, so they stay with their owner as is.
     *
     * @param  array<string, mixed>  $scope
     */
    public function perEmployee(string $table, array $scope): Builder
    {
        $events = $this->handle($table, $scope);

        if ($table !== 'service_invoices') {
            return $events;
        }

        return DB::query()->fromSub(
            $events->joinSub(ServiceInvoiceHelper::salesShares(), 'sp', 'sp.invoice_id', '=', 'events.invoice_id')
                ->select([
                    'events.invoice_id',
                    'events.branch_id',
                    'events.realized_at',
                    'sp.user_id',
                    DB::raw('events.realized * sp.factor as realized'),
                    // The products line on the dashboard carries over its share without shipping.
                    DB::raw('events.shipping_share * sp.factor as shipping_share'),
                ]),
            'events',
        );
    }

    /** The morph class stored on invoice_payments for one invoice table. */
    public static function morphClassFor(string $table): string
    {
        return $table === 'product_invoices' ? ProductInvoice::class : ServiceInvoice::class;
    }
}
