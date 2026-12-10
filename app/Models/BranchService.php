<?php

namespace App\Models;

use App\Enums\ServicePricingTypeEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class BranchService extends Pivot
{
    use LogsActivity;

    /** سجل إعدادات البيع والعمولة الأساسية والسعر — كالمنتج (أجوبة العميل، ملاحظة 5). */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('services');
    }

    protected $table = 'branch_services';

    protected $fillable = [
        'branch_id',
        'service_template_id',
        'product_id',
        'product_sale_stopped_at',
        'base_commission_pct',
        'max_discount_pct',
        'max_selling_price',
        'min_selling_price',
        'pricing_type',
        'price_per_sqm',
        'price_tiers',
        'agent_commission_per_sqm',
        'note_examples',
        'is_tahazir',
        'has_materials',
        'materials_cost',
        'is_active',
    ];

    protected $casts = [
        'base_commission_pct' => 'decimal:2',
        'max_discount_pct' => 'decimal:2',
        'max_selling_price' => 'decimal:2',
        'min_selling_price' => 'decimal:2',
        'pricing_type' => ServicePricingTypeEnum::class,
        'price_per_sqm' => 'decimal:2',
        'agent_commission_per_sqm' => 'decimal:2',
        'note_examples' => 'array',
        // تاسك 241: [{to, price, min_price, max_price}] — App\Support\PriceTiers.
        'price_tiers' => 'array',
        'is_tahazir' => 'boolean',
        'has_materials' => 'boolean',
        'materials_cost' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    /**
     * تاسك 116 — الخدمة قابلةٌ للبيع بشرطين معاً: صفُّ الفرع نشط **و**قالبها
     * نشطٌ عند مدير النظام. فتعطيل القالب قاطعٌ علويّ على كل الفروع، وحالة كل
     * فرعٍ باقيةٌ تحته كما هي — فإعادة التفعيل تُرجع كل فرعٍ إلى ما كان عليه
     * بلا جدول «حالة سابقة» ولا ترحيل ولا دهسٍ لبيانات.
     *
     * والشرط هنا لا في عملية التعطيل، فيسري على أي خدمة تُضاف مستقبلاً.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeSellable(Builder $query): void
    {
        $query
            ->where('branch_services.is_active', true)
            ->whereRelation('serviceTemplate', 'service_templates.is_active', true);
    }

    /**
     * فلاتر شاشة خدمات الفرع — تقرؤها الشاشة والتصدير معاً.
     *
     * @param  Builder<$this>  $query
     * @param  array<string, mixed>  $filters
     */
    public function scopeFilteredBy(Builder $query, array $filters): void
    {
        $query
            ->when(filled($filters['search'] ?? null), fn ($q) => $q->whereHas(
                'serviceTemplate',
                fn ($q) => $q->where('name', 'like', '%'.$filters['search'].'%'),
            ))
            ->when(filled($filters['status'] ?? null), fn ($q) => $q->where('branch_services.is_active', (bool) $filters['status']));
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<ServiceTemplate, $this> */
    public function serviceTemplate(): BelongsTo
    {
        return $this->belongsTo(ServiceTemplate::class);
    }

    /**
     * المنتج المبيع كخدمة — سعر هذه الخدمة وتكلفتها وحالتها تُقرأ منه
     * (SellProductAsServiceAction). null لخدمةٍ عادية.
     *
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    // ملاحظة لكل علاقة hasMany هنا: هذا الموديل Pivot، و`AsPivot::getForeignKey()`
    // يعيد خاصية الـpivot الفارغة لا `branch_service_id` — فالمفتاح يُسمّى صراحةً.

    /** @return HasMany<UserService, $this> */
    public function userCommissions(): HasMany
    {
        return $this->hasMany(UserService::class, 'branch_service_id');
    }

    /** @return HasMany<AgentService, $this> */
    public function agentCommissions(): HasMany
    {
        return $this->hasMany(AgentService::class, 'branch_service_id');
    }

    /**
     * خامات المخزون التي تستهلكها الخدمة (تاسك 50). منفصلة تماماً عن
     * `materials_cost` — ذاك رقم محاسبي يُخصم من أساس عمولة الموظف (تاسك 7)،
     * وهذه حركاتٌ فعلية على المخزون. قد تُعرَّف إحداهما دون الأخرى.
     *
     * @return HasMany<BranchServiceMaterial, $this>
     */
    public function materials(): HasMany
    {
        return $this->hasMany(BranchServiceMaterial::class, 'branch_service_id');
    }

    /**
     * خدماتٌ حقيقية فقط — بلا المنتجات المربوطة («بيع كخدمة» والمحوَّلة)، فتلك
     * تُدار من شاشة المنتجات (أجوبة العميل، 5 ديسمبر 2026).
     *
     * @param  Builder<$this>  $query
     */
    public function scopeServicesOnly(Builder $query): void
    {
        $query->whereNull('branch_services.product_id');
    }
}
