<?php

namespace App\Actions\Customer;

use App\Actions\Loyalty\ResolveAvailablePointsAction;
use App\Models\Customer;
use App\Models\LoyaltyConfig;
use Illuminate\Support\Collection;

class SearchPosCustomersAction
{
    public function __construct(
        private readonly ResolveAvailablePointsAction $availablePoints,
    ) {}

    /**
     * Branch-scoped customer lookup for the POS pickers, capped so a large customer
     * base never ships wholesale to the browser. Rows are shaped with loyalty
     * eligibility via Customer::toPosArray().
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function handle(?int $branchId, string $term, int $limit = 30): Collection
    {
        $loyalty = $branchId ? LoyaltyConfig::forBranch($branchId) : null;
        $loyaltyActive = (bool) ($loyalty?->is_active);

        $term = trim($term);

        // Task 93: the address book travels with the card — one load for the whole list, not a
        // query per customer, so picking an address in the POS needs no second round trip.
        $with = ['addresses', 'accounts' => fn ($q) => $q->where('branch_id', $branchId)];

        $customers = Customer::query()
            ->whereHas('accounts', fn ($q) => $q->where('branch_id', $branchId)->where('is_active', true))
            ->when($term !== '', fn ($q) => $q->matching($term))
            ->orderBy('full_name')
            ->limit($limit)
            ->with($with)
            ->get(['id', 'full_name', 'phone', 'tax_number', 'customer_type']);

        // A complete phone number of a customer not yet in this branch: their identity is shown
        // (linked=false) and fills the walk-in customer fields; saving the invoice links them —
        // merely searching does not.
        $phone = Customer::phoneFromTerm($term);

        if ($customers->isEmpty() && $branchId && $phone !== null) {
            $customers = Customer::query()->where('phone', $phone)
                ->whereDoesntHave('accounts', fn ($q) => $q->where('branch_id', $branchId))
                ->with($with)->get();
        }

        // Reserved points for all listed customers in two queries, not two queries per customer.
        $reserved = $branchId ? $this->availablePoints->reservedFor($customers->pluck('id')->all(), $branchId) : [];

        return $customers->map(
            fn (Customer $customer) => $customer->toPosArray($branchId, $loyalty, $loyaltyActive, $reserved[$customer->id] ?? 0),
        );
    }
}
