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

        // تاسك 157: طلبات الموظفين تُعرض في القائمة لكنها خارج المجموع حتى تُقبل.
        $periodTotal = (float) (clone $base)->where(Expense::counted())->sum('total');
        $pending = (clone $base)->whereNull('approved_at')->where(Expense::counted());

        $categories = ExpenseCategory::activeOptionsFor($branchId);

        return Inertia::render('expenses/index', [
            'items' => ExpenseResource::collection($items),
            'periodTotal' => $periodTotal,
            // تاسك 113: لنافذة تأكيد «اعتماد جميع المصروفات».
            'pendingSummary' => ['count' => (clone $pending)->count(), 'total' => (float) $pending->sum('total')],
            'canApproveAll' => Gate::allows('approveAny', Expense::class),
            // تاسك 161: زرّ «تنزيل المرفقات» يظهر حين يوجد ما يُنزَّل تحت الفلاتر.
            'attachmentsCount' => (clone $base)->whereHas('media', fn ($q) => $q->where('collection_name', Expense::ATTACHMENT))->count(),
            // تاسك 123: خيارات فلتر المصدر من الـenum نفسه، فلا تُكتب مرتين.
            'sources' => array_map(
                fn (ExpenseSourceEnum $c) => ['value' => $c->value, 'label' => $c->label()],
                ExpenseSourceEnum::cases(),
            ),
            'categories' => $categories,
            // تاسك 187: حسابات الفرع البنكية — لفلتر القائمة ولنافذة المصروف.
            'bankAccounts' => BankAccount::optionsFor($branchId),
            // تاسك 198: سائقو الفروع النشطون — لتغيير سائق مصروف التسوية، ولا يعدّله إلا المعتمِد.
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
                // المدى المطبَّق فعلاً لا المُرسَل — فيُضيء زرّ «اليوم» حين
                // تُفتح الشاشة بلا مدى.
                'from' => $from,
                'to' => $to,
                'range' => $from === null && $to === null ? 'all' : null,
            ],
            'defaultDate' => Carbon::today()->toDateString(),
        ]);
    }

    /**
     * فلاتر الشاشة كلّها في استعلامٍ واحد — يقرؤه الجدول و«اعتماد جميع المصروفات»
     * (تاسك 113)، فلا يعتمد الزرّ غير ما يراه المستخدم.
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
            // تاسك 157: طلبات الموظفين بانتظار قبول المحاسب.
            ->when($request->input('approval') === 'requested', fn ($q) => $q->whereNotNull('requested_by')->whereNull('accepted_at'))
            // تاسك 123 — مصدر المصروف (تاسك 110). يمرّ عبر هذه المشتركة، فزرّ
            // «اعتماد الكل» يحترمه تلقائياً: المعروض هو المعتمَد.
            ->when(
                ExpenseSourceEnum::tryFrom((string) $request->input('paid_from')),
                fn ($q, ExpenseSourceEnum $source) => $q->where('paid_from', $source->value),
            )
            ->when($request->filled('bank_account_id'), fn ($q) => $q->where('bank_account_id', $request->integer('bank_account_id')))
            ->when($from, fn ($q) => $q->whereDate('date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('date', '<=', $to));
    }

    /** تاسك 113 — اعتماد مصروفٍ واحد. */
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

    /** تاسك 113 — اعتماد كل غير المعتمد تحت الفلاتر الحالية (لا معرّفات الصفحة المعروضة). */
    public function approveAll(Request $request, ApproveExpensesAction $action): RedirectResponse
    {
        Gate::authorize('approveAny', Expense::class);

        $count = $action->handle($this->filteredQuery($request));

        return back()->with('success', "تم اعتماد {$count} مصروف");
    }

    /** تاسك 161 — مرفقات القائمة المصفّاة (نفس filteredQuery) في ملف ZIP واحد. */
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

        // تاسك 187: كل مرفقات المصروف؛ الثاني فما بعده يُرقَّم (…-12-2).
        $files = $expenses->flatMap(fn (Expense $e) => $e->attachments()->values()->map(fn ($media, $i) => [$media, implode('-', array_filter([
            $e->date->format('Y-m-d'),
            $e->supplier_name ?: ($e->category?->name ?? 'مصروف'),
            $e->id,
            $i > 0 ? $i + 1 : null,
        ]))]))->all();

        return MediaZip::download($files, 'مرفقات-المصروفات-'.now()->format('Y-m-d').'.zip');
    }

    /**
     * تاسك 104 — الشاشة تفتح على مصروفات اليوم. `range=all` («كل الفترات»)
     * يرفع المدى، وإلا فكل طرفٍ غائب = اليوم — كتقرير المبيعات (ResolveReportScope).
     * والطرف الغائب ليس نادراً: شريط التاريخ يُسقط ما ساوى اليوم، فـ«آخر 7 أيام»
     * تصل `from` وحدها.
     *
     * «الكل» قيمةٌ صريحة لا فراغ: الفراغ صار يعني «اليوم»، ولو بقي يعني «الكل»
     * لأعاد زرُّ «كل الفترات» المستخدمَ إلى اليوم. ومدىً صريح يغلبها.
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

    /** تاسك 112 — مرفق المصروف من القرص الخاص، مفوَّضاً بصلاحية العرض (فرع المصروف). */
    public function attachment(Expense $expense, int $media, Request $request): FileResponse
    {
        Gate::authorize('viewAttachment', $expense);

        // من مرفقات هذا المصروف وحده — لا ملفّ نموذجٍ آخر بمعرّفه.
        $media = $expense->attachments()->firstWhere('id', $media);
        abort_if($media === null, 404);

        return $media->toInlineResponse($request);
    }

    /**
     * تاسك 112 — بحث «ربط بفاتورة/طلب»: فواتير خدمات فرع المصروف برقمها أو
     * اسم عميلها. السوبر أدمن يمرّر فرع النافذة، وغيره مقيَّدٌ بفرعه.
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

    /** تاسك 157 — الموظف يطلب مصروفاً على فاتورته؛ لا يُحسب حتى يقبله المحاسب. */
    public function request(StoreExpenseRequest $request, CreateExpenseAction $action): RedirectResponse
    {
        // الطلب على فاتورة الموظف وحدها، فلا يُقبل غير الرابط الأول.
        $invoice = ServiceInvoice::findOrFail($request->validated('invoices.0.id'));
        Gate::authorize('request', [Expense::class, $invoice]);

        $expense = $action->handle([...$request->validated(), 'invoices' => [['id' => $invoice->id]], 'requested_by' => $request->user()->id]);

        Notification::send(
            BranchNotifiables::forBranch($expense->branch_id, ['branch-admin', 'accountant']),
            new ExpenseRequestNotification($expense, ExpenseRequestNotification::SUBMITTED),
        );

        return back()->with('success', 'تم إرسال طلب المصروف إلى المحاسب');
    }

    /** تاسك 157 — قبول الطلب: يصير مصروفاً عادياً يُحسب ويمرّ بالاعتماد كالمعتاد. */
    public function accept(Request $request, Expense $expense): RedirectResponse
    {
        Gate::authorize('accept', $expense);

        // تاسك 259: الطلب يصل بلا فئة، فلا يُقبل — ولا يُعتمد بعده — قبل أن تُختار.
        $data = $request->validate(
            ['expense_category_id' => $expense->expense_category_id === null ? StoreExpenseRequest::categoryRule($expense->branch_id) : ['exclude']],
            ['expense_category_id.required' => 'اختر فئة المصروف قبل قبول الطلب.'],
        );

        $expense->forceFill([...$data, 'accepted_at' => now(), 'accepted_by' => auth()->id()])->save();
        $expense->requestedBy?->notify(new ExpenseRequestNotification($expense, ExpenseRequestNotification::ACCEPTED));

        return back()->with('success', 'تم قبول طلب المصروف');
    }

    /** تاسك 157 — الرفض = حذفٌ ناعم، والسبب يصل الموظف في الإشعار. */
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
