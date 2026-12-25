<?php

namespace App\Policies;

use App\Models\Expense;
use App\Models\ServiceInvoice;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class ExpensePolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin()
            || $user->roleName->isBranchAdmin()
            || $user->roleName->isAccountant();
    }

    /**
     * Task 112: the attachment is opened with this permission, so another branch's user cannot
     * reach a document of a branch that is not theirs.
     */
    public function view(User $user, Expense $expense): bool
    {
        return $this->viewAny($user)
            && ($user->roleName->isSuperAdmin() || $user->branchId === $expense->branch_id);
    }

    /**
     * Task 254: the attachment is for whoever sees the expense, and for the employee owning an
     * invoice linked to it — reading only, so this opens none of the edit routes to them.
     */
    public function viewAttachment(User $user, Expense $expense): bool
    {
        return $this->view($user, $expense)
            || ($user->roleName?->isEmployee()
                && $user->branchId === $expense->branch_id
                && $expense->invoices()->where('service_invoices.user_id', $user->id)->exists());
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Task 113 — the accountant edits and deletes before approval only; the branch manager and
     * super admin always (and the edit is logged in activity_log). All of them within the expense's
     * branch.
     */
    public function update(User $user, Expense $expense): bool
    {
        // Task 198: a delivery settlement expense is edited by the branch manager and super admin
        // alone — the accountant only views it.
        if ($expense->delivery_provider_id !== null) {
            return $this->approveAny($user) && $this->view($user, $expense);
        }

        return $this->view($user, $expense)
            && ($user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin() || ! $expense->isApproved());
    }

    /**
     * A delivery settlement is not deleted from here: it is cancelled with a recorded reason
     * through shipping.settlements.destroy (Task 111).
     */
    public function delete(User $user, Expense $expense): bool
    {
        return $expense->delivery_provider_id === null && $this->update($user, $expense);
    }

    /** Task 113 — approval is for the branch manager (their branch) and the super admin. */
    public function approve(User $user, Expense $expense): bool
    {
        return $this->approveAny($user) && $this->view($user, $expense) && ! $expense->isApproved() && ! $expense->isPendingRequest();
    }

    /** Task 157 — the employee requests an expense on their own invoice alone. */
    public function request(User $user, ServiceInvoice $invoice): bool
    {
        return $user->roleName->isEmployee()
            && $invoice->user_id === $user->id
            && $invoice->branch_id === $user->branchId;
    }

    /**
     * Task 157 — accepting or rejecting the request: the branch's accountant and manager, and the
     * super admin.
     */
    public function accept(User $user, Expense $expense): bool
    {
        return $expense->isPendingRequest() && $this->view($user, $expense);
    }

    public function unapprove(User $user, Expense $expense): bool
    {
        return $expense->delivery_provider_id === null
            && $this->approveAny($user) && $this->view($user, $expense) && $expense->isApproved();
    }

    public function approveAny(User $user): bool
    {
        return $user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin();
    }

    public function restore(User $user, Expense $expense): bool
    {
        return $user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin();
    }

    public function forceDelete(User $user, Expense $expense): bool
    {
        return $user->roleName->isSuperAdmin();
    }
}
