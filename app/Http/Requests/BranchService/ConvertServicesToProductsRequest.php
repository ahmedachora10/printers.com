<?php

namespace App\Http\Requests\BranchService;

use App\Models\BranchService;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The "convert to products" dialog: one row per service — an existing unlinked product of its
 * branch, or a new product with a category its branch sees and a unit. A branch manager converts
 * only their branch's services (the update policy on each service).
 */
class ConvertServicesToProductsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $ids = collect($this->input('rows', []))->pluck('branch_service_id')->filter()->all();

        return BranchService::with('branch')->findMany($ids)
            ->every(fn (BranchService $service) => Gate::allows('update', $service));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'rows' => ['required', 'array', 'min:1', 'max:200'],
            'rows.*.branch_service_id' => ['required', 'integer', 'distinct', Rule::exists('branch_services', 'id')->whereNull('product_id')],
            'rows.*.product_id' => ['nullable', 'integer', 'distinct', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'rows.*.category_id' => ['required_without:rows.*.product_id', 'nullable', 'integer'],
            'rows.*.unit_id' => ['required_without:rows.*.product_id', 'nullable', 'integer', 'exists:product_units,id'],
            'rows.*.sku' => ['nullable', 'string', 'max:100'],
            'rows.*.selling_price' => ['required', 'numeric', 'min:0'],
            'rows.*.cost_price' => ['required', 'numeric', 'min:0'],
            'rows.*.opening_stock' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
        ];
    }

    /** What compares the row with its service's branch — single-field rules cannot express it. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $services = BranchService::findMany(collect($this->input('rows'))->pluck('branch_service_id'))->keyBy('id');

            foreach ($this->input('rows') as $i => $row) {
                $branchId = $services[$row['branch_service_id']]->branch_id;

                if (filled($row['product_id'] ?? null)) {
                    $product = Product::find($row['product_id']);

                    if ($product->branch_id !== $branchId) {
                        $validator->errors()->add("rows.{$i}.product_id", 'المنتج من فرع آخر.');
                    }

                    continue;
                }

                $categoryVisible = ProductCategory::query()->visibleToBranch($branchId)->whereKey($row['category_id'])->exists();

                if (! $categoryVisible) {
                    $validator->errors()->add("rows.{$i}.category_id", 'الفئة غير متاحة لفرع الخدمة.');
                }

                if (filled($row['sku'] ?? null) && Product::withTrashed()->where('branch_id', $branchId)->where('sku', $row['sku'])->exists()) {
                    $validator->errors()->add("rows.{$i}.sku", 'رمز SKU مستعمل في هذا الفرع.');
                }
            }
        }];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'rows' => 'الخدمات',
            'rows.*.product_id' => 'المنتج',
            'rows.*.category_id' => 'الفئة',
            'rows.*.unit_id' => 'الوحدة',
            'rows.*.selling_price' => 'سعر البيع',
            'rows.*.cost_price' => 'التكلفة',
            'rows.*.opening_stock' => 'الرصيد الافتتاحي',
        ];
    }
}
