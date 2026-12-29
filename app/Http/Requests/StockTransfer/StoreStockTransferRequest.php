<?php

namespace App\Http\Requests\StockTransfer;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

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
            'from_branch_id' => ['required', 'integer', Rule::notIn([$myBranch]),
                // Task 309: only a branch the super admin linked to this one.
                Rule::exists('branch_links', 'linked_branch_id')->where('branch_id', $myBranch)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')
                ->where('branch_id', (int) $this->input('from_branch_id'))
                // Task 302: a product of another branch is requested only once it is linked to this one.
                ->where(fn ($q) => $q->whereIn('product_master_id', Product::query()->where('branch_id', $myBranch)->select('product_master_id')))
                ->whereNull('deleted_at')],
            'lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:9999999'],
        ];
    }

    /**
     * Task 310: no more than the sender's balance. Shipping checks it again, as it may drop by then.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $stock = Product::query()->whereIn('id', array_column($this->input('lines'), 'product_id'))->pluck('current_stock', 'id');

            foreach ($this->input('lines') as $i => $line) {
                if ((float) $line['qty'] > (float) $stock[$line['product_id']]) {
                    $v->errors()->add("lines.{$i}.qty", 'المتوفر '.(float) $stock[$line['product_id']].' فقط.');
                }
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'from_branch_id.exists' => 'هذا الفرع غير مرتبط بفرعك — يربطه مدير النظام من صفحة الفروع.',
            'from_branch_id.not_in' => 'لا يُنقل من الفرع إلى نفسه.',
            'lines.*.product_id.exists' => 'الصنف غير موجود في الفرع المرسل أو غير مربوط بفرعك.',
        ];
    }
}
