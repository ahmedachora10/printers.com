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
use App\Models\ServiceInvoice;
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
     * خيار الحالة الجامع «غير مسددة (عليها متبقٍ)» — ليس حالةً في
     * InvoiceStatusEnum بل جمعُ الآجلة والمدفوعة جزئياً، وهو ما يبحث عنه
     * المحاسب فعلاً حين يسأل عمّا لم يُحصَّل بعد (تاسك 92).
     */
    private const STATUS_UNSETTLED = 'unsettled';

    /** تاسك 284 — «مرتجع جزئي»: ليس حالةً بل وسمٌ، بقاعدة القائمة: عليها مرتجعٌ ولم تصر «مرتجع». */
    private const STATUS_PARTIAL_REFUND = 'partial_refund';

    /** تاسك 147 — فلاتر آخر زيارة لقائمة الفواتير، يتنقّل بها «السابقة/التالية». */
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
                ->selectRaw('null as id, null as invoice_number, null as total_amount, null as status, null as created_at, null as type, null as customer_id, null as customer_name, null as customer_phone, null as customer_tax_number, null as employee_name, null as service_name, null as line_mix, null as user_id, null as branch_name, null as cancellation_reason, null as delivery_at, null as delivered_at, null as payment_method_id, null as payment_method_name, null as payment_requires_attachment, null as paid_amount, null as refunded_amount, null as receipt_count, null as pending_return_requests, null as materials_total');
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

        // تاسك 100: غير المقروء من المحادثة الداخلية، لصفوف الصفحة وحدها —
        // استعلامٌ واحد بعد الترقيم لا عمودٌ في الاتحاد. كل من يرى القائمة يرى
        // خيوط صفوفها: المراجعون فرعهم، والموظف فواتيره.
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
            // Only super-admins browse across branches, so only they get the picker.
            // دوالّ لا قيم: إعادة التحميل الجزئية من البحث والترقيم لا تطلبها فلا تُحسب.
            'branches' => fn () => $isSuperAdmin
                ? Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                : null,
            // خيارات الحالة من المصدر لا نسخةً يدوية في الواجهة — النسخة اليدوية
            // هي التي تخلّفت على «آجلة» بينما الخادم يسمّيها «غير مسددة» (تاسك 92).
            // ويتقدّمها خيارٌ جامع ليس حالةً في الـenum: كل ما على العميل متبقٍ.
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
            // تاسك 173: totals.materials للمراجعين وحدهم، ووجوده يُظهر عمود «تكلفة الخامات».
            'totals' => $this->listTotals($filtered, $this->listParam($request, 'status'), $user->roleName->seesInternalCosts()),
        ]);
    }

    /**
     * تاسك 169 — صفّ الإجمالي تحت القائمة: على كل ما طابق التصفية لا على الصفحة
     * الظاهرة. «المتبقي» بقاعدة InvoiceListResource::remainingAmount() نفسها.
     * الملغاة والمرتجعة لا تُجمع في «الإجمالي» إلا حين تكون من الحالات المختارة،
     * و«تكلفة الخامات» (تاسك 173) بالقاعدة نفسها.
     *
     * @param  list<string>  $statuses
     * @return array{total: float, remaining: float, materials?: float}
     */
    private function listTotals(Builder $filtered, array $statuses, bool $withMaterials): array
    {
        $cancelled = InvoiceStatusEnum::CANCELLED->value;
        $returned = InvoiceStatusEnum::RETURNED->value;
        $paid = InvoiceStatusEnum::PAID->value;
        // ما لا يُجمع: الملغاة والمرتجعة ما لم تُختارا — ومحشوّةٌ بـ'' لعدد المواضع الثابت.
        $skipped = array_pad(array_values(array_diff([$cancelled, $returned], $statuses)), 2, '');

        $row = (clone $filtered)->selectRaw(
            'COALESCE(SUM(CASE WHEN status IN (?, ?) THEN 0 ELSE total_amount END), 0) as total,
             COALESCE(SUM(CASE
                WHEN status IN (?, ?) THEN 0
                WHEN paid_amount > 0 THEN CASE WHEN total_amount > paid_amount THEN total_amount - paid_amount ELSE 0 END
                WHEN status = ? THEN 0
                ELSE total_amount END), 0) as remaining,
             COALESCE(SUM(CASE WHEN status IN (?, ?) THEN 0 ELSE materials_total END), 0) as materials',
            [...$skipped, $cancelled, $returned, $paid, ...$skipped],
        )->first();

        return [
            'total' => round((float) $row->total, 2),
            'remaining' => round((float) $row->remaining, 2),
            ...($withMaterials ? ['materials' => round((float) $row->materials, 2)] : []),
        ];
    }

    /**
     * فلترٌ متعدد الاختيار من نافذة التصفية: «3,7» ← ['3', '7']، وغيابه ← [].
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
     * تاسك 114 — [من، إلى] بصيغة H:i:s، أو null حين لا وقت. القيمة غير الصالحة
     * تُتجاهَل كما يُتجاهل أي فلترٍ فارغ. «إلى» شاملةٌ دقيقتَها كلَّها.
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
     * تاسك 99 — عمود «طريقة الدفع» لفاتورةٍ سُدّدت بدفعات: طرقُ دفعاتها لا
     * عمودُ الفاتورة (الفارغ غالباً)، كما في شاشتها وفي تقرير المبيعات. استعلامٌ
     * واحد لكل نوع على صفوف الصفحة وحدها، لا اتحادٌ أعقد.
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
     * قوائم التصفية (تاسك 92): موظفو الفرع، وطرق الدفع، وخدمات الفرع. كلّها
     * مقيَّدة بفرع المستخدم ما لم يكن سوبر أدمن — وإلا رأى مدير الفرع أسماء
     * موظفي فرعٍ آخر في قائمته.
     *
     * @return array<string, mixed>
     */
    private function filterOptions(bool $isSuperAdmin, ?int $branchId): array
    {
        $employees = DB::table('users')
            ->whereNull('users.deleted_at')
            ->when(! $isSuperAdmin, fn ($q) => $q->where('users.branch_id', $branchId))
            ->orderBy('users.name')
            // مدير الفرع فرعُه من branches.owner_id لا من عموده — كمُحوِّل User::branchId.
            ->get(['users.id', 'users.name', DB::raw(
                'COALESCE((SELECT b.id FROM branches b WHERE b.owner_id = users.id AND b.deleted_at IS NULL LIMIT 1), users.branch_id) AS branchId'
            )]);

        // الطرق العامة وما أضافه الفرع — نفس نطاق PaymentMethod::visibleToBranch
        // الذي تقرأه شاشة الفاتورة، فلا يفترق الفلتر عن مصدره.
        $paymentMethods = PaymentMethod::query()
            ->where('is_active', true)
            ->visibleToBranch($isSuperAdmin ? null : $branchId)
            ->orderBy('name')
            ->with('branches:id')
            ->get(['id', 'name'])
            ->map(fn (PaymentMethod $m) => ['id' => $m->id, 'name' => $m->name, 'branchIds' => $m->branchIds()]);

        // الخدمة تُصفّى بمعرّف branch_service لا باسمها النصّي: الاسم لقطةٌ على
        // السطر وقد يتكرّر بين الفروع والقوالب.
        // تاسك 101: للسوبر أدمن صفٌّ لكل فرع بالاسم نفسه — فيُلحق به اسم الفرع،
        // وإلا ظهر «طباعة جاهزة» مرّاتٍ بعدد الفروع بلا ما يميّزها في البحث.
        $services = DB::table('branch_services')
            ->join('service_templates', 'service_templates.id', '=', 'branch_services.service_template_id')
            ->leftJoin('branches', 'branches.id', '=', 'branch_services.branch_id')
            ->when(! $isSuperAdmin, fn ($q) => $q->where('branch_services.branch_id', $branchId))
            ->orderBy('service_templates.name')
            ->orderBy('branches.name')
            ->get(['branch_services.id', 'branch_services.branch_id', 'service_templates.name', 'branches.name as branch_name'])
            ->map(fn ($s) => [
                'id' => $s->id,
                // يُضيِّق به الفلترُ قائمةَ الخدمات على الفرع المختار.
                'branchId' => $s->branch_id,
                'name' => $isSuperAdmin && $s->branch_name ? "{$s->name} — {$s->branch_name}" : $s->name,
                // بعد اختيار الفرع تُعرض بلا لاحقة، فالفرع معروف.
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
            // بطاقة «الدفعات»: العربون وما تلاه، مع من سجّلها وبأي طريقة.
            // media يُحمَّل مسبقاً لأن receiptUrl() يقرأه لكل دفعة على حدة.
            'payments' => fn ($q) => $q->with(['recordedBy:id,name', 'media'])->oldest('paid_at'),
        ]);

        // طريقة الفاتورة ودفعاتها ومرتجعاتها غالباً واحدة — استعلامٌ واحد لها جميعاً.
        $owners = collect([$invoice])->concat($invoice->refunds)->concat($invoice->payments);
        $methods = PaymentMethod::query()
            ->whereIn('id', $owners->pluck('payment_method_id')->filter()->unique())
            ->get(['id', 'name'])
            ->keyBy('id');
        $owners->each(fn ($m) => $m->setRelation('paymentMethod', $methods->get($m->payment_method_id)));

        // تاسك 190: «تسليم مبلغ التوصيل» من الفاتورة — كما في كشف التوصيل، الذي
        // لا يعرض الملغاة والمرتجعة.
        $canSettleDeliveries = $invoice instanceof ServiceInvoice
            && ! in_array($invoice->status, [InvoiceStatusEnum::CANCELLED, InvoiceStatusEnum::RETURNED], true)
            && Gate::allows('settle', [DeliveryProvider::class, $invoice->branch_id]);

        // Product invoices carry a single agent on the row; service invoices list
        // several via the pivot, plus the per-line commission owners.
        if ($invoice instanceof ServiceInvoice) {
            $invoice->load('invoiceAgents', 'lines.lineAgents', 'cancelledBy:id,name', 'deliveredBy:id,name', 'shipments.provider:id,name,phone', 'shipments.zone:id,name', 'pendingShipments.provider:id,name', 'pendingShipments.zone:id,name', 'pendingShipments.requestedBy:id,name');

            // مناديب الفاتورة وأصحاب عمولة البنود غالباً الأشخاص أنفسهم — استعلامٌ
            // واحد لهم جميعاً بدل اثنين يجلبان الصفّ نفسه.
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

            // تاسك 112: المصروفات المربوطة — لمن يدير المصروفات (لا المندوب).
            // تاسك 254: والموظف صاحب الفاتورة يراها كلّها، قراءةً بلا مرفقات (السياسة لكل صفّ).
            if (Gate::allows('viewAny', Expense::class) || Gate::allows('request', [Expense::class, $invoice])) {
                $invoice->load(['expenses' => fn ($q) => $q->with(['category:id,name', 'media'])->oldest('date')]);
            }
        } else {
            $invoice->load('agent:id,name');
        }

        // تاسك 100: المحادثة الداخلية — لفاتورة الخدمات ولمن يراها وحده.
        $hasThread = $invoice instanceof ServiceInvoice && Gate::allows('viewMessages', $invoice);

        return Inertia::render('invoices/show', [
            'invoice' => new InvoiceResource($invoice),
            // خيارات طريقة الدفع لنافذة «تسجيل دفعة» — دفعة واحدة قد تُقبض بطريقة
            // غير التي أُصدرت بها الفاتورة. requiresAttachment تُملي على النافذة
            // إظهار حقل الإيصال وفرضه. داخل دالّة كي لا يُحسب مع كل استطلاع للخيط.
            'paymentMethodOptions' => fn () => $invoice->branch
                ? $invoice->branch->enabledPaymentMethods()
                    ->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'requiresAttachment' => (bool) $m->requires_attachment])
                    ->values()
                : [],
            // تاسك 99: تغيير الطريقة بعد الاعتماد يعيد كتابة نقد يومٍ مضى في
            // تقرير المبيعات، فأثرُه يُعرض على الفاتورة لا في السجلّ وحده.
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
            // تاسك 219: من قائمة الملاحظات يتنقّل على خيوطها لا على الفواتير.
            'neighbours' => fn () => $invoice instanceof ServiceInvoice && request('from') === 'messages'
                ? InvoiceMessageController::neighbourIds(Auth::user(), $invoice->id)
                : $this->neighbourIds(InvoiceTypeEnum::from($type), $invoice->id),
            // تاسك 149: «تسجيل مصروف» من فاتورة الخدمات — فئات فرع الفاتورة، والفرع
            // ثابتٌ عليها (السوبر أدمن يستلمه قائمةً من فرعٍ واحد).
            // تاسك 157: والموظف صاحبها يفتح النافذة نفسها «طلباً» يقبله المحاسب.
            'expenseForm' => $invoice instanceof ServiceInvoice && (Gate::allows('create', Expense::class) || Gate::allows('request', [Expense::class, $invoice]))
                ? fn () => [
                    'isRequest' => $isRequest = ! Gate::allows('create', Expense::class),
                    // تاسك 259: الموظف لا يرى الفئات — يختارها المحاسب عند قبول طلبه.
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
            // توصيلٌ بعد اعتماد الفاتورة: سائقو الفرع وشرائحه ودفتر عناوين العميل.
            'shipmentForm' => $invoice instanceof ServiceInvoice && Gate::allows('requestShipment', $invoice)
                ? fn () => [
                    'providers' => DeliveryProvider::posOptions($invoice->branch_id),
                    'zones' => DeliveryZone::posOptions($invoice->branch_id),
                    // عميل الفاتورة محمَّلٌ بأعمدةٍ مختارة أعلاه، فيُقرأ كاملاً مع دفتره.
                    'customer' => Customer::with('addresses')->find($invoice->customer_id)?->toPosArray($invoice->branch_id, null, false),
                    'canEditFee' => ! Auth::user()->roleName->isEmployee(),
                ]
                : null,
            'hasThread' => $hasThread,
            // مؤجَّلة: الصفحة لا تنتظرها، والاستطلاع يطلبها وحدها. وقراءتها تقدّم
            // موضع قراءة الناظر.
            'thread' => $hasThread
                ? Inertia::defer(fn () => $threadBuilder->handle($invoice, Auth::user()), 'thread')
                : null,
        ]);
    }

    /**
     * تاسك 95 — تحرير الملاحظة الداخلية بعد إصدار الفاتورة.
     *
     * تعليمات التنفيذ تتغيّر بعد الاعتماد أحياناً، وهي ليست رقماً مالياً فلا
     * تُغلق بإغلاق الفاتورة. يكتبها من يراها — المراجعون وصاحب الفاتورة — ولا
     * تمسّ مبلغاً ولا حالة، ويُسجَّل كل تغيير في سجلّ النشاط.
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
     * مرآةُ InvoiceResource::canEditInternalNotes — الصفّ يعرض الزرّ والخادم
     * هو من يقرّر. الملغاة والمرتجعة أُغلقت قصّتها.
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

        // الفواتير الملغاة لا تُطبع إطلاقاً
        abort_if($invoice->status === InvoiceStatusEnum::CANCELLED, 403, 'لا يمكن طباعة فاتورة ملغاة.');

        $invoice->load([
            'lines',
            'customer:id,full_name,phone,tax_number',
            'user:id,name',
            'paymentMethod:id,name',
            'branch',
            // العربون والمتبقي يُطبعان أسفل الإجمالي.
            'payments' => fn ($q) => $q->with('paymentMethod:id,name')->oldest('paid_at'),
        ]);

        if ($invoice instanceof ServiceInvoice) {
            $invoice->load('invoiceAgents.agent:id,name', 'lines.lineAgents.agent:id,name', 'shipments.provider:id,name,phone', 'shipments.zone:id,name');
        } else {
            $invoice->load('agent:id,name');
        }

        $format = $request->input('format') === 'thermal' ? 'thermal' : 'a4';

        // الفاتورة التي لم يُقبض منها شيء تُطبع كعرض سعر: مستند غير ضريبي، فلا يُرسل
        // معه أيٌّ من مقوّمات الفاتورة الضريبية — لا الرقم الضريبي للفرع ولا رمز
        // الاستجابة الضريبي. العربون سداد، فالمدفوعة جزئياً تحملهما على كامل قيمتها.
        $isQuotation = ! $invoice->status->isTaxDocument();

        // تاسك 94: أرقام التكلفة الداخلية (تكلفة الخامات، عمولة السطر، الشريحة)
        // لا تُطبع للعميل بحال ولأي دور — ولا يكفي إخفاؤها في المكوّن، فحمولة
        // Inertia تصل المتصفح كاملةً ويقرؤها من يفتح مصدر الصفحة. تُحجب على
        // الخادم كما يُحجب الرقم الضريبي في عرض السعر.
        $payload = (new InvoiceResource($invoice))->withoutInternalCosts()->toArray($request);

        if ($isQuotation) {
            $payload['branch']['taxNumber'] = null;
        }

        return Inertia::render('invoices/print', [
            'invoice' => $payload,
            'format' => $format,
            'zatcaQr' => $isQuotation ? null : $qrAction->handle($invoice),
        ]);
    }

    /**
     * تاسك 147 — الفاتورة السابقة/التالية من النوع نفسه، بنطاق قائمة الفواتير
     * وفلاترها كما تركها المستخدم: استعلامُ القائمة نفسه (buildTypeQuery)
     * بأعمدة المعرّف وحده، فلا يفترق التنقّل عن القائمة.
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
     * تاسك 150 — إشعار مرتجع. يُطبع لمن يطبع الفاتورة نفسها (سياسة عرضها ومجموعة
     * مسارات الطباعة)، والضريبة مستخرجة من المبلغ بنسبة الفاتورة.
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
            // رمز ZATCA بمبلغ المرتجع وضريبته — إشعارٌ دائن على فاتورة ضريبية.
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

        // Service invoices carry the actual service names on their lines; surface
        // them (comma-joined, distinct) so the list can show "بحوث، تصميم…" instead
        // of the generic type label. Product rows have no equivalent.
        $serviceNameSelect = $type === InvoiceTypeEnum::SERVICE
            ? DB::raw("(select group_concat(distinct service_name) from service_invoice_lines where service_invoice_lines.invoice_id = {$table}.id) as service_name")
            : DB::raw('null as service_name');

        // تاسك 280: سطور المنتجات المبيعة كخدمة ⇐ 'all' (كلّها) أو 'some' (مختلطة)، وإلا null.
        $lineMixSelect = $type === InvoiceTypeEnum::SERVICE
            ? DB::raw("(select case when min(bs.product_id is not null) = 1 then 'all' when max(bs.product_id is not null) = 1 then 'some' end from service_invoice_lines l left join branch_services bs on bs.id = l.branch_service_id where l.invoice_id = {$table}.id) as line_mix")
            : DB::raw('null as line_mix');

        // Only service invoices can be cancelled by a reviewer, so the column
        // exists on that table alone; the product branch of the union pads it.
        $cancellationSelect = $type === InvoiceTypeEnum::SERVICE
            ? "{$table}.cancellation_reason"
            : DB::raw('null as cancellation_reason');

        // موعد التسليم وختم التسليم الفعلي كلاهما خاص بفواتير الخدمات — فرع
        // المنتجات من الاتحاد يحشوهما.
        $deliverySelect = $type === InvoiceTypeEnum::SERVICE
            ? "{$table}.delivery_at"
            : DB::raw('null as delivery_at');

        $deliveredSelect = $type === InvoiceTypeEnum::SERVICE
            ? "{$table}.delivered_at"
            : DB::raw('null as delivered_at');

        // ما حُصِّل من الفاتورة عبر جدول الدفعات (عربون + دفعات لاحقة). الفاتورة
        // التي سُدِّدت عند البيع لا دفعات لها، فيُحسب عمود «المتبقي» في المورد من
        // الحالة نفسها. اسم الصنف كاملاً — لا morph map في المشروع، ويُربط
        // كمعامل لا كنص خام (الشرطة المائلة العكسية لا تُفلَت في SQLite).
        $paidSub = DB::table('invoice_payments')
            ->selectRaw('coalesce(sum(amount), 0)')
            ->where('invoice_payments.invoice_type', $type->modelClass())
            ->whereColumn('invoice_payments.invoice_id', "{$table}.id");

        // ما استُرجع من الفاتورة. المرتجع الجزئي لا يغيّر الحالة — الفاتورة تبقى
        // مدفوعة ومحتسبة في المبيعات — فهذا العمود هو ما يُظهر للمستخدم أنّ عليها
        // مرتجعاً، ويقابله وسم «مرتجع جزئي» في القائمة. المرتجع الكامل يقلب الحالة
        // إلى «مرتجع» فيغني عن الوسم.
        $refunds = DB::table('refunds')
            ->where('refunds.invoice_type', $type->modelClass())
            ->whereColumn('refunds.invoice_id', "{$table}.id")
            ->whereNull('refunds.deleted_at');
        $refundedSub = (clone $refunds)->selectRaw('coalesce(sum(amount), 0)');

        // إيصال التحويل يُرفق كوسائط على الفاتورة نفسها (HasReceiptMedia). عدُّه
        // هنا يُغني صفَّ القائمة عن تحميل الوسائط لكل فاتورة، ويسمح لزرّ الاعتماد
        // السريع بمعرفة الناقص قبل أن يُرسل طلباً يُرفض.
        $receiptSub = DB::table('media')
            ->selectRaw('count(*)')
            ->where('media.model_type', $type->modelClass())
            ->where('media.collection_name', 'receipt')
            ->whereColumn('media.model_id', "{$table}.id");

        // تاسك 148: طلب استرجاعٍ ينتظر المراجعة — للخدمات وحدها، وفرع المنتجات يحشوه.
        $pendingReturnSelect = $type === InvoiceTypeEnum::SERVICE
            ? DB::raw("(select count(*) from invoice_return_requests where invoice_return_requests.service_invoice_id = {$table}.id and invoice_return_requests.status = '".ReturnRequestStatusEnum::PENDING->value."') as pending_return_requests")
            : DB::raw('0 as pending_return_requests');

        // تاسك 173: تكلفة الخامات = مجموع materials_total على سطور الخدمة، الرقم
        // نفسه في سطر «الخامات» بصفحة الفاتورة. المنتجات لا خامات لها.
        $materialsSelect = $type === InvoiceTypeEnum::SERVICE
            ? DB::raw("(select coalesce(sum(materials_total), 0) from service_invoice_lines where service_invoice_lines.invoice_id = {$table}.id) as materials_total")
            : DB::raw('0 as materials_total');

        // الحقول المتعددة الاختيار تتحد داخل الحقل الواحد («أو») وتتراكب بين الحقول («و»).
        $deliveries = array_intersect($this->listParam($request, 'delivery'), ['today', 'overdue', 'delivered']);
        $statuses = $this->listParam($request, 'status');
        if (in_array(self::STATUS_UNSETTLED, $statuses, true)) {
            // «غير مسددة (عليها متبقٍ)»: خيارٌ جامع لا حالةٌ في الـenum.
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
            // طريقة الدفع عمودٌ على كلا الجدولين، فالوصلة واحدة لفرعَي الاتحاد.
            // تُعرض في القائمة (تاسك 88) ويُصفّى بها (تاسك 92).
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
            // منشئ الفاتورة — فلترٌ صريح بدل البحث النصّي في اسم الموظف.
            ->when($userIds, fn ($q) => $q->whereIn("{$table}.user_id", $userIds))
            // تاسك 99: بقاعدة تقرير المبيعات — فاتورةٌ سُدّدت بدفعات تُطابَق بطريقة
            // دفعاتها (وبطريقتها هي لدفعةٍ قديمة بلا طريقة)، وإلا بطريقتها. كانت
            // تُطابَق بعمود الفاتورة وحده، ففاتورة العربون بلا طريقةٍ عليه تهرب.
            ->when($methodIds, function ($q) use ($table, $type, $methodIds) {
                $payments = fn ($sub) => $sub->from('invoice_payments')
                    ->where('invoice_payments.invoice_type', $type->modelClass())
                    ->whereColumn('invoice_payments.invoice_id', "{$table}.id");

                return $q->where(fn ($w) => $w
                    ->where(fn ($own) => $own->whereIn("{$table}.payment_method_id", $methodIds)->whereNotExists($payments))
                    ->orWhereExists(fn ($sub) => $payments($sub)
                        ->whereIn(DB::raw("COALESCE(invoice_payments.payment_method_id, {$table}.payment_method_id)"), $methodIds)));
            })
            // نوع الخدمة يخصّ فواتير الخدمات وحدها، فاختياره يُقصي فرع المنتجات
            // من الاتحاد كاملاً — تماماً كما يفعل فلتر موعد التسليم أدناه.
            // أكثر من خدمة: الفاتورة التي فيها أيٌّ منها.
            ->when($serviceIds, function ($q) use ($table, $type, $serviceIds) {
                if ($type !== InvoiceTypeEnum::SERVICE) {
                    return $q->whereRaw('1 = 0');
                }

                return $q->whereExists(fn ($sub) => $sub->from('service_invoice_lines')
                    ->whereColumn('service_invoice_lines.invoice_id', "{$table}.id")
                    ->whereIn('service_invoice_lines.branch_service_id', $serviceIds));
            })
            // تاسك 196: وجهة عدّاد «طلبات التوصيل» في القائمة الجانبية.
            ->when($request->boolean('pending_shipments'), fn ($q) => $type === InvoiceTypeEnum::SERVICE
                ? $q->whereIn("{$table}.id", ServiceInvoice::query()->awaitingShipmentApproval()->select('id'))
                : $q->whereRaw('1 = 0'))
            // تاسك 207: الفواتير التي عليها ملاحظات داخلية — المحادثة للخدمات وحدها.
            ->when($request->input('messages') === 'any', fn ($q) => $type === InvoiceTypeEnum::SERVICE
                ? $q->whereExists(fn ($sub) => $sub->from('invoice_messages')
                    ->whereColumn('invoice_messages.service_invoice_id', "{$table}.id")
                    ->whereNull('invoice_messages.deleted_at')
                    ->where(InvoiceMessage::visibleTo(Auth::user())))
                : $q->whereRaw('1 = 0'))
            // مدى على العمود نفسه لا whereDate: DATE(created_at) يُعطّل فهرس (branch_id, created_at).
            ->when($request->filled('date_from'), fn ($q) => $q->where("{$table}.created_at", '>=', $request->input('date_from').' 00:00:00'))
            ->when($request->filled('date_to'), fn ($q) => $q->where("{$table}.created_at", '<=', $request->input('date_to').' 23:59:59'))
            // تاسك 114: ساعاتٌ من كل يومٍ في المدى (18:00–22:00 مثلاً)، على وقت الإنشاء
            // أي وقت حضور العميل. ونافذةٌ تعبر منتصف الليل (22:00–02:00) تصير «أو».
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
            // «تسليم اليوم / متأخر / تم التسليم»: يخص فواتير الخدمات وحدها، فيُقصى
            // فرع المنتجات من الاتحاد كاملاً بدل أن يُرجع صفوفاً بلا موعد. الملغاة
            // والمرتجعة لا ينتظر أحد تسليمها، والمُسلَّمة تغادر «اليوم» و«المتأخر»
            // إلى خانتها — تماماً كما تقرّر DeliveryStatusEnum::forInvoice.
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
            // البحث موجَّهٌ بشكل النصّ بدل «أو» على كل الأعمدة: رقم فاتورة بصيغته
            // (INV-/SINV-) ← بادئته وحدها فيعمل الفهرس الفريد؛ أرقام ← رقم الفاتورة
            // أو جوال العميل؛ حروف ← اسم الموظف أو العميل. والعميل (تاسك 171) يُحسم
            // في جدول العملاء أولاً، وCustomer::matching يفرّق بين الاسم والجوال.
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
            ->addSelect($materialsSelect);
    }
}
