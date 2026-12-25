<?php

namespace App\Http\Controllers;

use App\Http\Requests\Report\StoreSettlementFileRequest;
use App\Models\AccountReconciliation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Task 122 — uploading the network balance file from the sales report, and downloading it.
 *
 * The audience is the report's (the route group: branch manager, accountant, super admin), and
 * anyone but a super admin is pinned to their branch — the same rule as ResolveReportScope. The
 * file's content is not read: storage and display only, with automatic reading a task of its own
 * once the format is known.
 */
class SettlementFileController extends Controller
{
    public function store(StoreSettlementFileRequest $request): RedirectResponse
    {
        $user = $request->user();
        $branchId = $user->roleName->isSuperAdmin() ? $request->integer('branch') : $user->branchId;
        abort_unless($branchId, 422, 'اختر فرعاً واحداً');

        DB::transaction(function () use ($request, $user, $branchId) {
            // withTrashed: the unique constraint does not see soft deletes.
            $reconciliation = AccountReconciliation::withTrashed()->firstOrCreate(
                ['branch_id' => $branchId, 'date' => $request->date('date')->toDateString()],
                ['created_by' => $user->id],
            );
            $reconciliation->restore();
            $reconciliation->addMediaFromRequest('file')->toMediaCollection(AccountReconciliation::SETTLEMENT_FILE);
        });

        return back()->with('success', 'تم رفع ملف موازنة الشبكة');
    }

    public function show(Request $request, AccountReconciliation $reconciliation): Response
    {
        $user = $request->user();
        abort_unless($user->roleName->isSuperAdmin() || $user->branchId === $reconciliation->branch_id, 403);

        $media = $reconciliation->settlementFile();
        abort_if($media === null, 404);

        return $media->toInlineResponse($request);
    }
}
