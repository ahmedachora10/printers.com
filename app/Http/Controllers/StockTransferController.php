<?php

namespace App\Http\Controllers;

use App\Actions\StockTransfer\CreateStockTransferAction;
use App\Actions\StockTransfer\ReceiveStockTransferAction;
use App\Actions\StockTransfer\ShipStockTransferAction;
use App\Enums\StockTransferStatusEnum;
use App\Http\Requests\StockTransfer\ReceiveStockTransferRequest;
use App\Http\Requests\StockTransfer\ShipStockTransferRequest;
use App\Http\Requests\StockTransfer\StoreStockTransferRequest;
use App\Http\Resources\StockTransfer\StockTransferResource;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductMaster;
use App\Models\StockTransfer;
use App\Notifications\StockTransferNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Transfers between branches (answers 10 December): request → approve and ship (in transit) →
 * receive. Reject/Cancel only change the status with no stock effect, so the policy guard here is
 * enough for them.
 */
class StockTransferController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', StockTransfer::class);

        $user = $request->user();
        $superAdmin = (bool) $user->roleName?->isSuperAdmin();
        $fromBranch = $request->integer('from_branch') ?: null;

        $transfers = StockTransfer::query()
            ->visibleTo($user)
            // Task 267: "pending" = requested or in transit, and `master` = the transfers of one
            // particular item (from the balance cell).
            ->when($request->filled('status'), fn ($q) => $request->input('status') === 'open'
                ? $q->whereIn('status', [StockTransferStatusEnum::REQUESTED, StockTransferStatusEnum::IN_TRANSIT])
                : $q->where('status', $request->input('status')))
            ->when($request->filled('master'), fn ($q) => $q->whereHas('lines', fn ($q) => $q->where('product_master_id', $request->integer('master'))))
            ->when($superAdmin && $request->filled('branch'), fn ($q) => $q->where(fn ($q) => $q
                ->where('from_branch_id', $request->integer('branch'))->orWhere('to_branch_id', $request->integer('branch'))))
            ->with(['fromBranch:id,name', 'toBranch:id,name', 'requestedBy:id,name', 'shippedBy:id,name', 'rejectedBy:id,name', 'receivedBy:id,name', 'lines.master:id,name,sku', 'lines.fromProduct:id,current_stock'])
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('inventory/stock-transfers/index', [
            'transfers' => StockTransferResource::collection($transfers),
            // Task 309: the requester picks from the branches linked to theirs; the super admin
            // filters by any.
            'branches' => ($superAdmin ? Branch::query() : $user->workBranch()?->linkedBranches())
                ?->active()->orderBy('name')->get(['branches.id', 'name']) ?? [],
            'myBranchId' => $superAdmin ? null : $user->branchId,
            'canCreate' => Gate::allows('create', StockTransfer::class),
            'statuses' => collect(StockTransferStatusEnum::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()])
                ->prepend(['value' => 'open', 'label' => 'المعلّقة']),
            'masterName' => $request->filled('master') ? ProductMaster::query()->whereKey($request->integer('master'))->value('name') : null,
            // The sending branch's items and availability — loaded when the requester picks it, and
            // only those linked to the requester's branch (Task 302).
            'sourceProducts' => Inertia::optional(fn () => ! $user->workBranch()?->linkedBranches()->whereKey($fromBranch)->exists() ? [] : Product::query()
                ->where('branch_id', $fromBranch)
                ->where('is_active', true)
                ->whereIn('product_master_id', Product::query()->where('branch_id', $user->branchId)->select('product_master_id'))
                ->orderBy('name')
                ->get(['id', 'name', 'sku', 'current_stock', 'product_master_id'])
                ->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'masterId' => $p->product_master_id, 'available' => (float) $p->current_stock])),
            // `request_master` (Task 267): opens "request transfer" with an item preselected.
            'filters' => $request->only(['status', 'branch', 'master', 'request_master']),
        ]);
    }

    public function store(StoreStockTransferRequest $request, CreateStockTransferAction $action): RedirectResponse
    {
        Gate::authorize('create', StockTransfer::class);

        $user = $request->user();
        $transfer = $action->handle([...$request->validated(), 'to_branch_id' => (int) $user->branchId], $user->id);

        StockTransferNotification::toBranch($transfer->from_branch_id, 'طلب نقل جديد', "طلب {$user->name} النقل {$transfer->transfer_number} من فرعكم.");

        return back()->with('success', 'تم إرسال طلب النقل');
    }

    public function ship(ShipStockTransferRequest $request, StockTransfer $stockTransfer, ShipStockTransferAction $action): RedirectResponse
    {
        Gate::authorize('ship', $stockTransfer);

        $action->handle($stockTransfer, $request->shippedById(), $request->user()->id);

        StockTransferNotification::toBranch($stockTransfer->to_branch_id, 'نقل في الطريق إليكم', "سُلِّم النقل {$stockTransfer->transfer_number} — اعتمدوا استلامه عند وصوله.");

        return back()->with('success', 'تم التسليم — الأصناف قيد النقل');
    }

    public function reject(Request $request, StockTransfer $stockTransfer): RedirectResponse
    {
        Gate::authorize('ship', $stockTransfer);

        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];
        $stockTransfer->update([
            'status' => StockTransferStatusEnum::REJECTED,
            'rejection_reason' => $reason,
            'rejected_by' => $request->user()->id,
            'rejected_at' => now(),
        ]);

        StockTransferNotification::toBranch($stockTransfer->to_branch_id, 'رُفض طلب نقل', "رُفض النقل {$stockTransfer->transfer_number}: {$reason}");

        return back()->with('success', 'تم رفض الطلب');
    }

    public function receive(ReceiveStockTransferRequest $request, StockTransfer $stockTransfer, ReceiveStockTransferAction $action): RedirectResponse
    {
        Gate::authorize('receive', $stockTransfer);

        $action->handle($stockTransfer, $request->receivedById(), $request->user()->id);

        StockTransferNotification::toBranch($stockTransfer->from_branch_id, 'اكتمل نقل', "اعتُمد استلام النقل {$stockTransfer->transfer_number}.");

        return back()->with('success', 'تم اعتماد الاستلام وإضافة الكميات للمخزون');
    }

    public function cancel(StockTransfer $stockTransfer): RedirectResponse
    {
        Gate::authorize('cancel', $stockTransfer);

        $stockTransfer->update(['status' => StockTransferStatusEnum::CANCELLED, 'cancelled_at' => now()]);

        return back()->with('success', 'تم إلغاء الطلب');
    }
}
