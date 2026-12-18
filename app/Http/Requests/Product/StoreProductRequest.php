<?php

namespace App\Http\Requests\Product;

use App\Enums\ServicePricingTypeEnum;
use App\Http\Requests\Concerns\ValidatesPriceTiers;
use App\Models\ProductCategory;
use App\Models\ProductMaster;
use App\Rules\VisibleToBranch;
use App\Support\ArabicName;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreProductRequest extends FormRequest
{
    use ValidatesPriceTiers;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * الفروع التي يُنشأ فيها المنتج — صفٌّ لكل فرع. السوبر أدمن لا فرع له فيختار
     * فرعاً أو أكثر؛ ومدير الفرع مثبَّتٌ على فرعه.
     *
     * @return array<int, int>
     */
    public function branchIds(): array
    {
        if ($this->user()->roleName?->isSuperAdmin()) {
            return array_map('intval', (array) $this->input('branch_ids', []));
        }

        return array_filter([$this->user()->branchId]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $branchIds = $this->branchIds();

        return [
            // مدير الفرع لا يرسلها، وإن أرسلها تُتجاهل — branchIds() تثبّته على فرعه.
            'branch_ids' => [Rule::requiredIf((bool) $this->user()->roleName?->isSuperAdmin()), 'array'],
            'branch_ids.*' => ['integer', 'distinct', 'exists:branches,id'],
            // رمزٌ واحد للمنتج في كل الفروع: فريدٌ على البطاقات الرئيسية.
            'sku' => ['nullable', 'string', 'max:100', Rule::unique('product_masters', 'sku')->withoutTrashed()],
            'name' => ['required', 'string', 'max:255', self::uniqueMasterName()],
            // تاسك 237: فئةٌ يراها كل فرعٍ مختار (عامة أو تشمله).
            'category_id' => ['required', 'integer', ...array_map(
                fn (?int $id) => new VisibleToBranch(ProductCategory::class, $id),
                $branchIds ?: [null],
            ), function (string $attribute, mixed $value, \Closure $fail) use ($branchIds): void {
                // تاسك 262(ب): الموقوفة في فرعٍ لا يُضاف عليها منتجٌ جديد فيه.
                if (ProductCategory::query()->whereKey((int) $value)->whereHas('stoppedBranches', fn ($q) => $q->whereKey($branchIds))->exists()) {
                    $fail('الفئة موقوفة في أحد الفروع المختارة.');
                }
            }],
            'unit_id' => ['required', 'integer', 'exists:product_units,id'],
            // تاسك 51: منتج بالمتر المربع أو الطولي — سعره سعرُ المتر، ونقطة البيع
            // تطلب مقاسه لتشتقّ الكمية التي تُخصم من المخزون.
            'pricing_type' => ['sometimes', Rule::enum(ServicePricingTypeEnum::class)],
            // وحدة شراء واحدة بمعامل: كم وحدةَ مخزون فيها (كرتون = 12 قطعة).
            'purchase_unit_id' => ['nullable', 'integer', 'exists:product_units,id'],
            'purchase_unit_factor' => ['nullable', 'required_with:purchase_unit_id', 'numeric', 'gt:0', 'max:99999'],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            // تاسك 241: شرائح السعر حسب الكمية.
            ...$this->priceTierRules(),
            'min_stock_level' => ['nullable', 'numeric', 'min:0'],
            'barcode' => ['nullable', 'string', 'max:100', Rule::unique('product_masters', 'barcode')->withoutTrashed()],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * منع التكرار (أجوبة 10 ديسمبر): اسمٌ يطابق بطاقةً قائمة بعد التطبيع يُرفض،
     * ويُدلّ صاحبه على ربطها بفرعه بدل إنشائها مرة أخرى.
     */
    public static function uniqueMasterName(?int $ignoreId = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($ignoreId): void {
            $existing = ProductMaster::query()
                ->where('name_key', ArabicName::normalize((string) $value))
                ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
                ->first(['id', 'sku']);

            if ($existing !== null) {
                $fail("يوجد منتجٌ بهذا الاسم في البطاقات الرئيسية (رمزه {$existing->sku}) — اربطه بفرعك بدل إنشائه مرة أخرى.");
            }
        };
    }

    protected function prepareForValidation(): void
    {
        $this->normalizePriceTiers();
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [
            fn (Validator $v) => $this->priceTierCheck($v),
            function (Validator $v) {
                if ($this->branchIds() === [] && ! $v->errors()->has('branch_ids')) {
                    $v->errors()->add('branch_ids', 'حسابك غير مرتبط بفرع، فلا وجهة للمنتج.');
                }
            },
        ];
    }
}
