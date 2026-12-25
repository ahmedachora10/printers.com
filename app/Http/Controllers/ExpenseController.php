<?php

namespace App\Http\Controllers;

use App\Actions\Expense\ApproveExpensesAction;
use App\Actions\Expense\CreateExpenseAction;
use App\Actions\Expense\DeleteExpenseAction;
use App\Actions\Expense\UnapproveExpenseAction;
use App\Actions\Expense\UpdateExpenseAction;
use App\Enums\ExpenseSourceEnum;
use App\Enums\InvoiceStatusEnum;
use App\Http\Requests\Expense\StoreExpenseRequest;
use App\Http\Requests\Expense\UpdateExpenseRequest;
use App\Http\Resources\Expense\ExpenseResource;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\DeliveryProvider;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ServiceInvoice;
use App\Notifications\ExpenseRequestNotification;
use App\Support\BranchNotifiables;
use App\Support\MediaZip;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as FileResponse;

class ExpenseController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Expense::class);

        $branchId = auth()->user()->branchId ?? null;
        [$from, $to] = $this->dateRange($request);
        $base = $this->filteredQuery($request);

        $items = (clone $base)
            ->with(['category', 'user', 'requestedBy:id,name', 'media', 'invoices:id,invoice_number', 'bankAccount', 'approvedBy:id,name', 'activities.causer:id,name'])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        // Task 157: employee requests are listed but stay out of the total until accepted.
        $periodTotal = (float) (clone $base)->where(Expense::counted())->sum('total');
        $pending = (clone $base)->whereNull('approved_at')->where(Expense::counted());

        $categories = ExpenseCategory::activeOptionsFor($branchId);

        return Inertia::render('expenses/index', [
            'items' => ExpenseResource::collection($items),
            'periodTotal' => $periodTotal,
            // Task 113: for the "approve all expenses" confirmation dialog.
            'pendingSummary' => ['count' => (clone $pending)->count(), 'total' => (float) $pending->sum('total')],
            'canApproveAll' => Gate::allows('approveAny', Expense::class),
            // Task 161: the "download attachments" button shows when there is something to download
            // under the filters.
            'attachmentsCount' => (clone $base)->whereHas('media', fn ($q) => $q->where('collection_name', Expense::ATTACHMENT))->count(),
            // Task 123: the source filter options come from the enum itself, so they are not
            // written twice.
            'sources' => array_map(
                fn (ExpenseSourceEnum $c) => ['value' => $c->value, 'label' => $c->label()],
                ExpenseSourceEnum::cases(),
            ),
            'categories' => $categories,
            // Task 187: the branch's bank accounts — for the list filter and the expense dialog.
            'bankAccounts' => BankAccount::optionsFor($branchId),
            // Task 198: the branches' active drivers — to change the driver of a settlement
            // expense, editable by the approver only.
            'deliveryProviders' => Gate::allows('approveAny', Expense::class)
                ? DeliveryProvider::query()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->where('is_active', true)->orderBy('name')->get(['id', 'name', 'branch_id'])
                    ->map(fn (DeliveryProvider $p) => ['id' => $p->id, 'name' => $p->name, 'branchId' => $p->branch_id])
                : [],
            'branches' => auth()->user()->roleName?->isSuperAdmin()
                ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                : null,
            'filters' => [
                'search' => $request->input('search'),
                'expense_category_id' => $request->input('expense_category_id'),
                'approval' => $request->input('approval'),
                'paid_from' => $request->input('paid_from'),
                'bank_account_id' => $request->input('bank_account_id'),
                // The range actually applied, not the one sent — so the "today" button lights up
                // when the screen opens without a range.
                'from' => $from,
                'to' => $to,
                'range' => $from === null && $to === null ? 'all' : null,
            ],
            'defaultDate' => Carbon::today()->toDateString(),
        ]);
    }

    /**
     * All the screen's filters in one query — read by the table and by "approve all expenses" (Task
     * 113), so the button approves nothing but what the user sees.
     *
     * @return Builder<Expense>
     */
    private function filteredQuery(Request $request): Builder
    {
        $branchId = auth()->user()->branchId ?? null;
        [$from, $to] = $this->dateRange($request);

        return Expense::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($request->filled('search'), fn ($q) => $q->where(function ($q) use ($request) {
                $q->where('supplier_name', 'like', '%'.$request->input('search').'%')
                    ->orWhere('receipt_reference', 'like', '%'.$request->input('search').'%');
            }))
            ->when($request->filled('expense_category_id'), fn ($q) => $q->where('expense_category_id', (int) $request->input('expense_category_id')))
            ->when($request->input('approval') === 'approved', fn ($q) => $q->whereNotNull('approved_at'))
            ->when($request->input('approval') === 'pending', fn ($q) => $q->whereNull('approved_at'))
            // Task 157: employee requests awaiting the accountant's acceptance.
            ->when($request->input('approval') === 'requested', fn ($q) => $q->whereNotNull('requested_by')->whereNull('accepted_at'))
            // Task 123 — the expense source (Task 110). It goes through this shared query, so the
            // "approve all" button respects it automatically: what is shown is what is approved.
            ->when(
                ExpenseSourceEnum::tryFrom((string) $request->input('paid_from')),
                fn ($q, ExpenseSourceEnum $source) => $q->where('paid_from', $source->value),
            )
            ->when($request->filled('bank_account_id'), fn ($q) => $q->where('bank_account_id', $request->integer('bank_account_id')))
            ->when($from, fn ($q) => $q->whereDate('date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('date', '<=', $to));
    }

    /** Task 113 — approve a single expense. */
    public function approve(Expense $expense, ApproveExpensesAction $action): RedirectResponse
    {
        Gate::authorize('approve', $expense);

        $action->handle(Expense::whereKey($expense->id));

        return back()->with('success', 'تم اعتماد المصروف');
    }

    public function unapprove(Expense $expense, UnapproveExpenseAction $action): RedirectResponse
    {
        Gate::authorize('unapprove', $expense);

        $action->handle($expense);

        return back()->with('success', 'تم إلغاء اعتماد المصروف');
    }

    /**
     * Task 113 — approve everything unapproved under the current filters (not the ids of the
     * displayed page).
     */
    public function approveAll(Request $request, ApproveExpensesAction $action): RedirectResponse
    {
        Gate::authorize('approveAny', Expense::class);

        $count = $action->handle($this->filteredQuery($request));

        return back()->with('success', "تم اعتماد {$count} مصروف");
    }

    /** Task 161 — the filtered list's attachments (the same filteredQuery) in one ZIP file. */
    public function attachments(Request $request): BinaryFileResponse|RedirectResponse
    {
        Gate::authorize('viewAny', Expense::class);

        $expenses = $this->filteredQuery($request)
            ->whereHas('media', fn ($q) => $q->where('collection_name', Expense::ATTACHMENT))
            ->with(['media', 'category:id,name'])
            ->get();

        if ($expenses->isEmpty()) {
            return back()->with('error', 'لا توجد مرفقات في هذه التصفية');
        }

        // Task 187: all of the expense's attachments; the second onwards are numbered (…-12-2).
        $files = $expenses->flatMap(fn (Expense $e) => $e->attachments()->values()->map(fn ($media, $i) => [$media, implode('-', array_filter([
            $e->date->format('Y-m-d'),
            $e->supplier_name ?: ($e->category?->name ?? 'مصروف'),
            $e->id,
            $i > 0 ? $i + 1 : null,
        ]))]))->all();

        return MediaZip::download($files, 'مرفقات-المصروفات-'.now()->format('Y-m-d').'.zip');
    }

    /**
     * Task 104 — the screen opens on today's expenses. `range=all` ("all periods") lifts the range;
     * otherwise any missing side = today — like the sales report (ResolveReportScope). A missing
     * side is not rare: the date bar drops whatever equals today, so "last 7 days" arrives as
     * `from` alone.
     *
     * "All" is an explicit value, not an empty one: empty now means "today", and had it kept
     * meaning "all", the "all periods" button would have sent the user back to today. An explicit
     * range overrides it.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function dateRange(Request $request): array
    {
        $explicit = $request->filled('from') || $request->filled('to');

        if (! $explicit && $request->input('range') === 'all') {
            return [null, null];
        }

        $today = Carbon::today()->toDateString();

        return [$request->input('from') ?: $today, $request->input('to') ?: $today];
    }

    /**
     * Task 112 — an expense attachment from private storage, authorized by the view permission (the
     * expense's branch).
     */
    public function attachment(Expense $expense, int $media, Request $request): FileResponse
    {
        Gate::authorize('viewAttachment', $expense);

        // From this expense's own attachments only — not another model's file by its id.
        $media = $expense->attachments()->firstWhere('id', $media);
        abort_if($media === null, 404);

        return $media->toInlineResponse($request);
    }

    /**
     * Task 112 — the "link to an invoice/order" search: service invoices of the expense's branch by
     * number or customer name. The super admin passes the dialog's branch; everyone else is limited
     * to their own.
     */
    public function invoiceOptions(Request $request): JsonResponse
    {
        Gate::authorize('create', Expense::class);

        $user = $request->user();
        $branchId = $user->roleName->isSuperAdmin() ? $request->integer('branch_id') : $user->branchId;
        $q = (string) $request->query('q', '');

        $invoices = ServiceInvoice::query()
            ->with('customer:id,full_name')
            ->where('branch_id', $branchId)
            ->where('status', '!=', InvoiceStatusEnum::CANCELLED)
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->where('invoice_number', 'like', "%{$q}%")
                ->orWhereHas('customer', fn ($c) => $c->where('full_name', 'like', "%{$q}%"))))
            ->latest('id')
            ->limit(20)
            ->get(['id', 'invoice_number', 'customer_id', 'created_at']);

        return response()->json(['data' => $invoices->map(fn (ServiceInvoice $invoice) => [
            'id' => $invoice->id,
            'invoiceNumber' => $invoice->invoice_number,
            'customerName' => $invoice->customer?->full_name,
            'date' => $invoice->created_at->format('d/m/Y'),
        ])]);
    }

    public function store(StoreExpenseRequest $request, CreateExpenseAction $action): RedirectResponse
    {
        Gate::authorize('create', Expense::class);

        $action->handle($request->validated());

        return back(fallback: route('expenses.index'))->with('success', 'تم تسجيل المصروف بنجاح');
    }

    /**
     * Task 157 — an employee requests an expense on their invoice; it does not count until the
     * accountant accepts it.
     */
    public function request(StoreExpenseRequest $request, CreateExpenseAction $action): RedirectResponse
    {
        // A request is on the employee's own invoice only, so nothing beyond the first link is
        // accepted.
        $invoice = ServiceInvoice::findOrFail($request->validated('invoices.0.id'));
        Gate::authorize('request', [Expense::class, $invoice]);

        $expense = $action->handle([...$request->validated(), 'invoices' => [['id' => $invoice->id]], 'requested_by' => $request->user()->id]);

        Notification::send(
            BranchNotifiables::forBranch($expense->branch_id, ['branch-admin', 'accountant']),
            new ExpenseRequestNotification($expense, ExpenseRequestNotification::SUBMITTED),
        );

        return back()->with('success', 'تم إرسال طلب المصروف إلى المحاسب');
    }

    /**
     * Task 157 — accepting a request: it becomes an ordinary expense that counts and goes through
     * approval as usual.
     */
    public function accept(Request $request, Expense $expense): RedirectResponse
    {
        Gate::authorize('accept', $expense);

        // Task 259: a request arrives without a category, so it is not accepted — nor approved
        // afterwards — until one is chosen.
        $data = $request->validate(
            ['expense_category_id' => $expense->expense_category_id === null ? StoreExpenseRequest::categoryRule($expense->branch_id) : ['exclude']],
            ['expense_category_id.required' => 'اختر فئة المصروف قبل قبول الطلب.'],
        );

        $expense->forceFill([...$data, 'accepted_at' => now(), 'accepted_by' => auth()->id()])->save();
        $expense->requestedBy?->notify(new ExpenseRequestNotification($expense, ExpenseRequestNotification::ACCEPTED));

        return back()->with('success', 'تم قبول طلب المصروف');
    }

    /**
     * Task 157 — a rejection = a soft delete, and the reason reaches the employee in the
     * notification.
     */
    public function reject(Request $request, Expense $expense, DeleteExpenseAction $action): RedirectResponse
    {
        Gate::authorize('accept', $expense);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        $action->handle($expense);
        $expense->requestedBy?->notify(new ExpenseRequestNotification($expense, ExpenseRequestNotification::REJECTED, $reason));

        return back()->with('success', 'تم رفض طلب المصروف');
    }

    public function update(UpdateExpenseRequest $request, Expense $expense, UpdateExpenseAction $action): RedirectResponse
    {
        Gate::authorize('update', $expense);

        $action->handle($expense, $request->validated());

        return back(fallback: route('expenses.index'))->with('success', 'تم تحديث المصروف بنجاح');
    }

    public function destroy(Expense $expense, DeleteExpenseAction $action): RedirectResponse
    {
        Gate::authorize('delete', $expense);

        $action->handle($expense);

        return back(fallback: route('expenses.index'))->with('success', 'تم حذف المصروف بنجاح');
    }
}
