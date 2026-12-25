<?php

namespace App\Http\Controllers;

use App\Actions\Deduction\CreateDeductionAction;
use App\Actions\Deduction\DeleteDeductionAction;
use App\Http\Requests\Deduction\StoreDeductionReasonRequest;
use App\Http\Requests\Deduction\StoreEmployeeDeductionRequest;
use App\Http\Requests\Deduction\UpdateEmployeeDeductionRequest;
use App\Models\DeductionReason;
use App\Models\EmployeeDeduction;
use App\Models\User;
use App\Notifications\DeductionRecordedNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Task 74: the employee deductions record, shown under the incentives and bonuses item.
 *
 * Reading lives in `IncentiveController::index` with the plans (one screen with two tabs), so only
 * writing is here. `destroy` is a soft delete cancelling a deduction recorded by mistake, and
 * `update` (Task 126) corrects an amount, reason or date — without moving the deduction to another
 * employee.
 */
class EmployeeDeductionController extends Controller
{
    public function store(StoreEmployeeDeductionRequest $request, CreateDeductionAction $action): RedirectResponse
    {
        Gate::authorize('create', EmployeeDeduction::class);

        $data = $request->validated();
        $employee = User::query()->findOrFail((int) $data['user_id']);

        Gate::authorize('applyTo', [EmployeeDeduction::class, $employee]);

        $branchId = $employee->getAttributes()['branch_id'] ?? null;

        abort_if($branchId === null, 422, 'الموظف غير مرتبط بفرع.');

        $deduction = $action->handle([...$data, 'branch_id' => (int) $branchId]);

        $employee->notify(new DeductionRecordedNotification($deduction));

        return back(fallback: route('incentives.index'))->with('success', 'تم تسجيل الحسم بنجاح');
    }

    /**
     * Task 253: a new deduction reason from the deduction dialog itself — the
     * role:branch-admin|super-admin group limits it to management, and the dialog selects it on
     * return.
     */
    public function storeReason(StoreDeductionReasonRequest $request): RedirectResponse
    {
        Gate::authorize('create', EmployeeDeduction::class);

        DeductionReason::create($request->validated());

        return back(fallback: route('incentives.index'));
    }

    /**
     * Task 126 — correcting the entry. The employee it was deducted from is left out of the request
     * on purpose.
     *
     * No Action: a single row is updated and `LogsActivity` writes its log — so no transaction
     * around one statement, and no layer passing `$data` through and back.
     */
    public function update(UpdateEmployeeDeductionRequest $request, EmployeeDeduction $employeeDeduction): RedirectResponse
    {
        Gate::authorize('update', $employeeDeduction);

        $employeeDeduction->update($request->validated());

        return back(fallback: route('incentives.index'))->with('success', 'تم تعديل الحسم بنجاح');
    }

    public function destroy(EmployeeDeduction $employeeDeduction, DeleteDeductionAction $action): RedirectResponse
    {
        Gate::authorize('delete', $employeeDeduction);

        $action->handle($employeeDeduction);

        return back(fallback: route('incentives.index'))->with('success', 'تم حذف الحسم بنجاح');
    }
}
