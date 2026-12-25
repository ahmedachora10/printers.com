<?php

namespace App\Http\Requests\StockTransfer;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A transfer request from the receiving branch: items from the sending branch's stock with their
 * quantities.
 */
class StoreStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $myBranch = (int) $this->user()->branchId;

        return [
            'from_branch_id' => ['required', 'integer', Rule::exists('branches', 'id'), Rule::notIn([$myBranch])],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')
                ->where('branch_id', (int) $this->input('from_branch_id'))
                ->whereNotNull('product_master_id')
                ->whereNull('deleted_at')],
            'lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:9999999'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'from_branch_id.not_in' => 'لا يُنقل من الفرع إلى نفسه.',
            'lines.*.product_id.exists' => 'الصنف غير موجود في الفرع المرسل.',
        ];
    }
}
