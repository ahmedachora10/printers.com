<?php

namespace App\Http\Middleware;

use App\Enums\InvoiceStatusEnum;
use App\Enums\PurchaseRequestStatusEnum;
use App\Enums\QuotationStatusEnum;
use App\Enums\ReturnRequestStatusEnum;
use App\Enums\Roles;
use App\Http\Controllers\InvoiceMessageController;
use App\Models\Expense;
use App\Models\InvoiceMessage;
use App\Models\InvoiceReturnRequest;
use App\Models\PurchaseRequest;
use App\Models\Quotation;
use App\Models\ServiceInvoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        return array_merge(parent::share($request), [
            ...parent::share($request),
            'name' => config('app.name'),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'auth' => [
                'user' => $request->user(),
                'role' => $request->user()?->roleName,
                'sidebarItems' => $this->getSidebarItems($request),
                'branch' => $this->branch($request),
                'impersonating' => $request->session()->has('impersonator_id')
                    ? ['active' => true, 'viewingName' => $request->user()?->name]
                    : null,
            ],
            'notifications' => fn () => $this->notifications($request),
            'pendingCounts' => fn () => $this->pendingCounts($request),
            'success' => $request->session()->get('success'),
            'error' => $request->session()->get('error'),
        ]);
    }

    /**
     * The branch this user works out of, so the app can wear its identity
     * instead of the generic one. Null for a super-admin, who belongs to no
     * single branch, and for a branch that never uploaded a logo.
     *
     * `subscription` (task 228) feeds the expiry banner for every branch user and
     * the branch-admin's dashboard counter; null when no end date is set.
     *
     * @return array{name: string, logoUrl: string|null, subscription: array<string, mixed>|null}|null
     */
    private function branch(Request $request): ?array
    {
        // workBranch() resolves a branch-admin through branches.owner_id, so
        // this covers managers as well as ordinary branch staff — and memoises
        // the row, so a page that also needs the branch does not re-fetch it.
        $branch = $request->user()?->workBranch();

        if ($branch === null) {
            return null;
        }

        return [
            'name' => $branch->name,
            'logoUrl' => $branch->logoUrl(),
            // Agents span branches and are never restricted (see EnsureBranchSubscriptionActive).
            'subscription' => $branch->subscription_ends_at && ! $request->user()->roleName?->isAgent() ? [
                'state' => $branch->subscriptionState(),
                'endsAt' => $branch->subscription_ends_at->toDateString(),
                'graceUntil' => $branch->subscription_grace_until?->toDateString(),
                'daysLeft' => $branch->subscriptionDaysLeft(),
            ] : null,
        ];
    }

    /**
     * Unread count + the most recent notifications for the header bell. Lazy so
     * `usePoll`/partial reloads can refresh only this key.
     *
     * @return array{unreadCount: int, items: array<int, array<string, mixed>>}
     */
    private function notifications(Request $request): array
    {
        $user = $request->user();

        if (! $user) {
            return ['unreadCount' => 0, 'items' => []];
        }

        $items = $user->notifications()->latest()->limit(10)->get()->map(fn ($n) => [
            'id' => $n->id,
            'type' => $n->data['type'] ?? 'general',
            'title' => $n->data['title'] ?? '',
            'body' => $n->data['body'] ?? '',
            'url' => $n->data['url'] ?? null,
            'icon' => $n->data['icon'] ?? 'Bell',
            'isRead' => $n->read_at !== null,
            'timeAgo' => $n->created_at?->diffForHumans(),
        ])->all();

        return [
            'unreadCount' => $user->unreadNotifications()->count(),
            'items' => $items,
        ];
    }

    /**
     * تاسك 196 — عدّادات الطوابير المعلّقة على القائمة الجانبية، لمن يقرّر فيها
     * وحده (مراجع الحسابات يطّلع ولا يقرّر، فلا يُلاحَق بعدّاد). كسولٌ ليُحدَّث
     * مع استطلاع الجرس. المفاتيح هي `pending.key` على بنود القائمة.
     *
     * @return array<string, int>
     */
    private function pendingCounts(Request $request): array
    {
        $user = $request->user();

        if (! $user) {
            return [];
        }

        // تاسك 222: خيوط الملاحظات غير المقروءة — لكل من يرى قائمتها، الموظف ضمناً.
        $notes = InvoiceMessageController::seesList($user) ? [
            'unreadMessages' => InvoiceMessage::query()->listedFor($user)->withReadPointer($user)
                ->whereRaw(InvoiceMessage::UNREAD_SQL, [$user->id])
                ->distinct()
                ->count('invoice_messages.service_invoice_id'),
        ] : [];

        if (! Gate::forUser($user)->allows('review', ServiceInvoice::class)) {
            return $notes;
        }

        $isSuperAdmin = $user->roleName->isSuperAdmin();
        $inBranch = fn (Builder $q) => $q->when(! $isSuperAdmin, fn ($q) => $q->where('branch_id', $user->branchId));

        $counts = [
            ...$notes,
            'reviewQueue' => $inBranch(ServiceInvoice::query()->where('status', InvoiceStatusEnum::DUE))->count(),
            'returnRequests' => $inBranch(InvoiceReturnRequest::query()->where('status', ReturnRequestStatusEnum::PENDING))->count(),
            'shipmentRequests' => $inBranch(ServiceInvoice::query()->awaitingShipmentApproval())->count(),
            'expenseRequests' => $inBranch(Expense::query()->whereNotNull('requested_by')->whereNull('accepted_at'))->count(),
            // عروضٌ أُرسلت للعميل ولم يردّ بعد — متابعةٌ لا قرار.
            'quotationsPending' => $inBranch(Quotation::query()->where('status', QuotationStatusEnum::PENDING))->count(),
        ];

        // طلبات الشراء يقرّر فيها المدير وحده (PurchaseRequestPolicy::decide).
        if ($isSuperAdmin || $user->roleName->isBranchAdmin()) {
            $counts['purchaseRequests'] = $inBranch(PurchaseRequest::query()->where('status', PurchaseRequestStatusEnum::PENDING))->count();
        }

        return $counts;
    }

    // sidebar items for each role
    /** @return array<int, array{label: string|null, icon: string|null, items: array<int, array<string, mixed>>}> */
    private function getSidebarItems(Request $request): array
    {

        $userRole = $request->user()?->roleName;

        if (! $userRole) {
            return [];
        }

        // Ordered group definitions. Key => [label, parent icon]. 'main' has a
        // null label and renders flat at the top (no dropdown); every other
        // group renders as a collapsible dropdown whose header carries the icon.
        // Items are bucketed into these in this order; any group with no visible
        // items (after role filtering) is dropped.
        $groups = [
            'main' => ['label' => null, 'icon' => null],
            'sales' => ['label' => 'المبيعات', 'icon' => 'ShoppingCart'],
            'crm' => ['label' => 'العملاء والمناديب', 'icon' => 'Users'],
            'inventory' => ['label' => 'المخزون', 'icon' => 'Package'],
            'finance' => ['label' => 'المالية', 'icon' => 'Wallet'],
            'reports' => ['label' => 'التقارير', 'icon' => 'ChartPie'],
            'admin' => ['label' => 'الإدارة', 'icon' => 'Settings'],
        ];

        $items = [
            [
                'title' => 'لوحة التحكم',
                'url' => route('dashboard'),
                'icon' => 'LayoutGrid',
                'group' => 'main',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            [
                'title' => 'بوابة المندوب',
                'url' => route('agent-portal.index'),
                'icon' => 'Handshake',
                'group' => 'main',
                'role' => [Roles::AGENT],
            ],
            // ---- Sales & Invoices ----
            [
                'title' => 'نقطة البيع',
                'url' => route('pos.product.create'),
                'icon' => 'ShoppingCart',
                'group' => 'sales',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT],
            ],
            [
                'title' => 'فاتورة خدمة',
                'url' => route('pos.service.create'),
                'icon' => 'ShoppingCart',
                'group' => 'sales',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::EMPLOYEE],
            ],
            [
                'title' => 'فاتورة سريعة',
                'url' => route('pos.service.quick'),
                'icon' => 'Zap',
                'group' => 'sales',
                'role' => [Roles::EMPLOYEE],
            ],
            [
                'title' => 'الفواتير',
                'url' => route('invoices.index'),
                'icon' => 'FileText',
                'group' => 'sales',
                // طلبات التوصيل لا شاشة لها — تُعتمد من صفحة الفاتورة.
                'pending' => ['key' => 'shipmentRequests', 'url' => route('invoices.index', ['pending_shipments' => 1])],
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT, Roles::EMPLOYEE, Roles::AUDITOR],
            ],
            [
                // ليست شاشة مستقلة: فلترٌ على قائمة الفواتير، والاعتماد والإلغاء
                // من صفحة كل فاتورة.
                'title' => 'فواتير بانتظار الاعتماد',
                'url' => route('invoices.index', ['type' => 'service', 'status' => 'due']),
                'icon' => 'ClipboardCheck',
                'group' => 'sales',
                'pending' => ['key' => 'reviewQueue'],
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT, Roles::AUDITOR],
            ],
            [
                // تاسك 209 — الملاحظات الداخلية وحدها، من كل الفواتير.
                'title' => 'الملاحظات الداخلية',
                'url' => route('invoices.messages.index'),
                'icon' => 'MessageSquare',
                'group' => 'sales',
                'pending' => ['key' => 'unreadMessages', 'url' => route('invoices.messages.index', ['read' => 'unread'])],
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT, Roles::EMPLOYEE],
            ],
            [
                'title' => 'عروض الأسعار',
                'url' => route('quotations.index'),
                'icon' => 'ClipboardList',
                'group' => 'sales',
                'pending' => ['key' => 'quotationsPending'],
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT, Roles::EMPLOYEE, Roles::AUDITOR],
            ],
            [
                // Read-only reference list — everyone who quotes or invoices
                // a customer needs it, employees included.
                'title' => 'قائمة الأسعار',
                'url' => route('services.price-list'),
                'icon' => 'Tags',
                'group' => 'sales',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT, Roles::EMPLOYEE, Roles::AUDITOR],
            ],
            [
                'title' => 'المرتجعات',
                'url' => route('refunds.index'),
                'icon' => 'Undo2',
                'group' => 'sales',
                'pending' => ['key' => 'returnRequests', 'url' => route('refunds.requests.index')],
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT, Roles::AUDITOR],
            ],
            // ---- Customers & Agents ----
            // العملاء والمناديب خارج نطاق المحاسب (تاسك 40)، وصرف عمولاتهم من
            // نصيبه (تاسك 41) — تبادلٌ مقصود لا سهو.
            [
                'title' => 'العملاء',
                'url' => route('customers.index'),
                'icon' => 'User',
                'group' => 'crm',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            [
                'title' => 'المناديب',
                'url' => route('agents.index'),
                'icon' => 'Handshake',
                'group' => 'crm',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            [
                'title' => 'مدفوعات المناديب',
                'url' => route('agent-payments.index'),
                'icon' => 'Wallet',
                'group' => 'crm',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT],
            ],
            [
                'title' => 'برنامج الولاء',
                'url' => route('loyalty.index'),
                'icon' => 'Award',
                'group' => 'crm',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            // ---- Inventory & Procurement ----
            [
                'title' => 'المنتجات',
                'url' => route('inventory.products.index'),
                'icon' => 'Package',
                'group' => 'inventory',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            [
                // أجوبة 10 ديسمبر: بطاقة المنتج المشتركة بين الفروع.
                'title' => 'البطاقات الرئيسية',
                'url' => route('inventory.product-masters.index'),
                'icon' => 'Boxes',
                'group' => 'inventory',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            [
                'title' => 'النقل بين الفروع',
                'url' => route('inventory.stock-transfers.index'),
                'icon' => 'Shuffle',
                'group' => 'inventory',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT],
            ],
            [
                'title' => 'فئات المنتجات',
                'url' => route('product-categories.index'),
                'icon' => 'FolderKanban',
                'group' => 'inventory',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            [
                'title' => 'تحركات المخزون',
                'url' => route('inventory.stock-movements.index'),
                'icon' => 'ArrowLeftRight',
                'group' => 'inventory',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT],
            ],
            [
                'title' => 'الموردون',
                'url' => route('inventory.suppliers.index'),
                'icon' => 'Truck',
                'group' => 'inventory',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT],
            ],
            [
                'title' => 'أوامر الشراء',
                'url' => route('inventory.purchase-orders.index'),
                'icon' => 'ClipboardList',
                'group' => 'inventory',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT],
            ],
            [
                // Internal purchase requests: everyone in the branch can file
                // one, so the entry is visible to employees too.
                'title' => 'طلبات الشراء',
                'url' => route('purchase-requests.index'),
                'icon' => 'ShoppingBasket',
                'group' => 'inventory',
                // بلا فلتر حالة: الطلب المعتمَد يبقى ظاهراً بحالته الجديدة.
                'pending' => ['key' => 'purchaseRequests'],
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT, Roles::EMPLOYEE],
            ],
            [
                'title' => 'جرد المخزون',
                'url' => route('inventory.stock-reconciliations.index'),
                'icon' => 'ClipboardCheck',
                'group' => 'inventory',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT],
            ],
            // ---- Finance & Commissions ----
            [
                'title' => 'العمولات',
                'url' => route('commissions.index'),
                'icon' => 'Wallet',
                'group' => 'finance',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            [
                'title' => 'المصروفات',
                'url' => route('expenses.index'),
                'icon' => 'Receipt',
                'group' => 'finance',
                // range=all: الشاشة تفتح على اليوم، والطلب قد يكون من أمس.
                // بلا فلتر اعتماد: المصروف المعتمَد يبقى ظاهراً بحالته الجديدة.
                'pending' => ['key' => 'expenseRequests', 'url' => route('expenses.index', ['range' => 'all'])],
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT],
            ],
            [
                // تاسك 121 — بعد المصروفات بنصّ العميل.
                'title' => 'مطابقة الحسابات',
                'url' => route('finance.reconciliation.index'),
                'icon' => 'Scale',
                'group' => 'finance',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT],
            ],
            [
                'title' => 'فئات المصروفات',
                'url' => route('expense-categories.index'),
                'icon' => 'FolderKanban',
                'group' => 'finance',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            [
                'title' => 'الكوبونات',
                'url' => route('coupons.index'),
                'icon' => 'Ticket',
                'group' => 'finance',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            [
                // تاسك 93 — السائقون وشرائح أسعار التوصيل.
                'title' => 'التوصيل',
                'url' => route('shipping.index'),
                'icon' => 'Bike',
                'group' => 'finance',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            [
                'title' => 'الحوافز والمكافآت',
                'url' => route('incentives.index'),
                'icon' => 'Trophy',
                'group' => 'finance',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            // وجه الموظف من البند نفسه — شاشةٌ للقراءة لا للإدارة.
            [
                'title' => 'حوافزي وحسوماتي',
                'url' => route('my-incentives.index'),
                'icon' => 'Trophy',
                'group' => 'finance',
                'role' => [Roles::EMPLOYEE],
            ],
            // ---- Reports & Analytics ----
            [
                'title' => 'تقرير المبيعات',
                'url' => route('reports.sales'),
                'icon' => 'TrendingUp',
                'group' => 'reports',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT, Roles::AUDITOR],
            ],
            [
                'title' => 'تقرير العمولات',
                'url' => route('reports.commissions'),
                'icon' => 'FileText',
                'group' => 'reports',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::EMPLOYEE, Roles::AUDITOR],
            ],
            [
                'title' => 'عمولات المناديب',
                'url' => route('reports.agent-commissions'),
                'icon' => 'Handshake',
                'group' => 'reports',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::AUDITOR],
            ],
            [
                'title' => 'تقرير المصروفات',
                'url' => route('reports.expenses'),
                'icon' => 'Receipt',
                'group' => 'reports',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT, Roles::AUDITOR],
            ],
            [
                'title' => 'استهلاك الخامات',
                'url' => route('reports.materials'),
                'icon' => 'Boxes',
                'group' => 'reports',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT, Roles::AUDITOR],
            ],
            [
                // تاسك 146 — مبالغ أجهزة الشبكة حسب الجهاز ونوع البطاقة.
                'title' => 'مبالغ الشبكة',
                'url' => route('reports.network'),
                'icon' => 'CreditCard',
                'group' => 'reports',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT, Roles::AUDITOR],
            ],
            [
                'title' => 'الحوافز والخصومات',
                'url' => route('reports.incentives'),
                'icon' => 'Trophy',
                'group' => 'reports',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::AUDITOR],
            ],
            [
                // تاسك 93 — كشف توصيلات اليوم لكل سائق. في مجموعة التقارير
                // لأنه قراءةٌ ومتابعة، لا شاشةَ إدارةٍ كإدارة السائقين.
                // تاسك 127: والمحاسب معهم — يقرأ الكشف ولا يسوّي.
                'title' => 'كشف التوصيل',
                'url' => route('shipping.deliveries'),
                'icon' => 'Bike',
                'group' => 'reports',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT, Roles::AUDITOR],
            ],
            [
                'title' => 'التقرير اليومي',
                'url' => route('reports.daily'),
                'icon' => 'CalendarDays',
                'group' => 'reports',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT, Roles::AUDITOR],
            ],
            [
                'title' => 'التحليلات المتقدمة',
                'url' => route('analytics.index'),
                'icon' => 'ChartPie',
                'group' => 'reports',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT, Roles::AUDITOR],
            ],
            // ---- Admin & Setup ----
            [
                'title' => 'المدن',
                'url' => route('cities.index'),
                'icon' => 'LayoutGrid',
                'group' => 'admin',
                'role' => [Roles::SUPER_ADMIN],
            ],
            [
                'title' => 'الفروع',
                'url' => route('branches.index'),
                'icon' => 'GitBranch',
                'group' => 'admin',
                'role' => [Roles::SUPER_ADMIN],
            ],
            [
                'title' => 'المستخدمون',
                'url' => route('users.index'),
                'icon' => 'Users',
                'group' => 'admin',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            [
                'title' => 'الخدمات',
                'url' => $userRole->isSuperAdmin() ? route('service-templates.index') : route('branch-services.index'),
                'icon' => 'ServerIcon',
                'group' => 'admin',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            [
                // تاسك 47: مدير الفرع يدخل الدليل ليسعّر فرعه — الشجرة عنده
                // للقراءة والأسعار وحدها قابلة للتحرير.
                'title' => 'دليل الخدمات',
                'url' => route('admin.catalogue.categories.index'),
                'icon' => 'BookOpen',
                'group' => 'admin',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            [
                // تاسك 115: سجلّ حركة العمليات — من فعل ماذا ومتى.
                'title' => 'سجل النشاط',
                'url' => route('activity-log.index'),
                'icon' => 'History',
                'group' => 'admin',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
            [
                'title' => 'الإشعارات',
                'url' => route('notifications.index'),
                'icon' => 'Bell',
                'group' => 'admin',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN, Roles::ACCOUNTANT, Roles::EMPLOYEE, Roles::AGENT],
            ],
            [
                'title' => 'الاعدادات',
                'url' => route('app-settings.index'),
                'icon' => 'Settings',
                'group' => 'admin',
                'role' => [Roles::SUPER_ADMIN, Roles::BRANCH_ADMIN],
            ],
        ];

        // شاشة النشر ليست جزءاً من المنتج: تظهر حين تُرفع رايتها فقط، وإلا
        // فمسارها 404 ولا معنى لبندٍ يقود إلى العدم.
        if (config('deploy.ui.enabled')) {
            $items[] = [
                'title' => 'النشر',
                'url' => route('deployment.index'),
                'icon' => 'ServerIcon',
                'group' => 'admin',
                'role' => [Roles::SUPER_ADMIN],
            ];
        }

        // Keep only items visible to this role, stripped of the internal keys. A
        // staff member who is also an agent gets the agent items on top.
        $isAgent = $request->user()->isAgent();
        $visible = array_map(
            fn ($item) => array_diff_key($item, ['role' => null, 'group' => null]) + ['group' => $item['group']],
            array_filter($items, fn ($item) => in_array($userRole, $item['role']) || ($isAgent && in_array(Roles::AGENT, $item['role'])))
        );

        // Bucket into the defined group order, dropping empty groups.
        $result = [];
        foreach ($groups as $key => $group) {
            $groupItems = array_values(array_map(
                fn ($item) => array_diff_key($item, ['group' => null]),
                array_filter($visible, fn ($item) => $item['group'] === $key)
            ));

            if ($groupItems !== []) {
                $result[] = [
                    'label' => $group['label'],
                    'icon' => $group['icon'],
                    'items' => $groupItems,
                ];
            }
        }

        return $result;
    }
}
