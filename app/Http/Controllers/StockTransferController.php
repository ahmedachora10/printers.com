<?php

namespace App\Http\Controllers;

use App\Actions\StockTransfer\CreateStockTransferAction;
use App\Actions\StockTransfer\ReceiveStockTransferAction;
use App\Actions\StockTransfer\ShipStockTransferAction;
use App\Enums\Roles;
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
use App\Support\BranchNotifiables;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Inertia\Response;

/**
 * النقل بين الفروع (أجوبة 10 ديسمبر): طلب ← اعتماد وتسليم (قيد النقل) ← استلام.
 * Reject/Cancel تغيير حالةٍ وحده بلا مخزون، فيكفيهما حارس السياسة هنا.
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
            // تاسك 267: «المعلّقة» = مطلوبة أو قيد النقل، و`master` = نقولات صنفٍ بعينه (من خلية الرصيد).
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
            'branches' => Branch::query()->active()->orderBy('name')->get(['id', 'name']),
            'myBranchId' => $superAdmin ? null : $user->branchId,
            'canCreate' => Gate::allows('create', StockTransfer::class),
            'statuses' => collect(StockTransferStatusEnum::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()])
                ->prepend(['value' => 'open', 'label' => 'المعلّقة']),
            'masterName' => $request->filled('master') ? ProductMaster::query()->whereKey($request->integer('master'))->value('name') : null,
            // أصناف الفرع المرسل ومتوفرها — تُحمَّل حين يختاره الطالب.
            'sourceProducts' => Inertia::optional(fn () => $fromBranch === null ? [] : Product::query()
                ->where('branch_id', $fromBranch)
                ->where('is_active', true)
                ->whereNotNull('product_master_id')
                ->orderBy('name')
                ->get(['id', 'name', 'sku', 'current_stock', 'product_master_id'])
                ->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'masterId' => $p->product_master_id, 'available' => (float) $p->current_stock])),
            // `request_master` (تاسك 267): يفتح «طلب نقل» بصنفٍ مختار مسبقاً.
            'filters' => $request->only(['status', 'branch', 'master', 'request_master']),
        ]);
    }

    public function store(StoreStockTransferRequest $request, CreateStockTransferAction $action): RedirectResponse
    {
        Gate::authorize('create', StockTransfer::class);

        $user = $request->user();
        $transfer = $action->handle([...$request->validated(), 'to_branch_id' => (int) $user->branchId], $user->id);

        $this->notify($transfer->from_branch_id, 'طلب نقل جديد', "طلب {$user->name} النقل {$transfer->transfer_number} من فرعكم.");

        return back()->with('success', 'تم إرسال طلب النقل');
    }

    public function ship(ShipStockTransferRequest $request, StockTransfer $stockTransfer, ShipStockTransferAction $action): RedirectResponse
    {
        Gate::authorize('ship', $stockTransfer);

        $action->handle($stockTransfer, $request->shippedById(), $request->user()->id);

        $this->notify($stockTransfer->to_branch_id, 'نقل في الطريق إليكم', "سُلِّم النقل {$stockTransfer->transfer_number} — اعتمدوا استلامه عند وصوله.");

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

        $this->notify($stockTransfer->to_branch_id, 'رُفض طلب نقل', "رُفض النقل {$stockTransfer->transfer_number}: {$reason}");

        return back()->with('success', 'تم رفض الطلب');
    }

    public function receive(ReceiveStockTransferRequest $request, StockTransfer $stockTransfer, ReceiveStockTransferAction $action): RedirectResponse
    {
        Gate::authorize('receive', $stockTransfer);

        $action->handle($stockTransfer, $request->receivedById(), $request->user()->id);

        $this->notify($stockTransfer->from_branch_id, 'اكتمل نقل', "اعتُمد استلام النقل {$stockTransfer->transfer_number}.");

        return back()->with('success', 'تم اعتماد الاستلام وإضافة الكميات للمخزون');
    }

    public function cancel(StockTransfer $stockTransfer): RedirectResponse
    {
        Gate::authorize('cancel', $stockTransfer);

        $stockTransfer->update(['status' => StockTransferStatusEnum::CANCELLED, 'cancelled_at' => now()]);

        return back()->with('success', 'تم إلغاء الطلب');
    }

    private function notify(int $branchId, string $title, string $body): void
    {
        Notification::send(
            BranchNotifiables::forBranch($branchId, [Roles::BRANCH_ADMIN->value, Roles::ACCOUNTANT->value]),
            new StockTransferNotification($title, $body),
        );
    }
}
