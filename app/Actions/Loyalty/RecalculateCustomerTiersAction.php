<?php

namespace App\Actions\Loyalty;

use App\Enums\CustomerTierEnum;
use App\Enums\CustomerTypeEnum;
use App\Enums\InvoiceStatusEnum;
use App\Models\CustomerBranch;
use App\Models\LoyaltyConfig;
use App\Models\ProductInvoice;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rebuild every customer's cumulative spend and loyalty tier from their invoices — a one-off
 * correction run after the tier rule changed.
 *
 * Two things combined to show customers in a tier their spend does not reach:
 *
 *  1. spend was added net of VAT but subtracted VAT-inclusive when an invoice was returned, so
 *     every return took off an extra 15%;
 *  2. a tier never went down, so it stayed hanging above spend that had dropped below it.
 *
 * Both measures are now the same — the VAT-inclusive total — and the tier follows spend up and
 * down, so this action rewrites history under the new rule.
 *
 * What counts is what the engine would have counted had it used the new rule from the start:
 * **paid** invoices only (returned and cancelled ones drop out by status), with no agent on the
 * invoice, for an **individual** customer not linked to an agent, in a branch whose loyalty program
 * is active — minus whatever was refunded of their value.
 *
 * Points are not touched: their balance is an immutable ledger that is not rebuilt, and this action
 * is about tiers only.
 */
class RecalculateCustomerTiersAction
{
    /**
     * @param  int|null  $branchId  A specific branch, or all branches when null
     * @param  bool  $dryRun  Computes and reports without writing
     * @return array{scanned: int, changed: int, promoted: int, demoted: int, spendCorrected: int, rows: Collection<int, array<string, mixed>>}
     */
    public function handle(?int $branchId = null, bool $dryRun = false, ?User $actor = null): array
    {
        $configs = LoyaltyConfig::query()
            ->where('is_active', true)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get();

        $rows = collect();
        $scanned = 0;

        foreach ($configs as $config) {
            $scanned += $this->recalculateBranch($config, $rows, $dryRun, $actor);
        }

        return [
            'scanned' => $scanned,
            'changed' => $rows->count(),
            'promoted' => $rows->where('direction', 'promoted')->count(),
            'demoted' => $rows->where('direction', 'demoted')->count(),
            'spendCorrected' => $rows->where('spendChanged', true)->count(),
            'rows' => $rows,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private function recalculateBranch(LoyaltyConfig $config, Collection $rows, bool $dryRun, ?User $actor): int
    {
        $branchId = (int) $config->branch_id;

        // Invoice and refund totals are read for the whole branch in four queries, not two per
        // customer.
        $spendByCustomer = $this->spendByCustomer($branchId);

        // The branch accounts of its individual, agent-less customers.
        $accounts = CustomerBranch::query()
            ->with('customer:id,full_name')
            ->where('branch_id', $branchId)
            ->whereNull('agent_id')
            ->whereHas('customer', fn ($q) => $q->where('customer_type', CustomerTypeEnum::Individual))
            ->get();

        foreach ($accounts as $account) {
            $newSpend = round((float) ($spendByCustomer[$account->customer_id] ?? 0), 2);
            $newTier = $config->tierForSpend($newSpend);

            $oldSpend = round((float) $account->cumulative_spend, 2);
            $oldTier = $account->tier;

            if ($newTier === $oldTier && abs($newSpend - $oldSpend) < 0.01) {
                continue;
            }

            $rows->push([
                'customerId' => $account->customer_id,
                'customerName' => $account->customer->full_name,
                'branchId' => $branchId,
                'fromSpend' => $oldSpend,
                'toSpend' => $newSpend,
                'spendChanged' => abs($newSpend - $oldSpend) >= 0.01,
                'fromTier' => $oldTier,
                'toTier' => $newTier,
                'direction' => $this->direction($oldTier, $newTier),
            ]);

            if (! $dryRun) {
                $this->apply($account, $newSpend, $newTier, $actor);
            }
        }

        return $accounts->count();
    }

    private function apply(CustomerBranch $account, float $spend, CustomerTierEnum $tier, ?User $actor): void
    {
        DB::transaction(function () use ($account, $spend, $tier, $actor) {
            $locked = CustomerBranch::lockFor($account->customer_id, $account->branch_id);

            $fromTier = $locked->tier;
            $fromSpend = (float) $locked->cumulative_spend;

            $locked->update(['cumulative_spend' => $spend, 'tier' => $tier]);

            // Every tier change leaves a reviewable trace, just like a manual override — with no
            // causer when the command runs from the scheduler.
            activity('customers')
                ->performedOn($locked->customer)
                ->causedBy($actor)
                ->withProperties([
                    'branch_id' => $locked->branch_id,
                    'from_tier' => $fromTier->value,
                    'to_tier' => $tier->value,
                    'from_cumulative_spend' => round($fromSpend, 2),
                    'to_cumulative_spend' => $spend,
                    'reason' => 'إعادة احتساب الفئات بعد تصحيح قاعدة حد الإنفاق',
                ])
                ->log('إعادة احتساب مستوى الولاء');
        });
    }

    private function direction(CustomerTierEnum $from, CustomerTierEnum $to): string
    {
        return match (true) {
            $to->rank() > $from->rank() => 'promoted',
            $to->rank() < $from->rank() => 'demoted',
            default => 'unchanged',
        };
    }

    /**
     * The spend each customer in the branch is entitled to: the total of their paid agent-less
     * invoices, VAT included, minus what was refunded from them.
     *
     * @return Collection<int, float>
     */
    private function spendByCustomer(int $branchId): Collection
    {
        /** @var Collection<int, float> $spend */
        $spend = collect();

        $accumulate = function (Collection $sums, float $sign) use ($spend): void {
            foreach ($sums as $customerId => $total) {
                $spend[$customerId] = ($spend[$customerId] ?? 0.0) + $sign * (float) $total;
            }
        };

        $accumulate($this->invoiceTotals($branchId, ProductInvoice::class), 1);
        $accumulate($this->invoiceTotals($branchId, ServiceInvoice::class), 1);
        $accumulate($this->refundTotals($branchId, ProductInvoice::class, 'product_invoices'), -1);
        $accumulate($this->refundTotals($branchId, ServiceInvoice::class, 'service_invoices'), -1);

        // A refund exceeding what was counted does not make spend negative.
        return $spend->map(fn (float $value) => max(0.0, $value));
    }

    /**
     * Total of paid invoices per customer, VAT included.
     *
     * Excluding agent invoices differs between the two types: a product invoice carries its agent
     * in a column, a service invoice on a pivot table that may hold several.
     *
     * @param  class-string<ProductInvoice|ServiceInvoice>  $invoiceClass
     * @return Collection<int, float>
     */
    private function invoiceTotals(int $branchId, string $invoiceClass): Collection
    {
        return $invoiceClass::query()
            ->where('branch_id', $branchId)
            ->where('status', InvoiceStatusEnum::PAID)
            ->whereNotNull('customer_id')
            ->when(
                $invoiceClass === ServiceInvoice::class,
                fn ($q) => $q->whereDoesntHave('agents'),
                fn ($q) => $q->whereNull('agent_id'),
            )
            ->groupBy('customer_id')
            // Task 93: the delivery fee is outside cumulative spend, so it is subtracted here by
            // the same measure it was added with in `EarnLoyaltyPointsAction`. Product invoices
            // have no shipping column, so they are summed as before.
            ->selectRaw($invoiceClass === ServiceInvoice::class
                ? 'customer_id, SUM(total_amount - COALESCE(shipping_fee, 0)) as total'
                : 'customer_id, SUM(total_amount) as total')
            ->pluck('total', 'customer_id');
    }

    /**
     * What was refunded from the branch's paid invoices, attributed to their customers. A refund
     * does not change the invoice status, so the "paid" filter does not drop it and it must be
     * subtracted explicitly — under the same condition the invoices were summed with, or the refund
     * of an invoice that was never counted would be subtracted.
     *
     * @param  class-string<ProductInvoice|ServiceInvoice>  $invoiceClass
     * @return Collection<int, float>
     */
    private function refundTotals(int $branchId, string $invoiceClass, string $table): Collection
    {
        $eligible = $this->invoiceTotals($branchId, $invoiceClass)->keys();

        if ($eligible->isEmpty()) {
            return collect();
        }

        return Refund::query()
            ->join($table, "{$table}.id", '=', 'refunds.invoice_id')
            ->where('refunds.invoice_type', (new $invoiceClass)->getMorphClass())
            ->where("{$table}.branch_id", $branchId)
            ->where("{$table}.status", InvoiceStatusEnum::PAID->value)
            ->whereNull("{$table}.deleted_at")
            ->whereIn("{$table}.customer_id", $eligible)
            ->when(
                $invoiceClass === ServiceInvoice::class,
                fn ($q) => $q->whereNotExists(fn ($sub) => $sub
                    ->selectRaw(1)
                    ->from('service_invoice_agent')
                    ->whereColumn('service_invoice_agent.service_invoice_id', "{$table}.id")),
                fn ($q) => $q->whereNull("{$table}.agent_id"),
            )
            ->groupBy("{$table}.customer_id")
            // Task 93: refunded shipping never entered spend, so it does not leave it — read from
            // the accountant's decision written on the refund row, not proportionally.
            ->selectRaw($invoiceClass === ServiceInvoice::class
                ? "{$table}.customer_id as customer_id, SUM(refunds.amount - COALESCE(refunds.shipping_refunded, 0)) as total"
                : "{$table}.customer_id as customer_id, SUM(refunds.amount) as total")
            ->pluck('total', 'customer_id');
    }
}
