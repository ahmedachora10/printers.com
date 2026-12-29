<?php

namespace App\Http\Controllers;

use App\Actions\Refund\CreateRefundAction;
use App\Actions\Refund\ReviseRefundAction;
use App\Enums\InvoiceStatusEnum;
use App\Enums\InvoiceTypeEnum;
use App\Enums\StockMovementTypeEnum;
use App\Http\Requests\Refund\ReviseRefundRequest;
use App\Http\Requests\Refund\StoreRefundRequest;
use App\Http\Resources\Refund\RefundResource;
use App\Models\ProductInvoice;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\StockMovement;
use App\Notifications\RefundProcessedNotification;
use App\Support\BranchNotifiables;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class RefundController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Refund::class);

        $branchId = Auth::user()->roleName->isSuperAdmin() ? null : Auth::user()->branchId;

        $refunds = Refund::query()
            ->with(['invoice', 'user:id,name', 'paymentMethod:id,name', 'media'])
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('source_type'), fn ($q) => $q->where('source_type', $request->input('source_type')))
            ->when($request->filled('date_from'), fn ($q) => $q->whereDate('created_at', '>=', $request->input('date_from')))
            ->when($request->filled('date_to'), fn ($q) => $q->whereDate('created_at', '<=', $request->input('date_to')))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('refunds/index', [
            'items' => RefundResource::collection($refunds),
            'sourceTypes' => array_map(
                fn (InvoiceTypeEnum $t) => ['value' => $t->value, 'label' => $t->label()],
                InvoiceTypeEnum::cases(),
            ),
            'filters' => $request->only(['source_type', 'date_from', 'date_to']),
        ]);
    }

    public function store(StoreRefundRequest $request, CreateRefundAction $action): RedirectResponse
    {
        // The permission is checked on the targeted invoice, not the screen: the accountant may not
        // refund an approved invoice (Task 42), so they get a 403 here rather than just a hidden
        // button.
        Gate::authorize('create', [Refund::class, $this->refundTarget($request)]);

        $refund = $action->handle($request->validated(), $request->user());

        $refund->loadMissing('invoice:id,invoice_number');

        Notification::send(
            BranchNotifiables::forBranch($refund->branch_id, ['branch-admin']),
            new RefundProcessedNotification($refund, $refund->invoice?->invoice_number),
        );

        return back(fallback: route('refunds.index'))->with('success', 'تم تسجيل المرتجع بنجاح');
    }

    /** Urgent: edit a refund's amount and method — for super admins and branch managers. */
    public function update(ReviseRefundRequest $request, Refund $refund, ReviseRefundAction $action): RedirectResponse
    {
        Gate::authorize('revise', $refund);

        $action->handle($refund, $request->validated(), $request->validated('reason'), $request->user());

        return back(fallback: route('refunds.index'))->with('success', 'تم تعديل المرتجع وإعادة احتساب الفاتورة.');
    }

    /** Urgent: undo a refund and put the invoice back to its previous status. */
    public function destroy(ReviseRefundRequest $request, Refund $refund, ReviseRefundAction $action): RedirectResponse
    {
        Gate::authorize('revise', $refund);

        $action->handle($refund, null, $request->validated('reason'), $request->user());

        return back(fallback: route('refunds.index'))->with('success', 'تم التراجع عن المرتجع وإعادة الفاتورة إلى حالتها السابقة.');
    }

    /** Task 213: the refund's transfer receipt — from private storage, for whoever sees the refund. */
    public function receipt(Refund $refund, Request $request): SymfonyResponse
    {
        Gate::authorize('view', $refund);

        $media = $refund->receipt($request->integer('media') ?: null);
        abort_if($media === null, 404);

        return $media->toInlineResponse($request);
    }

    /**
     * Resolve an invoice by its number for the refund form, returning a summary
     * (total, collected, already-refunded, remaining refundable) as JSON. An
     * invoice with nothing left to refund is reported as not found, with the
     * reason — so the form never offers an amount the action would reject.
     */
    public function lookup(Request $request): JsonResponse
    {
        Gate::authorize('create', Refund::class);

        $request->validate(['number' => ['required', 'string']]);

        $number = trim($request->string('number'));
        $branchId = Auth::user()->roleName->isSuperAdmin() ? null : Auth::user()->branchId;

        foreach (InvoiceTypeEnum::cases() as $type) {
            $invoice = $type->modelClass()::query()
                ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                ->where('invoice_number', $number)
                ->with('customer:id,full_name')
                ->first();

            if (! $invoice) {
                continue;
            }

            if ($invoice->status === InvoiceStatusEnum::CANCELLED) {
                return response()->json(['found' => false, 'message' => 'الفاتورة ملغاة ولا يمكن إرجاعها.']);
            }

            if ($invoice->status === InvoiceStatusEnum::RETURNED) {
                return response()->json(['found' => false, 'message' => 'الفاتورة مُرتجعة بالفعل.']);
            }

            $alreadyRefunded = (float) Refund::query()
                ->where('invoice_type', $type->modelClass())
                ->where('invoice_id', $invoice->id)
                ->sum('amount');

            $total = (float) $invoice->total_amount;

            // The refundable amount is measured on what was collected, not the total — the same
            // ceiling as CreateRefundAction, so the screen does not offer an amount the server
            // would refuse.
            $collected = $invoice->paidAmount();

            if (round($collected - $alreadyRefunded, 2) <= 0) {
                return response()->json([
                    'found' => false,
                    'message' => $collected <= 0
                        ? 'لم يُحصَّل من هذه الفاتورة شيء، فلا مبلغ يُردّ.'
                        : 'تم إرجاع كامل ما حُصِّل من هذه الفاتورة.',
                ]);
            }

            $hasProducts = $type === InvoiceTypeEnum::PRODUCT
                && $invoice->lines()->whereNotNull('product_id')->exists();

            // A service invoice's materials are returnable once they were actually deducted — i.e.
            // once the invoice was approved and wrote its issue movements.
            $hasMaterials = $type === InvoiceTypeEnum::SERVICE && StockMovement::query()
                ->where('reference_type', ServiceInvoice::class)
                ->where('reference_id', $invoice->id)
                ->where('type', StockMovementTypeEnum::SALE_OUT)
                ->exists();

            $stockReversed = Refund::query()
                ->where('invoice_type', $type->modelClass())
                ->where('invoice_id', $invoice->id)
                ->where('stock_reversed', true)
                ->exists();

            // Or its materials were already returned through the return path before any refund went
            // through.
            if ($hasMaterials && ! $stockReversed) {
                $stockReversed = StockMovement::query()
                    ->where('reference_type', ServiceInvoice::class)
                    ->where('reference_id', $invoice->id)
                    ->where('type', StockMovementTypeEnum::RETURN_IN)
                    ->exists();
            }

            return response()->json([
                'found' => true,
                'invoice' => [
                    'id' => $invoice->id,
                    'number' => $invoice->invoice_number,
                    'type' => $type->value,
                    'typeLabel' => $type->label($invoice instanceof ServiceInvoice ? $invoice->lineMix() : null),
                    'status' => $invoice->status->value,
                    'totalAmount' => $total,
                    'collectedAmount' => round($collected, 2),
                    'alreadyRefunded' => round($alreadyRefunded, 2),
                    'refundable' => round($collected - $alreadyRefunded, 2),
                    'customerName' => $invoice->customer?->full_name,
                    'hasProducts' => $hasProducts,
                    'hasMaterials' => $hasMaterials,
                    'stockReversed' => $stockReversed,
                    // Task 131: the invoice branch's methods, to choose how the amount is refunded.
                    'paymentMethods' => $invoice->branch?->enabledPaymentMethods()
                        ->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'requiresAttachment' => (bool) $m->requires_attachment]) ?? [],
                ],
            ]);
        }

        return response()->json(['found' => false, 'message' => 'لم يتم العثور على فاتورة بهذا الرقم.']);
    }

    /**
     * The invoice being refunded, so the permission is checked against its status. Returns null if
     * not found — the Action's validation rules then take care of refusing.
     */
    private function refundTarget(StoreRefundRequest $request): ProductInvoice|ServiceInvoice|null
    {
        $type = InvoiceTypeEnum::tryFrom((string) $request->validated('source_type'));

        return $type?->modelClass()::find($request->validated('invoice_id'));
    }
}
