<?php

namespace App\Actions\Loyalty;

use App\Enums\InvoiceStatusEnum;
use App\Models\Customer;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
use Illuminate\Support\Facades\DB;

/**
 * The balance a customer can actually redeem = their recorded balance minus what is reserved from
 * it.
 *
 * Points are deducted on invoice approval, not creation, so an unapproved invoice (due or partially
 * paid) carries **reserved** points: their value is already off the invoice total, but the
 * customer's balance has not been touched. Reserving them is what prevents redeeming the same
 * points twice on two invoices awaiting approval.
 *
 * The reservation is derived from the invoices themselves, so there is no second counter that could
 * drift from the truth: every unapproved invoice with points_redeemed and no points_redeemed_at
 * stamp. Older invoices — whose points were deducted at creation — are all stamped, so they are not
 * reserved again on top of a deduction that already happened.
 */
class ResolveAvailablePointsAction
{
    /**
     * The balance available for redemption, excluding one invoice's own reservation — an invoice
     * being edited is credited with the points reserved for it, so resubmitting the same number is
     * not refused.
     */
    public function handle(Customer $customer, int $branchId, ProductInvoice|ServiceInvoice|null $excluding = null): int
    {
        $balance = (int) $customer->accountFor($branchId)?->points_balance;

        return max(0, $balance - $this->reserved((int) $customer->id, $branchId, $excluding));
    }

    /**
     * Total points reserved on the customer's unapproved invoices in the branch, both types
     * together.
     */
    public function reserved(int $customerId, int $branchId, ProductInvoice|ServiceInvoice|null $excluding = null): int
    {
        return $this->reservedFor([$customerId], $branchId, $excluding)[$customerId] ?? 0;
    }

    /**
     * Reservations for several customers at once — two queries rather than two per customer, as the
     * POS search list needs.
     *
     * @param  list<int>  $customerIds
     * @return array<int, int>
     */
    public function reservedFor(array $customerIds, int $branchId, ProductInvoice|ServiceInvoice|null $excluding = null): array
    {
        $customerIds = array_values(array_unique(array_filter($customerIds)));

        if ($customerIds === []) {
            return [];
        }

        $totals = [];

        foreach ([ServiceInvoice::class, ProductInvoice::class] as $model) {
            /** @var ProductInvoice|ServiceInvoice $instance */
            $instance = new $model;

            $rows = DB::table($instance->getTable())
                ->selectRaw('customer_id, SUM(points_redeemed) as total')
                ->whereIn('customer_id', $customerIds)
                // Points are per branch, so their reservation is too.
                ->where('branch_id', $branchId)
                ->whereNull('deleted_at')
                ->whereNull('points_redeemed_at')
                ->where('points_redeemed', '>', 0)
                ->whereIn('status', [InvoiceStatusEnum::DUE->value, InvoiceStatusEnum::PARTIALLY_PAID->value])
                ->when(
                    $excluding !== null && $excluding->exists && $excluding::class === $model,
                    fn ($q) => $q->where('id', '!=', $excluding->getKey()),
                )
                ->groupBy('customer_id')
                ->pluck('total', 'customer_id');

            foreach ($rows as $customerId => $total) {
                $totals[(int) $customerId] = ($totals[(int) $customerId] ?? 0) + (int) $total;
            }
        }

        return $totals;
    }
}
