<?php

namespace App\Actions\Loyalty;

use App\Enums\LoyaltyTransactionTypeEnum;
use App\Models\CustomerBranch;
use App\Models\LoyaltyConfig;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * Points expiry by customer inactivity: if the branch's period (expiry_months) passes without any
 * customer activity, their whole balance is zeroed with a single "expired" row.
 *
 * Inactivity is measured from the last sign of life: the last loyalty movement (earning, redemption
 * or adjustment), or the last invoice — service or product, in any status, since a due invoice is a
 * purchase even if not settled yet — or else the customer's creation date. Any new purchase resets
 * the clock and saves the whole balance, so the period is read per customer, not per batch of
 * points.
 *
 * Branches with no period (NULL) — the default — never expire points. Points reserved on an invoice
 * not approved yet are excluded from expiry, since that discount was already given on the invoice
 * and awaits approval to hit the balance.
 */
class ExpireLoyaltyPointsAction
{
    public function __construct(
        private readonly ResolveAvailablePointsAction $availablePoints,
    ) {}

    /**
     * @param  int|null  $branchId  A specific branch, or all branches when null
     * @param  CarbonInterface|null  $asOf  The moment of measurement, now by default
     * @return int Number of customers whose balances were zeroed
     */
    public function handle(?int $branchId = null, ?CarbonInterface $asOf = null): int
    {
        $asOf ??= Date::now();

        $configs = LoyaltyConfig::query()
            ->where('is_active', true)
            ->whereNotNull('expiry_months')
            ->where('expiry_months', '>', 0)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get();

        $expired = 0;

        foreach ($configs as $config) {
            $expired += $this->expireForBranch($config, $asOf);
        }

        return $expired;
    }

    private function expireForBranch(LoyaltyConfig $config, CarbonInterface $asOf): int
    {
        $cutoff = $asOf->copy()->subMonths((int) $config->expiry_months);

        // Inactivity is per branch: the customer's last loyalty movement or invoice in this branch.
        $accounts = CustomerBranch::query()
            ->where('branch_id', $config->branch_id)
            ->where('points_balance', '>', 0)
            ->select('customer_branch.*');

        foreach (['loyalty_transactions' => 'last_loyalty_at', 'product_invoices' => 'last_product_invoice_at', 'service_invoices' => 'last_service_invoice_at'] as $table => $alias) {
            $accounts->selectSub(DB::table($table)->selectRaw('max(created_at)')
                ->whereColumn("{$table}.customer_id", 'customer_branch.customer_id')
                ->whereColumn("{$table}.branch_id", 'customer_branch.branch_id'), $alias);
        }

        $expired = 0;

        foreach ($accounts->get() as $account) {
            if ($this->lastActivityAt($account)->greaterThan($cutoff)) {
                continue;
            }

            if ($this->expire($account)) {
                $expired++;
            }
        }

        return $expired;
    }

    /**
     * The last sign of life on the account; the earliest it can be is the date it was linked to the
     * branch.
     */
    private function lastActivityAt(CustomerBranch $account): CarbonInterface
    {
        $candidates = array_filter([
            $account->last_loyalty_at,
            $account->last_product_invoice_at,
            $account->last_service_invoice_at,
            $account->created_at,
        ]);

        $timestamps = array_map(fn ($value) => Date::parse($value), $candidates);

        return collect($timestamps)->max() ?? Date::now();
    }

    /** @return bool Whether any points actually expired */
    private function expire(CustomerBranch $account): bool
    {
        return DB::transaction(function () use ($account) {
            $locked = CustomerBranch::lockFor($account->customer_id, $account->branch_id);
            $balance = (int) $locked?->points_balance;

            // The customer may have made a purchase between the read and the lock, so the reason to
            // expire is gone.
            if ($balance <= 0) {
                return false;
            }

            // Points reserved on an invoice awaiting approval do not expire: their discount is owed
            // on the invoice and already came off its total, so expiring them would block its
            // approval.
            $reserved = $this->availablePoints->reserved($locked->customer_id, $locked->branch_id);
            $expirable = $balance - $reserved;

            if ($expirable <= 0) {
                return false;
            }

            $locked->update(['points_balance' => $reserved]);

            $locked->record([
                'type' => LoyaltyTransactionTypeEnum::Expire,
                'points' => -$expirable,
                'notes' => 'انتهاء صلاحية النقاط لخمول الحساب',
            ]);

            return true;
        });
    }
}
