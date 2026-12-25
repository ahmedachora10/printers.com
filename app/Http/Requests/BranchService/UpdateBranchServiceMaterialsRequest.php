<?php

namespace App\Http\Requests\BranchService;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The stock materials a branch service consumes (Task 50). The submitted list is the complete list:
 * whatever is not in it is deleted, so removing a material means sending the list without it.
 */
class UpdateBranchServiceMaterialsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $branchId = $this->route('branchService')->branch_id;

        return [
            'materials' => ['present', 'array'],
            // A product from this branch's stock alone — no material is deducted from another
            // branch's stock.
            'materials.*.product_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('products', 'id')
                    ->where('branch_id', $branchId)
                    ->whereNull('deleted_at'),
            ],
            'materials.*.qty_per_unit' => ['required', 'numeric', 'min:0.01', 'max:99999.99'],
            // Waste percentage: what is lost to cutting and colour calibration. Zero when not sent.
            'materials.*.waste_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'materials.*.product_id.exists' => 'الخامة المحددة ليست من منتجات هذا الفرع.',
            'materials.*.product_id.distinct' => 'لا تُضاف الخامة نفسها مرتين لخدمة واحدة.',
            'materials.*.qty_per_unit.min' => 'كمية الاستهلاك يجب أن تكون أكبر من صفر.',
            'materials.*.waste_pct.max' => 'نسبة الهالك يجب ألا تتجاوز 100%.',
        ];
    }
}
