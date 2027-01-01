<?php

namespace App\Http\Resources\Activity;

use App\Enums\InvoiceStatusEnum;
use App\Enums\ServicePricingTypeEnum;
use App\Enums\StockTransferStatusEnum;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DeliveryProvider;
use App\Models\DeliveryZone;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductInvoice;
use App\Models\ProductMaster;
use App\Models\ProductUnit;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\StockReconciliation;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

/**
 * Task 115: a single `activity_log` row in readable form — the actor, the Arabic sentence, the
 * affected record with its link if any, and the fields that changed (old ⇐ new).
 *
 * The sentence is derived, not written: approval, cancellation and return are all `updated` on the
 * model, so the presenter reads them from the `status` transition instead of adding a second write
 * to the save path — which also makes old logs read like new ones.
 */
class ActivityResource extends JsonResource
{
    /** @var Activity */
    public $resource;

    /** The log's sections as shown to the user. */
    public const LOG_LABELS = [
        'sales' => 'المبيعات',
        'invoices' => 'الفواتير',
        'expenses' => 'المصروفات',
        'customers' => 'العملاء',
        'customer' => 'العملاء',
        'inventory' => 'المخزون',
        'services' => 'الخدمات',
        'refunds' => 'المرتجعات',
        'shipping' => 'التوصيل',
        'incentives' => 'الحوافز والحسومات',
        'branches' => 'الفروع',
        'security' => 'الأمان',
        'deploy' => 'النشر',
    ];

    /** Descriptions written in English at their origin. */
    private const DESCRIPTIONS = [
        'created' => 'أنشأ',
        'updated' => 'عدّل',
        'deleted' => 'حذف',
        'restored' => 'استعاد',
        'started impersonation' => 'سجّل الدخول كمستخدم آخر',
        'stopped impersonation' => 'أنهى الدخول كمستخدم آخر',
        'updated internal notes' => 'عدّل الملاحظات الداخلية على',
        'updated own branch profile' => 'عدّل بيانات فرعه',
        'edited invoice message' => 'عدّل رسالةً على',
        'deleted invoice message' => 'حذف رسالةً من',
        'payment method changed' => 'غيّر طريقة الدفع على',
        'receipt deleted' => 'حذف إيصالاً من',
        'refund updated' => 'عدّل مرتجعاً على',
        'refund undone' => 'تراجع عن مرتجع على',
    ];

    /** The affected record's type in Arabic. */
    private const SUBJECT_TYPES = [
        ServiceInvoice::class => 'فاتورة خدمة',
        ProductInvoice::class => 'فاتورة منتجات',
        Expense::class => 'مصروف',
        Customer::class => 'عميل',
        CustomerAddress::class => 'عنوان عميل',
        User::class => 'مستخدم',
        Branch::class => 'فرع',
        Supplier::class => 'مورّد',
        PurchaseOrder::class => 'أمر شراء',
        PurchaseRequest::class => 'طلب شراء',
        Refund::class => 'مرتجع',
        StockReconciliation::class => 'جرد مخزون',
        DeliveryProvider::class => 'مزوّد توصيل',
        DeliveryZone::class => 'نطاق توصيل',
        Product::class => 'منتج',
        BranchService::class => 'خدمة فرع',
        ProductMaster::class => 'بطاقة رئيسية',
        StockTransfer::class => 'نقل مخزون',
    ];

    /**
     * Field names in Arabic. One map for all models: shared columns (`status`, `total_amount`,
     * `notes`…) mean the same wherever they appear.
     */
    private const FIELD_LABELS = [
        'invoice_number' => 'رقم الفاتورة',
        'status' => 'الحالة',
        'subtotal' => 'المجموع قبل الضريبة',
        'total_amount' => 'الإجمالي',
        'vat_amount' => 'الضريبة',
        'vat_pct' => 'نسبة الضريبة',
        'employee_commission' => 'عمولة الموظف',
        'materials_cost' => 'تكلفة الخامات',
        'coupon_discount' => 'خصم الكوبون',
        'agent_discount' => 'خصم المندوب',
        'tier_discount_amount' => 'خصم فئة الولاء',
        'points_redeemed' => 'النقاط المستبدلة',
        'points_discount' => 'قيمة النقاط',
        'manual_discount' => 'خصم إضافي',
        'shipping_fee' => 'رسوم التوصيل',
        'payment_method_id' => 'طريقة الدفع',
        'customer_id' => 'العميل',
        'branch_id' => 'الفرع',
        'user_id' => 'المستخدم',
        'paid_at' => 'تاريخ السداد',
        'delivery_at' => 'موعد التسليم',
        'delivered_at' => 'تاريخ التسليم',
        'cancellation_reason' => 'سبب الإلغاء',
        'notes' => 'ملاحظات العميل',
        'internal_notes' => 'ملاحظات داخلية',
        'name' => 'الاسم',
        'full_name' => 'الاسم',
        'phone' => 'الهاتف',
        'email' => 'البريد الإلكتروني',
        'is_active' => 'الحالة',
        'subscription_starts_at' => 'بداية الاشتراك',
        'subscription_ends_at' => 'نهاية الاشتراك',
        'subscription_grace_until' => 'مهلة الاشتراك حتى',
        'qty' => 'الكمية',
        'unit_price' => 'سعر الوحدة',
        'total' => 'الإجمالي',
        'date' => 'التاريخ',
        'paid_from' => 'مصدر الدفع',
        'expense_category_id' => 'فئة المصروف',
        'service_invoice_id' => 'الفاتورة المرتبطة',
        'invoices' => 'الفواتير المرتبطة',
        'bank_account_id' => 'الحساب البنكي',
        'supplier_name' => 'المورّد',
        'receipt_reference' => 'مرجع الإيصال',
        'approved_at' => 'الاعتماد',
        'amount' => 'المبلغ',
        'reason' => 'السبب',
        'tier' => 'فئة الولاء',
        'points_balance' => 'رصيد النقاط',
        'cumulative_spend' => 'الإنفاق التراكمي',
        'delivered_by' => 'سلّمها',
        'approved_by' => 'اعتمدها',
        'cancelled_by' => 'ألغاها',
        'company_name' => 'اسم الشركة',
        'customer_type' => 'نوع العميل',
        'sku' => 'الرمز',
        'selling_price' => 'سعر البيع',
        'cost_price' => 'سعر التكلفة',
        'max_selling_price' => 'أعلى سعر بيع',
        'min_selling_price' => 'أقل سعر بيع',
        'max_discount_pct' => 'أقصى خصم',
        'price_per_sqm' => 'سعر الخدمة',
        'base_commission_pct' => 'نسبة العمولة الأساسية',
        'credit_limit' => 'الحد الائتماني',
        'salary' => 'الراتب',
        'base_commission_pct' => 'نسبة العمولة',
        'messages_closed_at' => 'إغلاق المحادثة',
        'messages_closed_by' => 'أغلق المحادثة',
        'customer_address_id' => 'عنوان التسليم',
        'target_id' => 'الحساب المستهدف',
        'count' => 'العدد',
        'shortages' => 'نواقص الخامات',
        'lines' => 'السطور',
        'deducted_at' => 'تاريخ الحسم',
        'product_id' => 'المنتج',
        'product' => 'المنتج',
        'barcode' => 'الباركود',
        'category_id' => 'الفئة',
        'unit_id' => 'الوحدة',
        'purchase_unit_id' => 'وحدة الشراء',
        'purchase_unit_factor' => 'معامل وحدة الشراء',
        'pricing_type' => 'طريقة البيع',
        'min_stock_level' => 'الحد الأدنى للمخزون',
        'description' => 'الوصف',
        'deduct_materials' => 'خصم الخامات من العمولة',
        'product_sale_stopped_at' => 'إيقاف البيع في نقطة البيع',
        'rejection_reason' => 'سبب الرفض',
        'notice_number' => 'رقم إشعار المرتجع',
    ];

    /** Noise not shown among the differences. */
    private const HIDDEN_FIELDS = ['updated_at', 'created_at', 'deleted_at', 'password', 'remember_token'];

    /**
     * A manual log writes `old`/`new` flat without a field name — the description is what names
     * what changed: `description => [field, its label]`.
     */
    private const PAIR_FIELDS = [
        'payment method changed' => ['payment_method_id', 'طريقة الدفع'],
        'updated internal notes' => ['internal_notes', 'الملاحظات الداخلية'],
    ];

    /**
     * What calls for highlighting the row: money, status, payment method, customer balance, and
     * deletions. The other rows are not hidden — these are just read first in a review.
     */
    private const SENSITIVE_FIELDS = [
        'payment_method_id', 'status', 'total_amount', 'subtotal',
        'coupon_discount', 'agent_discount', 'tier_discount_amount', 'points_discount', 'manual_discount',
        'employee_commission', 'materials_cost', 'unit_price', 'total', 'amount',
        'points_balance', 'points_redeemed', 'cumulative_spend', 'tier', 'credit_limit',
        'salary', 'base_commission_pct', 'approved_at', 'vat_amount', 'shipping_fee',
    ];

    /** Names for ids, gathered per page: ['payment_method_id' => [2 => 'Cash']]. */
    private array $names = [];

    /** @param  array<string, array<int, string>>  $names */
    public function withNames(array $names): static
    {
        $this->names = $names;

        return $this;
    }

    /**
     * `properties` is cast to a Collection in Spatie, not an array — it is read as an array once
     * here, or every `is_array` check on it would fail silently.
     *
     * @return array<string, mixed>
     */
    private function properties(): array
    {
        $properties = $this->resource->properties;

        return $properties instanceof Collection ? $properties->all() : (array) $properties;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $activity = $this->resource;
        $changes = $this->changes();
        $details = $this->details();

        return [
            'id' => $activity->id,
            'logName' => $activity->log_name,
            'logLabel' => self::LOG_LABELS[$activity->log_name] ?? $activity->log_name,
            'action' => $this->action(),
            'causerId' => $activity->causer_id,
            'causerName' => $activity->causer?->name ?? 'النظام',
            'subjectType' => self::SUBJECT_TYPES[$activity->subject_type] ?? null,
            'subjectLabel' => $this->subjectLabel(),
            'subjectUrl' => $this->subjectUrl(),
            'date' => $activity->created_at?->format('Y-m-d'),
            'time' => $activity->created_at?->format('H:i'),
            'at' => $activity->created_at?->format('d/m/Y H:i'),
            'changes' => $changes,
            'details' => $details,
            'isSensitive' => $this->isSensitive($changes),
        ];
    }

    /**
     * Fields whose ids the presenter reads as names, and each name's source. Gathered in the
     * controller once per page (one query per type present), not per row.
     *
     * @var array<string, array{class-string<Model>, string}>
     */
    public const ID_FIELDS = [
        'payment_method_id' => [PaymentMethod::class, 'name'],
        'customer_id' => [Customer::class, 'full_name'],
        'branch_id' => [Branch::class, 'name'],
        'expense_category_id' => [ExpenseCategory::class, 'name'],
        'bank_account_id' => [BankAccount::class, 'name'],
        'supplier_id' => [Supplier::class, 'name'],
        'shipping_provider_id' => [DeliveryProvider::class, 'name'],
        'service_invoice_id' => [ServiceInvoice::class, 'invoice_number'],
        'invoice_id' => [ServiceInvoice::class, 'invoice_number'],
        'user_id' => [User::class, 'name'],
        'delivered_by' => [User::class, 'name'],
        'approved_by' => [User::class, 'name'],
        'cancelled_by' => [User::class, 'name'],
        'target_id' => [User::class, 'name'],
        'product_id' => [Product::class, 'name'],
        'category_id' => [ProductCategory::class, 'name'],
        'unit_id' => [ProductUnit::class, 'name'],
        'purchase_unit_id' => [ProductUnit::class, 'name'],
    ];

    /**
     * The sentence: the invoice status transition first (approval/cancellation/return), then the
     * translated description, then the description as written — manual logs are mostly Arabic
     * already.
     */
    private function action(): string
    {
        $properties = $this->properties();
        $to = $properties['attributes']['status'] ?? null;

        // Model differences alone: a manual log names its act by its description (a refund revision
        // that puts the invoice back to "paid" is not an approval).
        if ($this->isInvoice() && $this->resource->description === 'updated' && $to !== ($properties['old']['status'] ?? null)) {
            $verb = match (InvoiceStatusEnum::tryFrom((string) $to)) {
                InvoiceStatusEnum::PAID => 'اعتمد',
                InvoiceStatusEnum::CANCELLED => 'ألغى',
                InvoiceStatusEnum::RETURNED => 'أرجع',
                InvoiceStatusEnum::PARTIALLY_PAID => 'استلم دفعةً على',
                default => null,
            };

            if ($verb) {
                return $verb;
            }
        }

        return self::DESCRIPTIONS[$this->resource->description] ?? $this->resource->description;
    }

    private function isInvoice(): bool
    {
        return in_array($this->resource->subject_type, [ServiceInvoice::class, ProductInvoice::class], true);
    }

    /**
     * The affected record's name as the user knows it. A permanently deleted record is not loaded,
     * leaving just its type and id.
     */
    private function subjectLabel(): ?string
    {
        $subject = $this->resource->subject;

        if (! $subject) {
            return $this->resource->subject_id ? '#'.$this->resource->subject_id : null;
        }

        foreach (['invoice_number', 'po_number', 'transfer_number', 'full_name', 'name', 'name_ar'] as $field) {
            if (filled($subject->{$field} ?? null)) {
                return (string) $subject->{$field};
            }
        }

        return '#'.$subject->getKey();
    }

    /** The affected record's link — only for types that have a view screen. */
    private function subjectUrl(): ?string
    {
        $id = $this->resource->subject_id;

        if (! $id) {
            return null;
        }

        return match ($this->resource->subject_type) {
            ServiceInvoice::class => route('invoices.show', ['type' => 'service', 'id' => $id]),
            ProductInvoice::class => route('invoices.show', ['type' => 'product', 'id' => $id]),
            Customer::class => route('customers.show', $id),
            User::class => route('users.show', $id),
            Branch::class => route('branches.show', $id),
            PurchaseOrder::class => route('inventory.purchase-orders.show', $id),
            StockReconciliation::class => route('inventory.stock-reconciliations.show', $id),
            default => null,
        };
    }

    /**
     * What changed, in the three `properties` shapes the system writes:
     *
     * 1. The model: `old` and `attributes` are arrays. Models here log the whole `fillable`, not
     *    only what is dirty, so comparing the two is what separates change from sameness.
     * 2. The flat manual log: `old` and `new` are single values (payment method, internal notes) —
     *    named by the description.
     * 3. `from_x`/`to_x` pairs (a manual loyalty tier override).
     *
     * A creation has no differences — every field is new.
     *
     * @return list<array{field: string, label: string, old: string, new: string}>
     */
    private function changes(): array
    {
        $properties = $this->properties();
        $old = $properties['old'] ?? null;
        $new = $properties['attributes'] ?? null;

        if ($this->resource->event === 'created') {
            return [];
        }

        // (2) Two single values: the description is the field name.
        if (! is_array($new) && (isset($properties['new']) || isset($properties['old'])) && ! is_array($old)) {
            [$field, $label] = self::PAIR_FIELDS[$this->resource->description] ?? ['value', 'القيمة'];

            return [[
                'field' => $field,
                'label' => $label,
                // The value here is already a written name rather than an id, so it does not go
                // through the names map.
                'old' => $this->display('', $old),
                'new' => $this->display('', $properties['new'] ?? null),
            ]];
        }

        $changes = [];

        // (3) from_x ⇐ to_x.
        foreach ($properties as $key => $value) {
            if (! str_starts_with((string) $key, 'from_') || ! array_key_exists('to_'.substr((string) $key, 5), $properties)) {
                continue;
            }

            $field = substr((string) $key, 5);
            $changes[] = [
                'field' => $field,
                'label' => self::FIELD_LABELS[$field] ?? $field,
                'old' => $this->display($field, $value),
                'new' => $this->display($field, $properties['to_'.$field]),
            ];
        }

        // (1) Model differences.
        foreach (is_array($new) ? $new : [] as $field => $value) {
            if (in_array($field, self::HIDDEN_FIELDS, true)) {
                continue;
            }

            $before = is_array($old) ? ($old[$field] ?? null) : null;

            if ($this->display($field, $before) === $this->display($field, $value)) {
                continue;
            }

            $changes[] = [
                'field' => $field,
                'label' => self::FIELD_LABELS[$field] ?? $field,
                'old' => $this->display($field, $before),
                'new' => $this->display($field, $value),
            ];
        }

        return $changes;
    }

    /**
     * Whatever else is in `properties` with no old counterpart — the deleted deduction's amount,
     * the number of approved expenses, the reason for the action. Shown as lines below the
     * differences instead of being lost: a row without details is what the client complained about.
     *
     * @return list<array{label: string, value: string}>
     */
    private function details(): array
    {
        $properties = $this->properties();

        if ($properties === []) {
            return [];
        }

        $details = [];

        foreach ($properties as $key => $value) {
            $key = (string) $key;

            // What the differences already consumed, and what means nothing to the reader. The
            // product id repeats when its name is written with it (converting a service to a
            // product).
            if (in_array($key, ['attributes', 'old', 'new', 'payment_id', 'impersonator_id'], true)
                || ($key === 'product_id' && isset($properties['product']))
                || str_starts_with($key, 'from_')
                || str_starts_with($key, 'to_')) {
                continue;
            }

            $details[] = [
                'label' => self::FIELD_LABELS[$key] ?? $key,
                'value' => is_array($value) ? count($value).' عنصر' : $this->display($key, $value),
            ];
        }

        return $details;
    }

    /**
     * @param  list<array{field: string, label: string, old: string, new: string}>  $changes
     */
    private function isSensitive(array $changes): bool
    {
        // Signing in and out is daily routine; what is sensitive in the security log is
        // impersonation.
        if ($this->resource->event === 'deleted'
            || ($this->resource->log_name === 'security' && ! in_array($this->resource->description, ['تسجيل الدخول', 'تسجيل الخروج'], true))) {
            return true;
        }

        foreach ($changes as $change) {
            if (in_array($change['field'], self::SENSITIVE_FIELDS, true)) {
                return true;
            }
        }

        return false;
    }

    /** A displayed value: a status by its label, a boolean as yes/no, and an empty one as a dash. */
    private function display(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        if (is_bool($value)) {
            return $value ? 'نعم' : 'لا';
        }

        if ($field === 'status' && is_string($value)) {
            $enum = $this->resource->subject_type === StockTransfer::class ? StockTransferStatusEnum::class : InvoiceStatusEnum::class;

            return $enum::tryFrom($value)?->label() ?? $value;
        }

        if ($field === 'pricing_type' && is_string($value)) {
            return ServicePricingTypeEnum::tryFrom($value)?->label() ?? $value;
        }

        if ($field === 'is_active') {
            return $value ? 'نشط' : 'غير نشط';
        }

        // An id by its name: names are gathered for the whole page, so there is no query here. A
        // permanently deleted one has no name and keeps its number.
        if (isset($this->names[$field]) && is_numeric($value)) {
            return $this->names[$field][(int) $value] ?? '#'.$value;
        }

        // Dates are stored as ISO; they are read as d/m/Y, with the time if it is a timestamp.
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}([ T]|$)/', $value)) {
            // Timestamps in `properties` are stored as raw UTC, unlike `created_at`, which goes
            // through the model's conversion — so they are unified to the display timezone.
            $date = Carbon::parse($value)->timezone(config('app.timezone'));

            return $date->format($date->isStartOfDay() ? 'd/m/Y' : 'd/m/Y H:i');
        }

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE) ?: '—';
        }

        return (string) $value;
    }
}
