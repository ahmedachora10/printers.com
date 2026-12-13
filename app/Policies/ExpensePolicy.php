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

    /** تاسك 112: المرفق يُفتح بهذه الصلاحية، فلا يصل مستخدمُ فرعٍ آخر إلى مستند فرعٍ غيره. */
    public function view(User $user, Expense $expense): bool
    {
        return $this->viewAny($user)
            && ($user->roleName->isSuperAdmin() || $user->branchId === $expense->branch_id);
    }

    /**
     * تاسك 254: المرفق لمن يرى المصروف، وللموظف صاحب فاتورةٍ مربوطة به — قراءةً
     * فقط، فلا يفتح له هذا شيئاً من مسارات التعديل.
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
     * تاسك 113 — المحاسب يعدّل ويحذف قبل الاعتماد وحده؛ مدير الفرع والسوبر أدمن
     * دائماً (والتعديل مسجَّلٌ في activity_log). وكلاهما في فرع المصروف.
     */
    public function update(User $user, Expense $expense): bool
    {
        // تاسك 198: مصروف تسوية التوصيل يعدّله مدير الفرع والسوبر أدمن وحدهما — المحاسب يعرض فقط.
        if ($expense->delivery_provider_id !== null) {
            return $this->approveAny($user) && $this->view($user, $expense);
        }

        return $this->view($user, $expense)
            && ($user->roleName->isSuperAdmin() || $user->roleName->isBranchAdmin() || ! $expense->isApproved());
    }

    /** تسوية التوصيل لا تُحذف من هنا: تُلغى بسببٍ مسجَّل عبر shipping.settlements.destroy (تاسك 111). */
    public function delete(User $user, Expense $expense): bool
    {
        return $expense->delivery_provider_id === null && $this->update($user, $expense);
    }

    /** تاسك 113 — الاعتماد لمدير الفرع (فرعه) والسوبر أدمن. */
    public function approve(User $user, Expense $expense): bool
    {
        return $this->approveAny($user) && $this->view($user, $expense) && ! $expense->isApproved() && ! $expense->isPendingRequest();
    }

    /** تاسك 157 — الموظف يطلب مصروفاً على فاتورته وحدها. */
    public function request(User $user, ServiceInvoice $invoice): bool
    {
        return $user->roleName->isEmployee()
            && $invoice->user_id === $user->id
            && $invoice->branch_id === $user->branchId;
    }

    /** تاسك 157 — قبول الطلب أو رفضه: محاسب الفرع ومديره والسوبر أدمن. */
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
