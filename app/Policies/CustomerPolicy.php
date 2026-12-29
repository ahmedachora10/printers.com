<?php

namespace App\Policies;

use App\Enums\CustomerTypeEnum;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Permissions on the customer registry.
 *
 * The accountant is **outside** this registry by the client's decision (Task 40): managing customer
 * data is the branch manager's alone. What remains for the accountant is what the product POS needs
 * — searching for a customer and linking them to a due invoice — which goes through the POS routes
 * rather than these permissions, and the customer's name shown on the invoice itself, since the
 * accountant collects from them.
 */
class CustomerPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin()
            || $user->roleName->isEmployee();
    }

    public function view(User $user, Customer $customer): bool
    {
        if ($user->roleName->isSuperAdmin()) {
            return true;
        }

        return $this->inBranch($user, $customer);
    }

    /**
     * The customer balances screen — a collection need, not a management one: the accountant reads
     * it as they sell on credit in the product POS and chase what customers owe, even though the
     * customer registry itself is outside their scope (Task 40).
     */
    public function viewOutstanding(User $user): bool
    {
        return $this->viewAny($user) || $user->roleName->isAccountant();
    }

    public function create(User $user): bool
    {
        return $user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin()
            || $user->roleName->isEmployee();
    }

    /**
     * Registering a new customer **from the invoice** — not from the customer registry. The
     * accountant does it while reviewing an invoice without a customer or selling on credit in the
     * POS; the ban is on the screen and the export, not on completing a sale at hand.
     */
    public function createFromInvoice(User $user): bool
    {
        return $this->create($user) || $user->roleName->isAccountant();
    }

    /** An employee edits individuals only: a corporate customer is the branch manager's (client decision, 29 December). */
    public function update(User $user, Customer $customer): bool
    {
        if ($user->roleName->isSuperAdmin()) {
            return true;
        }

        return $this->inBranch($user, $customer)
            && ($user->roleName->isBranchAdmin()
                || ($user->roleName->isEmployee() && $customer->customer_type !== CustomerTypeEnum::Corporate));
    }

    /**
     * Correcting a customer from an invoice screen. On top of the roles that may
     * edit customers outright, the employee raising the invoice may fix a plain
     * individual walk-in record, and the accountant may fix the same from the
     * invoice he is settling — he is barred from the customer *screen*, not from
     * correcting a name on a bill he has to collect. A corporate customer or one
     * owned by an agent carries billing arrangements beyond the counter, so it
     * stays with the branch admin.
     */
    public function updateFromInvoice(User $user, Customer $customer): bool
    {
        if ($this->update($user, $customer)) {
            return true;
        }

        return ($user->roleName->isEmployee() || $user->roleName->isAccountant())
            && $this->inBranch($user, $customer)
            && $customer->customer_type === CustomerTypeEnum::Individual
            && $customer->accountFor($user->branchId)?->agent_id === null;
    }

    /**
     * Editing the loyalty tier by hand. The engine upgrades and never downgrades, so a downgrade —
     * and correcting a wrong cumulative spend with it — is only possible from here. Since it
     * touches money the customer is entitled to (the tier discount), it is for the branch manager
     * and above, not the employee.
     */
    public function overrideTier(User $user, Customer $customer): bool
    {
        if ($user->roleName->isSuperAdmin()) {
            return true;
        }

        return $this->inBranch($user, $customer)
            && $user->roleName->isBranchAdmin();
    }

    public function delete(User $user, Customer $customer): bool
    {
        if ($user->roleName->isSuperAdmin()) {
            return true;
        }

        return $this->inBranch($user, $customer)
            && $user->roleName->isBranchAdmin();
    }

    public function merge(User $user, Customer $customer): bool
    {
        if ($user->roleName->isSuperAdmin()) {
            return true;
        }

        return $this->inBranch($user, $customer)
            && $user->roleName->isBranchAdmin();
    }

    /** The customer is one of the user's branch's customers (has an account in it). */
    private function inBranch(User $user, Customer $customer): bool
    {
        return $user->branchId !== null && $customer->accountFor($user->branchId) !== null;
    }

    public function restore(User $user, Customer $customer): bool
    {
        return $user->roleName->isSuperAdmin();
    }

    public function forceDelete(User $user, Customer $customer): bool
    {
        return $user->roleName->isSuperAdmin();
    }
}
