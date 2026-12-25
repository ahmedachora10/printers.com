<?php

namespace App\Http\Controllers;

use App\Models\BranchService;
use App\Models\UserFavoriteService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

class FavoriteServiceController extends Controller
{
    /**
     * Task 76: toggles an employee's favourite on a service, raising it to the top of the POS list.
     *
     * The favourite belongs to **the current user only** — `user_id` is never passed from the
     * client — and the service must be in their branch: a super admin has no branch and is limited
     * to the branches they can open, and a branch manager and employee to their own.
     */
    public function toggle(BranchService $branchService): RedirectResponse
    {
        $user = Auth::user();

        abort_unless(
            $user->roleName?->isSuperAdmin() || (int) $branchService->branch_id === $user->branchId,
            403,
            'This service belongs to another branch.',
        );

        $existing = UserFavoriteService::query()
            ->where('user_id', $user->id)
            ->where('branch_service_id', $branchService->id)
            ->first();

        // A toggle, not an addition: the second press deletes the row instead of repeating it.
        $existing
            ? $existing->delete()
            : UserFavoriteService::create(['user_id' => $user->id, 'branch_service_id' => $branchService->id]);

        return back(fallback: route('pos.service.create'));
    }

    /**
     * Task 118: toggles the employee's default service in the quick invoice — pressing the default
     * itself unsets it. The same guard: a service in their branch, for them alone.
     */
    public function toggleQuickDefault(BranchService $branchService): RedirectResponse
    {
        $user = Auth::user();

        abort_unless((int) $branchService->branch_id === $user->branchId, 403, 'This service belongs to another branch.');

        $user->forceFill([
            'quick_service_id' => (int) $user->quick_service_id === $branchService->id ? null : $branchService->id,
        ])->save();

        return back(fallback: route('pos.service.quick'));
    }
}
