<?php

namespace App\Http\Controllers;

use App\Actions\Invoice\GenerateZatcaQrAction;
use App\Actions\InvoiceMessage\BuildInvoiceThreadAction;
use App\Actions\InvoicePayment\ChangePaymentMethodAction;
use App\Enums\InvoiceStatusEnum;
use App\Enums\InvoiceTypeEnum;
use App\Enums\ReturnRequestStatusEnum;
use App\Http\Resources\Invoice\InvoiceListResource;
use App\Http\Resources\Invoice\InvoiceResource;
use App\Models\Agent;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DeliveryProvider;
use App\Models\DeliveryZone;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\InvoiceMessage;
use App\Models\InvoicePayment;
use App\Models\PaymentMethod;
use App\Models\ProductInvoice;
use App\Models\ProductMaster;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceLine;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;

class InvoiceController extends Controller
{
    /**
     * The combined "unpaid (has a remainder)" status option — not a status in InvoiceStatusEnum but
     * due and partially paid together, which is what the accountant is really after when asking
     * what was not collected yet (Task 92).
     */
    private const STATUS_UNSETTLED = 'unsettled';

    /**
     * Task 284 — "partial refund": a tag, not a status, by the list's own rule: it has a refund and
     * did not become "returned".
     */
    private const STATUS_PARTIAL_REFUND = 'partial_refund';

    /**
     * Task 147 — the filters of the last visit to the invoice list, which "previous/next" navigates
     * by.
     */
    private const LIST_FILTERS_SESSION_KEY = 'invoices.list_filters';

    public function index(Request $request): Response
    {
        $user = Auth::user();
        $isSuperAdmin = $user->roleName->isSuperAdmin();
        $branchId = $isSuperAdmin ? null : $user->branchId;
        $filters = $request->only([
            'search', 'type', 'status', 'date_from', 'date_to', 'time_from', 'time_to', 'branch_id', 'delivery',
            'user_id', 'payment_method_id', 'branch_service_id', 'pending_shipments', 'messages',
        ]);
        $request->session()->put(self::LIST_FILTERS_SESSION_KEY, $filters);

        $allowedTypes = $this->allowedTypesFor();

        // Honour an explicit type filter, but never beyond what the role allows.
        $requestedType = $request->input('type');
        $types = $requestedType && in_array($requestedType, InvoiceTypeEnum::all(), true)
            ? array_values(array_filter($allowedTypes, fn ($t) => $t->value === $requestedType))
            : $allowedTypes;

        $subQueries = array_map(
            fn (InvoiceTypeEnum $type) => $this->buildTypeQuery($type, $request, $isSuperAdmin, $branchId),
            $types,
        );

        if (empty($subQueries)) {
            $union = DB::table('product_invoices')->whereRaw('1 = 0')
                ->selectRaw('null as id, null as invoice_number, null as total_amount, null as status, null as created_at, null as type, null as customer_id, null as customer_name, null as customer_phone, null as customer_tax_number, null as employee_name, null as service_name, null as line_mix, null as user_id, null as branch_name, null as cancellation_reason, null as delivery_at, null as delivered_at, null as payment_method_id, null as payment_method_name, null as payment_requires_attachment, null as paid_amount, null as refunded_amount, null as receipt_count, null as pending_return_requests, null as materials_total, null as earned_commission');
        } else {
            $union = array_shift($subQueries);
            foreach ($subQueries as $sub) {
                $union->unionAll($sub);
            }
        }

        $filtered = DB::query()
            ->fromSub($union, 'invoices')
            ->when($user->roleName->isEmployee(), fn ($q) => $q->where('user_id', $user->id));

        $invoices = (clone $filtered)
            ->orderByDesc('created_at')
            ->paginate(20)
            ->withQueryString();

        $this->labelPaymentRowMethods($invoices->getCollection());

        // Task 100: unread messages of the internal thread, for the page's rows only — one query
        // after pagination, not a column in the union. Whoever sees the list sees its rows'
        // threads: reviewers their branch's, an employee their own invoices'.
        $unread = InvoiceMessage::unreadCounts($user, $invoices->getCollection()->where('type', InvoiceTypeEnum::SERVICE->value)->pluck('id')->all());
        $invoices->getCollection()->each(fn ($row) => $row->unread_messages = $row->type === InvoiceTypeEnum::SERVICE->value
            ? ($unread[(int) $row->id] ?? 0)
            : 0);

        return Inertia::render('invoices/index', [
            'items' => InvoiceListResource::collection($invoices),
            'isSuperAdmin' => $isSuperAdmin,
            'availableTypes' => array_map(
                fn (InvoiceTypeEnum $t) => ['value' => $t->value, 'label' => $t->label()],
                $allowedTypes,
            ),
            // Only super-admins browse across branches, so only they get the picker. Functions
            // rather than values: partial reloads from search and pagination do not request them,
            // so they are not computed.
            'branches' => fn () => $isSuperAdmin
                ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                : null,
            // Status options come from the source rather than a manual copy in the UI — the manual
            // copy is what lagged behind on "deferred" while the server calls it "unpaid" (Task
            // 92). They are preceded by a combined option that is not a status in the enum:
            // everything with an outstanding remainder.
            'statusOptions' => array_merge(
                [['value' => self::STATUS_UNSETTLED, 'label' => 'غير مسددة (عليها متبقٍ)']],
                array_map(
                    fn (InvoiceStatusEnum $s) => ['value' => $s->value, 'label' => $s->label()],
                    InvoiceStatusEnum::cases(),
                ),
                [['value' => self::STATUS_PARTIAL_REFUND, 'label' => 'مرتجع جزئي']],
            ),
            'filterOptions' => fn () => $this->filterOptions($isSuperAdmin, $branchId),
            'filters' => $filters,
            // Task 173: totals.materials is for reviewers only, and its presence shows the
            // "materials cost" column.
            'totals' => $this->listTotals($filtered, $this->listParam($request, 'status'), $user->roleName->seesInternalCosts(), $user->roleName->seesListedCommission()),
        ]);
    }

    /**
     * Task 169 — the totals row below the list: over everything matching the filter, not the
     * visible page. "Remaining" follows the same rule as InvoiceListResource::remainingAmount().
     * Cancelled and returned invoices are not summed in "total" unless they are among the chosen
     * statuses, and "materials cost" (Task 173) and commission (Task 293) follow the same rule.
     *
     * @param  list<string>  $statuses
     * @return array{total: float, remaining: float, materials?: float, commission?: float}
     */
    private function listTotals(Builder $filtered, array $statuses, bool $withMaterials, bool $withCommission): array
    {
        $cancelled = InvoiceStatusEnum::CANCELLED->value;
        $returned = InvoiceStatusEnum::RETURNED->value;
        $paid = InvoiceStatusEnum::PAID->value;
        // What is not summed: cancelled and returned unless chosen — padded with '' for the fixed
        // number of placeholders.
        $skipped = array_pad(array_values(array_diff([$cancelled, $returned], $statuses)), 2, '');

        $row = (clone $filtered)->selectRaw(
            'COALESCE(SUM(CASE WHEN status IN (?, ?) THEN 0 ELSE total_amount END), 0) as total,
             COALESCE(SUM(CASE
                WHEN status IN (?, ?) THEN 0
                WHEN paid_amount > 0 THEN CASE WHEN total_amount > paid_amount THEN total_amount - paid_amount ELSE 0 END
                WHEN status = ? THEN 0
                ELSE total_amount END), 0) as remaining,
             COALESCE(SUM(CASE WHEN status IN (?, ?) THEN 0 ELSE materials_total END), 0) as materials,
             COALESCE(SUM(CASE WHEN status IN (?, ?) THEN 0 ELSE earned_commission END), 0) as commission',
            [...$skipped, $cancelled, $returned, $paid, ...$skipped, ...$skipped],
        )->first();

        return [
            'total' => round((float) $row->total, 2),
            'remaining' => round((float) $row->remaining, 2),
            ...($withMaterials ? ['materials' => round((float) $row->materials, 2)] : []),
            ...($withCommission ? ['commission' => round((float) $row->commission, 2)] : []),
        ];
    }

    /**
     * A multi-select filter from the filter dialog: "3,7" → ['3', '7'], and its absence → [].
     *
     * @return list<string>
     */
    private function listParam(Request $request, string $key): array
    {
        $value = $request->input($key);

        return array_values(array_filter(is_array($value) ? $value : explode(',', (string) $value), fn ($v) => $v !== '' && is_string($v)));
    }

    /** @return list<int> */
    private function listIds(Request $request, string $key): array
    {
        return array_map('intval', $this->listParam($request, $key));
    }

    /**
     * Task 114 — [from, to] as H:i:s, or null when there is no time. An invalid value is ignored
     * like any empty filter. "To" includes its whole minute.
     *
     * @return array{0: ?string, 1: ?string}|null
     */
    private function timeWindow(Request $request): ?array
    {
        $valid = fn (string $key) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $request->input($key)) === 1;
        $from = $valid('time_from') ? $request->input('time_from').':00' : null;
        $to = $valid('time_to') ? $request->input('time_to').':59' : null;

        return $from || $to ? [$from, $to] : null;
    }

    /**
     * Task 99 — the "payment method" column of an invoice settled by payments: its payments'
     * methods, not the invoice column (usually empty), as on its own screen and in the sales
     * report. One query per type on the page's rows only, not a more complex union.
     *
     * @param  Collection<int, object>  $rows
     */
    private function labelPaymentRowMethods($rows): void
    {
        foreach (InvoiceTypeEnum::cases() as $type) {
            $ofType = $rows->where('type', $type->value);

            if ($ofType->isEmpty()) {
                continue;
            }

            $names = DB::table('invoice_payments')
                ->leftJoin('payment_methods', 'payment_methods.id', '=', 'invoice_payments.payment_method_id')
                ->where('invoice_payments.invoice_type', $type->modelClass())
                ->whereIn('invoice_payments.invoice_id', $ofType->pluck('id'))
                ->orderBy('invoice_payments.id')
                ->get(['invoice_payments.invoice_id', 'payment_methods.name'])
                ->groupBy('invoice_id');

            foreach ($ofType as $row) {
                if ($payments = $names->get($row->id)) {
                    $row->payment_method_name = InvoicePayment::methodLabel($payments->pluck('name'), $row->payment_method_name);
                }
            }
        }
    }

    /**
     * Filter lists (Task 92): the branch's employees, payment methods and services. All limited to
     * the user's branch unless a super admin — otherwise a branch manager would see another
     * branch's employee names in their list.
     *
     * @return array<string, mixed>
     */
    private function filterOptions(bool $isSuperAdmin, ?int $branchId): array
    {
        $employees = DB::table('users')
            ->whereNull('users.deleted_at')
            ->when(! $isSuperAdmin, fn ($q) => $q->where('users.branch_id', $branchId))
            ->orderBy('users.name')
            // A branch manager's branch comes from branches.owner_id, not their own column — like
            // the User::branchId accessor.
            ->get(['users.id', 'users.name', DB::raw(
                'COALESCE((SELECT b.id FROM branches b WHERE b.owner_id = users.id AND b.deleted_at IS NULL LIMIT 1), users.branch_id) AS branchId'
            )]);

        // General methods plus those the branch added — the same scope as
        // PaymentMethod::visibleToBranch, which the invoice screen reads, so the filter does not
        // diverge from its source.
        $paymentMethods = PaymentMethod::query()
            ->where('is_active', true)
            ->visibleToBranch($isSuperAdmin ? null : $branchId)
            ->orderBy('name')
            ->with('branches:id')
            ->get(['id', 'name'])
            ->map(fn (PaymentMethod $m) => ['id' => $m->id, 'name' => $m->name, 'branchIds' => $m->branchIds()]);

        // A service is filtered by its branch_service id, not its text name: the name is a snapshot
        // on the line and may repeat across branches and templates. Task 101: a super admin gets a
        // row per branch under the same name — so the branch name is appended, or the same service
        // would show as many times as there are branches with nothing to tell them apart when
        // searching.
        $services = DB::table('branch_services')
            ->join('service_templates', 'service_templates.id', '=', 'branch_services.service_template_id')
            ->leftJoin('branches', 'branches.id', '=', 'branch_services.branch_id')
            ->when(! $isSuperAdmin, fn ($q) => $q->where('branch_services.branch_id', $branchId))
            ->orderBy('service_templates.name')
            ->orderBy('branches.name')
            ->get(['branch_services.id', 'branch_services.branch_id', 'service_templates.name', 'branches.name as branch_name'])
            ->map(fn ($s) => [
                'id' => $s->id,
                // The filter uses it to narrow the services list to the chosen branch.
                'branchId' => $s->branch_id,
                'name' => $isSuperAdmin && $s->branch_name ? "{$s->name} — {$s->branch_name}" : $s->name,
                // Shown without the suffix once a branch is chosen, since the branch is known.
                'serviceName' => $s->name,
            ]);

        return [
            'employees' => $employees,
            'paymentMethods' => $paymentMethods,
            'services' => $services,
        ];
    }

    public function show(string $type, int $id, BuildInvoiceThreadAction $threadBuilder): Response
    {
        $invoice = $this->resolveInvoice($type, $id);
        Gate::authorize('view', $invoice);

        $invoice->load([
            'lines',
            'customer:id,full_name,phone,tax_number',
            'user:id,name',
            'branch',
            'refunds' => fn ($q) => $q->with(['user:id,name', 'paymentMethod:id,name', 'media'])->latest(),
            // The "payments" card: the deposit and what followed, with who recorded them and by
            // which method. media is preloaded because receiptUrl() reads it for each payment
            // separately.
            'payments' => fn ($q) => $q->with(['recordedBy:id,name', 'media'])->oldest('paid_at'),
        ]);

        // Task 301: why each refund was revised — kept in the activity log alone.
        if ($invoice->refunds->isNotEmpty()) {
            $revisions = Activity::query()
                ->forSubject($invoice)
                ->where('log_name', 'refunds')
                ->where('description', 'refund updated')
                ->with('causer:id,name')
                ->latest('id')
                ->get()
                ->groupBy(fn (Activity $a) => $a->properties['notice_number'] ?? '');
            $invoice->refunds->each(fn (Refund $r) => $r->setRelation('revisions', $revisions->get($r->notice_number, collect())));
        }

        // The method of the invoice, its payments and its refunds is usually one and the same — a
        // single query for all of them.
        $owners = collect([$invoice])->concat($invoice->refunds)->concat($invoice->payments);
        $methods = PaymentMethod::query()
            ->whereIn('id', $owners->pluck('payment_method_id')->filter()->unique())
            ->get(['id', 'name'])
            ->keyBy('id');
        $owners->each(fn ($m) => $m->setRelation('paymentMethod', $methods->get($m->payment_method_id)));

        // Task 190: "hand over the delivery amount" from the invoice — as in the delivery log,
        // which does not show cancelled and returned ones.
        $canSettleDeliveries = $invoice instanceof ServiceInvoice
            && ! in_array($invoice->status, [InvoiceStatusEnum::CANCELLED, InvoiceStatusEnum::RETURNED], true)
            && Gate::allows('settle', [DeliveryProvider::class, $invoice->branch_id]);

        // Product invoices carry a single agent on the row; service invoices list
        // several via the pivot, plus the per-line commission owners.
        if ($invoice instanceof ServiceInvoice) {
            $invoice->load('invoiceAgents', 'lines.lineAgents', 'cancelledBy:id,name', 'deliveredBy:id,name', 'shipments.provider:id,name,phone', 'shipments.zone:id,name', 'pendingShipments.provider:id,name', 'pendingShipments.zone:id,name', 'pendingShipments.requestedBy:id,name');

            // The invoice's agents and its line commission owners are usually the same people — one
            // query for all of them instead of two fetching the same row.
            $agents = Agent::query()
                ->whereIn('id', $invoice->invoiceAgents->pluck('agent_id')->merge($invoice->lines->flatMap->lineAgents->pluck('agent_id'))->unique())
                ->get(['id', 'name'])
                ->keyBy('id');
            $invoice->invoiceAgents->each(fn ($a) => $a->setRelation('agent', $agents->get($a->agent_id)));
            $invoice->lines->flatMap->lineAgents->each(fn ($a) => $a->setRelation('agent', $agents->get($a->agent_id)));
            $invoice->load('helpers.user:id,name');

            if ($canSettleDeliveries) {
                $invoice->shipments->load('settlement.user:id,name');
            }

            // Task 112: linked expenses — for whoever manages expenses (not the agent). Task 254:
            // and the employee owning the invoice sees all of them, read-only and without
            // attachments (policy per row).
            if (Gate::allows('viewAny', Expense::class) || Gate::allows('request', [Expense::class, $invoice])) {
                $invoice->load(['expenses' => fn ($q) => $q->with(['category:id,name', 'media'])->oldest('date')]);
            }
        } else {
            $invoice->load('agent:id,name');
        }

        // Task 100: the internal thread — for a service invoice and only for those who may see it.
        $hasThread = $invoice instanceof ServiceInvoice && Gate::allows('viewMessages', $invoice);

        return Inertia::render('invoices/show', [
            'invoice' => new InvoiceResource($invoice),
            // Payment method options for the "record payment" dialog — a single payment may be
            // received by a method other than the invoice's. requiresAttachment tells the dialog to
            // show and require the receipt field. Inside a function so it is not computed with
            // every thread poll.
            'paymentMethodOptions' => fn () => $invoice->branch
                ? $invoice->branch->enabledPaymentMethods()
                    ->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'requiresAttachment' => (bool) $m->requires_attachment])
                    ->values()
                : [],
            // Task 99: changing the method after approval rewrites a past day's cash in the sales
            // report, so its trace is shown on the invoice, not only in the log.
            'paymentMethodHistory' => fn () => Activity::query()
                ->forSubject($invoice)
                ->where('description', ChangePaymentMethodAction::LOG_DESCRIPTION)
                ->with('causer:id,name')
                ->latest('id')
                ->limit(10)
                ->get()
                ->map(fn (Activity $a) => [
                    'id' => $a->id,
                    'old' => $a->properties['old'] ?? null,
                    'new' => $a->properties['new'] ?? null,
                    'isPayment' => ($a->properties['payment_id'] ?? null) !== null,
                    'byName' => $a->causer?->name,
                    'at' => $a->created_at?->toIso8601String(),
                ]),
            // Task 219: coming from the notes list, navigation follows its threads rather than the
            // invoices.
            'neighbours' => fn () => $invoice instanceof ServiceInvoice && request('from') === 'messages'
                ? InvoiceMessageController::neighbourIds(Auth::user(), $invoice->id)
                : $this->neighbourIds(InvoiceTypeEnum::from($type), $invoice->id),
            // Task 149: "record expense" from a service invoice — the invoice branch's categories,
            // with the branch fixed (a super admin receives it as a one-branch list). Task 157: and
            // the employee owning it opens the same dialog as a "request" the accountant accepts.
            'expenseForm' => $invoice instanceof ServiceInvoice && (Gate::allows('create', Expense::class) || Gate::allows('request', [Expense::class, $invoice]))
                ? fn () => [
                    'isRequest' => $isRequest = ! Gate::allows('create', Expense::class),
                    // Task 259: the employee does not see categories — the accountant picks one
                    // when accepting the request.
                    'categories' => $isRequest ? [] : ExpenseCategory::activeOptionsFor($invoice->branch_id),
                    'bankAccounts' => BankAccount::optionsFor($invoice->branch_id),
                    'branches' => Auth::user()->roleName?->isSuperAdmin()
                        ? [['id' => $invoice->branch_id, 'name' => $invoice->branch?->name]]
                        : null,
                ]
                : null,
            'settleForm' => $canSettleDeliveries
                ? fn () => ['categories' => ExpenseCategory::activeOptionsFor($invoice->branch_id), 'bankAccounts' => BankAccount::optionsFor($invoice->branch_id)]
                : null,
            // A delivery after the invoice was approved: the branch's drivers and zones and the
            // customer's address book.
            'shipmentForm' => $invoice instanceof ServiceInvoice && Gate::allows('requestShipment', $invoice)
                ? fn () => [
                    'providers' => DeliveryProvider::posOptions($invoice->branch_id),
                    'zones' => DeliveryZone::posOptions($invoice->branch_id),
                    // The invoice's customer is loaded above with selected columns, so it is read
                    // in full with its address book.
                    'customer' => Customer::with('addresses')->find($invoice->customer_id)?->toPosArray($invoice->branch_id, null, false),
                    'canEditFee' => ! Auth::user()->roleName->isEmployee(),
                ]
                : null,
            'hasThread' => $hasThread,
            // Deferred: the page does not wait for it, and polling requests it alone. Reading it
            // advances the viewer's read position.
            'thread' => $hasThread
                ? Inertia::defer(fn () => $threadBuilder->handle($invoice, Auth::user()), 'thread')
                : null,
        ]);
    }

    /**
     * Task 95 — editing the internal note after the invoice is issued.
     *
     * Execution instructions sometimes change after approval, and they are not a financial figure,
     * so closing the invoice does not close them. Written by whoever sees them — the reviewers and
     * the invoice owner — touching no amount or status, and every change is recorded in the
     * activity log.
     */
    public function updateInternalNotes(string $type, int $id, Request $request): RedirectResponse
    {
        $invoice = $this->resolveInvoice($type, $id);
        Gate::authorize('view', $invoice);

        abort_unless($this->mayEditInternalNotes($invoice, $request), 403, 'لا تملك تعديل الملاحظات الداخلية لهذه الفاتورة.');

        $validated = $request->validate([
            'internal_notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'internal_notes.max' => 'الملاحظات الداخلية يجب ألا تتجاوز 1000 حرف.',
        ]);

        $notes = trim((string) ($validated['internal_notes'] ?? ''));
        $before = $invoice->internal_notes;

        $invoice->update(['internal_notes' => $notes === '' ? null : $notes]);

        activity('invoices')
            ->causedBy($request->user())
            ->performedOn($invoice)
            ->withProperties(['old' => $before, 'new' => $invoice->internal_notes])
            ->log('updated internal notes');

        return back()->with('success', 'تم حفظ الملاحظات الداخلية.');
    }

    /**
     * A mirror of InvoiceResource::canEditInternalNotes — the row shows the button, but the server
     * decides. The story of cancelled and returned ones is closed.
     */
    private function mayEditInternalNotes(ProductInvoice|ServiceInvoice $invoice, Request $request): bool
    {
        $user = $request->user();
        $role = $user?->roleName;

        if ($role === null) {
            return false;
        }

        if ($invoice->status === InvoiceStatusEnum::CANCELLED || $invoice->status === InvoiceStatusEnum::RETURNED) {
            return false;
        }

        return $role->isSuperAdmin()
            || $role->isBranchAdmin()
            || $role->isAccountant()
            || ($role->isEmployee() && (int) $invoice->user_id === $user->id);
    }

    public function print(string $type, int $id, Request $request, GenerateZatcaQrAction $qrAction): Response
    {
        $invoice = $this->resolveInvoice($type, $id);
        Gate::authorize('view', $invoice);

        // Cancelled invoices are never printed
        abort_if($invoice->status === InvoiceStatusEnum::CANCELLED, 403, 'لا يمكن طباعة فاتورة ملغاة.');

        $invoice->load([
            'lines',
            'customer:id,full_name,phone,tax_number',
            'user:id,name',
            'paymentMethod:id,name',
            'branch',
            // The deposit and the remainder are printed below the total.
            'payments' => fn ($q) => $q->with('paymentMethod:id,name')->oldest('paid_at'),
        ]);

        if ($invoice instanceof ServiceInvoice) {
            $invoice->load('invoiceAgents.agent:id,name', 'lines.lineAgents.agent:id,name', 'shipments.provider:id,name,phone', 'shipments.zone:id,name');
        } else {
            $invoice->load('agent:id,name');
        }

        $format = $request->input('format') === 'thermal' ? 'thermal' : 'a4';

        // An invoice with nothing received prints as a quotation: a non-tax document, so none of a
        // tax invoice's elements are sent with it — neither the branch's tax number nor the tax QR
        // code. A deposit is a payment, so a partially paid one carries both for its full value.
        $isQuotation = ! $invoice->status->isTaxDocument();

        // Task 94: internal cost figures (materials cost, line commission, tier) are never printed
        // for the customer, whatever the role — and hiding them in the component is not enough,
        // since the Inertia payload reaches the browser whole and anyone viewing the page source
        // can read it. They are withheld on the server, as the tax number is on a quotation.
        $payload = (new InvoiceResource($invoice))->withoutInternalCosts()->toArray($request);

        if ($isQuotation) {
            $payload['branch']['taxNumber'] = null;
        }

        return Inertia::render('invoices/print', [
            'invoice' => $payload,
            'format' => $format,
            'zatcaQr' => $isQuotation ? null : $qrAction->handle($invoice),
            'lineImages' => ProductMaster::lineImages($invoice->lines),
        ]);
    }

    /**
     * Task 147 — the previous/next invoice of the same type, within the invoice list's scope and
     * filters as the user left them: the list's own query (buildTypeQuery) with the id columns
     * alone, so navigation never diverges from the list.
     *
     * @return array{prevId: ?int, nextId: ?int}
     */
    private function neighbourIds(InvoiceTypeEnum $type, int $id): array
    {
        $user = Auth::user();
        $isSuperAdmin = $user->roleName->isSuperAdmin();
        $table = $type->table();
        $filters = Request::create('/', 'GET', session(self::LIST_FILTERS_SESSION_KEY, []));

        $list = fn () => $this->buildTypeQuery($type, $filters, $isSuperAdmin, $isSuperAdmin ? null : $user->branchId)
            ->select("{$table}.id")
            ->when($user->roleName->isEmployee(), fn ($q) => $q->where("{$table}.user_id", $user->id));

        return [
            'prevId' => $list()->where("{$table}.id", '<', $id)->orderByDesc("{$table}.id")->value("{$table}.id"),
            'nextId' => $list()->where("{$table}.id", '>', $id)->orderBy("{$table}.id")->value("{$table}.id"),
        ];
    }

    /**
     * Task 150 — a refund notice. Printed by whoever may print the invoice itself (its view policy
     * and the print routes group), with VAT extracted from the amount at the invoice's rate.
     */
    public function printRefund(string $type, int $id, int $refund, Request $request, GenerateZatcaQrAction $qrAction): Response
    {
        $invoice = $this->resolveInvoice($type, $id);
        Gate::authorize('view', $invoice);

        $refund = $invoice->refunds()->with(['user:id,name', 'paymentMethod:id,name'])->findOrFail($refund);
        $invoice->load(['customer:id,full_name,phone', 'branch']);

        $amount = (float) $refund->amount;
        $vat = (float) $invoice->total_amount > 0
            ? round($amount * (float) $invoice->vat_amount / (float) $invoice->total_amount, 2)
            : 0.0;

        return Inertia::render('invoices/refund-print', [
            'format' => $request->input('format') === 'thermal' ? 'thermal' : 'a4',
            // A ZATCA code with the refund's amount and VAT — a credit note on a tax invoice.
            'zatcaQr' => $qrAction->forAmounts($invoice->branch, $refund->created_at, $amount, $vat),
            'notice' => [
                'noticeNumber' => $refund->notice_number,
                'invoiceNumber' => $invoice->invoice_number,
                'invoiceDate' => $invoice->created_at?->toIso8601String(),
                'customerName' => $invoice->customer?->full_name,
                'customerPhone' => $invoice->customer?->phone,
                'refundedAt' => $refund->created_at?->toIso8601String(),
                'amount' => $amount,
                'vatAmount' => $vat,
                'netAmount' => round($amount - $vat, 2),
                'reason' => $refund->reason,
                'paymentMethodName' => $refund->paymentMethod?->name,
                'userName' => $refund->user?->name,
                'branch' => Branch::printIdentity($invoice->branch),
            ],
        ]);
    }

    /**
     * Resolve {type}/{id} to the concrete invoice model, or 404.
     */
    private function resolveInvoice(string $type, int $id): ProductInvoice|ServiceInvoice
    {
        $enum = InvoiceTypeEnum::tryFrom($type);
        abort_if($enum === null, 404);

        return $enum->modelClass()::findOrFail($id);
    }

    /**
     * Invoice types the current user's role is permitted to browse,
     * mirroring ProductInvoicePolicy / ServiceInvoicePolicy.
     *
     * @return list<InvoiceTypeEnum>
     */
    private function allowedTypesFor(): array
    {
        $role = Auth::user()->roleName;

        $types = [];
        if ($role->isSuperAdmin() || $role->isBranchAdmin() || $role->isAccountant() || $role->isAuditor()) {
            $types[] = InvoiceTypeEnum::PRODUCT;
        }
        if ($role->isSuperAdmin() || $role->isBranchAdmin() || $role->isEmployee() || $role->isAccountant() || $role->isAuditor()) {
            $types[] = InvoiceTypeEnum::SERVICE;
        }

        return $types;
    }

    /**
     * Build a normalized sub-query for one invoice type, with filters applied.
     */
    private function buildTypeQuery(InvoiceTypeEnum $type, Request $request, bool $isSuperAdmin, ?int $branchId): Builder
    {
        $table = $type->table();

        // Service invoices carry the actual service names on their lines; surface them
        // (comma-joined, distinct) so the list can show "Research, Design…" instead of the generic
        // type label. Product rows have no equivalent.
        $serviceNameSelect = $type === InvoiceTypeEnum::SERVICE
            ? DB::raw("(select group_concat(distinct service_name) from service_invoice_lines where service_invoice_lines.invoice_id = {$table}.id) as service_name")
            : DB::raw('null as service_name');

        // Task 280: lines of products sold as a service ⇒ 'all' (every line) or 'some' (mixed),
        // otherwise null.
        $lineMixSelect = $type === InvoiceTypeEnum::SERVICE
            ? DB::raw("(select case when min(bs.product_id is not null) = 1 then 'all' when max(bs.product_id is not null) = 1 then 'some' end from service_invoice_lines l left join branch_services bs on bs.id = l.branch_service_id where l.invoice_id = {$table}.id) as line_mix")
            : DB::raw('null as line_mix');

        // Only service invoices can be cancelled by a reviewer, so the column
        // exists on that table alone; the product branch of the union pads it.
        $cancellationSelect = $type === InvoiceTypeEnum::SERVICE
            ? "{$table}.cancellation_reason"
            : DB::raw('null as cancellation_reason');

        // The delivery date and the actual delivery stamp both belong to service invoices — the
        // products branch of the union pads them.
        $deliverySelect = $type === InvoiceTypeEnum::SERVICE
            ? "{$table}.delivery_at"
            : DB::raw('null as delivery_at');

        $deliveredSelect = $type === InvoiceTypeEnum::SERVICE
            ? "{$table}.delivered_at"
            : DB::raw('null as delivered_at');

        // What was collected on the invoice through the payments table (deposit + later payments).
        // An invoice paid at the sale has no payments, so the "remaining" column is computed in the
        // resource from the status itself. The full class name — there is no morph map in the
        // project — is bound as a parameter rather than raw text (SQLite does not escape the
        // backslash).
        $paidSub = DB::table('invoice_payments')
            ->selectRaw('coalesce(sum(amount), 0)')
            ->where('invoice_payments.invoice_type', $type->modelClass())
            ->whereColumn('invoice_payments.invoice_id', "{$table}.id");

        // What was refunded on the invoice. A partial refund does not change the status — the
        // invoice stays paid and counted in sales — so this column is what tells the user it has a
        // refund, matched by the "partial refund" tag in the list. A full refund flips the status
        // to "returned", making the tag unnecessary.
        $refunds = DB::table('refunds')
            ->where('refunds.invoice_type', $type->modelClass())
            ->whereColumn('refunds.invoice_id', "{$table}.id")
            ->whereNull('refunds.deleted_at');
        $refundedSub = (clone $refunds)->selectRaw('coalesce(sum(amount), 0)');

        // The transfer receipt is attached as media on the invoice itself (HasReceiptMedia).
        // Counting it here spares the list row from loading media per invoice, and lets the quick
        // approve button know what is missing before sending a request that would be refused.
        $receiptSub = DB::table('media')
            ->selectRaw('count(*)')
            ->where('media.model_type', $type->modelClass())
            ->where('media.collection_name', 'receipt')
            ->whereColumn('media.model_id', "{$table}.id");

        // Task 148: a return request awaiting review — services only, padded by the products
        // branch.
        $pendingReturnSelect = $type === InvoiceTypeEnum::SERVICE
            ? DB::raw("(select count(*) from invoice_return_requests where invoice_return_requests.service_invoice_id = {$table}.id and invoice_return_requests.status = '".ReturnRequestStatusEnum::PENDING->value."') as pending_return_requests")
            : DB::raw('0 as pending_return_requests');

        // Task 173: materials cost = the sum of materials_total over the service lines, the same
        // figure as the "materials" row on the invoice page. Products have no materials.
        $materialsSelect = $type === InvoiceTypeEnum::SERVICE
            ? DB::raw("(select coalesce(sum(materials_total), 0) from service_invoice_lines where service_invoice_lines.invoice_id = {$table}.id) as materials_total")
            : DB::raw('0 as materials_total');

        // Task 293: the invoice owner's commission as earned so far — the ledger rows of its lines,
        // which follow every payment and refund (Task 191), not the full employee_commission.
        // Helpers' rows carry another type. Left out for whoever may not see it.
        $commissionSub = $type === InvoiceTypeEnum::SERVICE && Auth::user()->roleName->seesListedCommission()
            ? DB::table('commission_ledger')
                ->join('service_invoice_lines', 'service_invoice_lines.id', '=', 'commission_ledger.invoice_line_id')
                ->selectRaw('coalesce(sum(commission_ledger.amount), 0)')
                ->where('commission_ledger.invoice_line_type', ServiceInvoiceLine::class)
                ->whereColumn('service_invoice_lines.invoice_id', "{$table}.id")
            : DB::query()->selectRaw('0');

        // Multi-select fields unite within one field ("or") and stack between fields ("and").
        $deliveries = array_intersect($this->listParam($request, 'delivery'), ['today', 'overdue', 'delivered']);
        $statuses = $this->listParam($request, 'status');
        if (in_array(self::STATUS_UNSETTLED, $statuses, true)) {
            // "Unpaid (has a remainder)": a combined option, not a status in the enum.
            array_push($statuses, InvoiceStatusEnum::DUE->value, InvoiceStatusEnum::PARTIALLY_PAID->value);
        }
        $partialRefund = in_array(self::STATUS_PARTIAL_REFUND, $statuses, true);
        $statuses = array_intersect($statuses, InvoiceStatusEnum::all());
        $branchIds = $this->listIds($request, 'branch_id');
        $userIds = $this->listIds($request, 'user_id');
        $methodIds = $this->listIds($request, 'payment_method_id');
        $serviceIds = $this->listIds($request, 'branch_service_id');

        return DB::table($table)
            ->leftJoin('customers', 'customers.id', '=', "{$table}.customer_id")
            ->leftJoin('users', 'users.id', '=', "{$table}.user_id")
            ->leftJoin('branches', 'branches.id', '=', "{$table}.branch_id")
            // The payment method is a column on both tables, so the join is the same for both
            // branches of the union. Shown in the list (Task 88) and filtered by (Task 92).
            ->leftJoin('payment_methods', 'payment_methods.id', '=', "{$table}.payment_method_id")
            ->whereNull("{$table}.deleted_at")
            ->when(! $isSuperAdmin, fn ($q) => $q->where("{$table}.branch_id", $branchId))
            // Super-admins see every branch by default, and may narrow to some.
            ->when($isSuperAdmin && $branchIds, fn ($q) => $q->whereIn("{$table}.branch_id", $branchIds))
            ->when($statuses || $partialRefund, fn ($q) => $q->where(fn ($w) => $w
                ->whereIn("{$table}.status", $statuses)
                ->when($partialRefund, fn ($p) => $p->orWhere(fn ($one) => $one
                    ->where("{$table}.status", '!=', InvoiceStatusEnum::RETURNED->value)
                    ->whereExists($refunds)))))
            // The invoice creator — an explicit filter instead of a text search on the employee's
            // name.
            ->when($userIds, fn ($q) => $q->whereIn("{$table}.user_id", $userIds))
            // Task 99: by the sales report's rule — an invoice settled by payments is matched by
            // its payments' methods (and by its own for an old payment without one), otherwise by
            // its own. It used to be matched by the invoice column alone, so an invoice with a
            // deposit and no method on it slipped through.
            ->when($methodIds, function ($q) use ($table, $type, $methodIds) {
                $payments = fn ($sub) => $sub->from('invoice_payments')
                    ->where('invoice_payments.invoice_type', $type->modelClass())
                    ->whereColumn('invoice_payments.invoice_id', "{$table}.id");

                return $q->where(fn ($w) => $w
                    ->where(fn ($own) => $own->whereIn("{$table}.payment_method_id", $methodIds)->whereNotExists($payments))
                    ->orWhereExists(fn ($sub) => $payments($sub)
                        ->whereIn(DB::raw("COALESCE(invoice_payments.payment_method_id, {$table}.payment_method_id)"), $methodIds)));
            })
            // The service type belongs to service invoices only, so choosing one removes the
            // products branch from the union entirely — just as the delivery date filter below
            // does. More than one service: an invoice containing any of them.
            ->when($serviceIds, function ($q) use ($table, $type, $serviceIds) {
                if ($type !== InvoiceTypeEnum::SERVICE) {
                    return $q->whereRaw('1 = 0');
                }

                return $q->whereExists(fn ($sub) => $sub->from('service_invoice_lines')
                    ->whereColumn('service_invoice_lines.invoice_id', "{$table}.id")
                    ->whereIn('service_invoice_lines.branch_service_id', $serviceIds));
            })
            // Task 196: the destination of the "delivery requests" counter in the sidebar.
            ->when($request->boolean('pending_shipments'), fn ($q) => $type === InvoiceTypeEnum::SERVICE
                ? $q->whereIn("{$table}.id", ServiceInvoice::query()->awaitingShipmentApproval()->select('id'))
                : $q->whereRaw('1 = 0'))
            // Task 207: invoices with internal notes — the thread is for services only.
            ->when($request->input('messages') === 'any', fn ($q) => $type === InvoiceTypeEnum::SERVICE
                ? $q->whereExists(fn ($sub) => $sub->from('invoice_messages')
                    ->whereColumn('invoice_messages.service_invoice_id', "{$table}.id")
                    ->whereNull('invoice_messages.deleted_at')
                    ->where(InvoiceMessage::visibleTo(Auth::user())))
                : $q->whereRaw('1 = 0'))
            // A range on the column itself, not whereDate: DATE(created_at) disables the
            // (branch_id, created_at) index.
            ->when($request->filled('date_from'), fn ($q) => $q->where("{$table}.created_at", '>=', $request->input('date_from').' 00:00:00'))
            ->when($request->filled('date_to'), fn ($q) => $q->where("{$table}.created_at", '<=', $request->input('date_to').' 23:59:59'))
            // Task 114: hours of every day in the range (18:00–22:00 for example), on creation
            // time, i.e. when the customer came in. A window crossing midnight (22:00–02:00)
            // becomes an "or".
            ->when($this->timeWindow($request), function ($q, array $window) use ($table) {
                [$from, $to] = $window;
                $col = "{$table}.created_at";

                return match (true) {
                    $to === null => $q->whereTime($col, '>=', $from),
                    $from === null => $q->whereTime($col, '<=', $to),
                    $from <= $to => $q->whereTime($col, '>=', $from)->whereTime($col, '<=', $to),
                    default => $q->where(fn ($w) => $w->whereTime($col, '>=', $from)->orWhereTime($col, '<=', $to)),
                };
            })
            // "Due today / overdue / delivered": for service invoices only, so the products branch
            // is removed from the union entirely instead of returning rows without a date. Nobody
            // is waiting for the delivery of cancelled and returned ones, and a delivered one
            // leaves "today" and "overdue" for its own slot — exactly as
            // DeliveryStatusEnum::forInvoice decides.
            ->when($deliveries, function ($q) use ($table, $type, $deliveries) {
                if ($type !== InvoiceTypeEnum::SERVICE) {
                    return $q->whereRaw('1 = 0');
                }

                return $q->whereNotIn("{$table}.status", [InvoiceStatusEnum::CANCELLED->value, InvoiceStatusEnum::RETURNED->value])
                    ->where(function ($any) use ($table, $deliveries) {
                        foreach ($deliveries as $delivery) {
                            $any->orWhere(fn ($one) => $delivery === 'delivered'
                                ? $one->whereNotNull("{$table}.delivered_at")
                                : $one->whereNotNull("{$table}.delivery_at")
                                    ->whereNull("{$table}.delivered_at")
                                    ->whereDate("{$table}.delivery_at", $delivery === 'today' ? '=' : '<', today()));
                        }
                    });
            })
            // The search is routed by the shape of the text instead of an "or" over all columns: an
            // invoice number in its format (INV-/SINV-) → its prefix only, so the unique index
            // works; digits → the invoice number or the customer's phone; letters → the employee's
            // or customer's name. The customer (Task 171) is resolved in the customers table first,
            // with Customer::matching telling name from phone.
            ->when($request->filled('search'), fn ($q) => $q->where(function ($q) use ($table, $request) {
                $search = trim($request->input('search'));

                if (preg_match('/^s?inv\b/i', $search)) {
                    $q->where("{$table}.invoice_number", 'like', $search.'%');
                } else {
                    preg_match('/\p{L}/u', $search)
                        ? $q->where('users.name', 'like', "%{$search}%")
                        : $q->where("{$table}.invoice_number", 'like', '%'.Customer::latinDigits($search).'%');
                    $q->orWhereIn("{$table}.customer_id", Customer::withTrashed()->matching($search)->select('id'));
                }
            }))
            ->select([
                "{$table}.id",
                "{$table}.invoice_number",
                "{$table}.total_amount",
                "{$table}.status",
                "{$table}.created_at",
                DB::raw("'{$type->value}' as type"),
                'customers.id as customer_id',
                'customers.full_name as customer_name',
                'customers.phone as customer_phone',
                'customers.tax_number as customer_tax_number',
                'users.name as employee_name',
                $serviceNameSelect,
                $lineMixSelect,
                "{$table}.user_id",
                'branches.name as branch_name',
                $cancellationSelect,
                $deliverySelect,
                $deliveredSelect,
                "{$table}.payment_method_id",
                'payment_methods.name as payment_method_name',
                'payment_methods.requires_attachment as payment_requires_attachment',
            ])
            ->selectSub($paidSub, 'paid_amount')
            ->selectSub($refundedSub, 'refunded_amount')
            ->selectSub($receiptSub, 'receipt_count')
            ->addSelect($pendingReturnSelect)
            ->addSelect($materialsSelect)
            ->selectSub($commissionSub, 'earned_commission');
    }
}
