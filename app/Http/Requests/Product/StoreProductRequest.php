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
     * The branches the product is created in — one row per branch. The super admin has no branch
     * and picks one or more; a branch manager is pinned to theirs.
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
            // A branch manager does not send it, and it is ignored if they do — branchIds() pins
            // them to their branch.
            'branch_ids' => [Rule::requiredIf((bool) $this->user()->roleName?->isSuperAdmin()), 'array'],
            'branch_ids.*' => ['integer', 'distinct', 'exists:branches,id'],
            // One SKU for the product across all branches: unique on the master cards.
            'sku' => ['nullable', 'string', 'max:100', Rule::unique('product_masters', 'sku')->withoutTrashed()],
            'name' => ['required', 'string', 'max:255', self::uniqueMasterName()],
            // Task 237: a category every chosen branch can see (general or covering it).
            'category_id' => ['required', 'integer', ...array_map(
                fn (?int $id) => new VisibleToBranch(ProductCategory::class, $id),
                $branchIds ?: [null],
            ), function (string $attribute, mixed $value, \Closure $fail) use ($branchIds): void {
                // Task 262(b): no new product is added under a category stopped in a branch, in
                // that branch.
                if (ProductCategory::query()->whereKey((int) $value)->whereHas('stoppedBranches', fn ($q) => $q->whereKey($branchIds))->exists()) {
                    $fail('الفئة موقوفة في أحد الفروع المختارة.');
                }
            }],
            'unit_id' => ['required', 'integer', 'exists:product_units,id'],
            // Task 51: a square- or linear-meter product — its price is per meter, and the POS asks
            // for its dimensions to derive the quantity deducted from stock.
            'pricing_type' => ['sometimes', Rule::enum(ServicePricingTypeEnum::class)],
            // One purchase unit with a factor: how many stock units it holds (carton = 12 pieces).
            'purchase_unit_id' => ['nullable', 'integer', 'exists:product_units,id'],
            'purchase_unit_factor' => ['nullable', 'required_with:purchase_unit_id', 'numeric', 'gt:0', 'max:99999'],
            'cost_price' => $this->user()->seesProductCosts() ? ['required', 'numeric', 'min:0'] : ['exclude'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            // Task 241: price tiers by quantity.
            ...$this->priceTierRules(),
            'min_stock_level' => ['nullable', 'numeric', 'min:0'],
            'barcode' => ['nullable', 'string', 'max:100', Rule::unique('product_masters', 'barcode')->withoutTrashed()],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * Preventing duplicates (answers 10 December): a name matching an existing card after
     * normalization is refused, and the user is pointed to linking it to their branch instead of
     * creating it again.
     */
    public static function uniqueMasterName(?int $ignoreId = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($ignoreId): void {
            $existing = ProductMaster::query()
                ->where('name_key', ArabicName::normalize((string) $value))
                ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
                ->first(['id', 'sku']);

            if ($existing === null) {
                return;
            }

            // Task 302: another branch's card is not shown to a branch manager, and only the super
            // admin links it.
            $user = auth()->user();
            $fail(match (true) {
                (bool) $user?->roleName?->isSuperAdmin() => "يوجد منتجٌ بهذا الاسم في البطاقات الرئيسية (رمزه {$existing->sku}) — اربطه بالفرع بدل إنشائه مرة أخرى.",
                $existing->products()->where('branch_id', $user?->branchId)->exists() => "المنتج موجود في فرعك (رمزه {$existing->sku}).",
                default => 'يوجد منتجٌ بهذا الاسم غير مربوط بفرعك — اطلب من مدير النظام ربطه.',
            });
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
