<?php

namespace App\Http\Requests\StockTransfer;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Approve and ship — with quantities possibly below what was requested depending on availability,
 * never above it.
 */
class ShipStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'lines' => ['required', 'array'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.shipped_qty' => ['required', 'numeric', 'min:0'],
        ];
    }

    /** @return array<int, float> line id => quantity */
    public function shippedById(): array
    {
        return collect($this->validated('lines'))->mapWithKeys(fn ($l) => [(int) $l['id'] => (float) $l['shipped_qty']])->all();
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $requested = $this->route('stockTransfer')->lines()->pluck('requested_qty', 'id');
            $shipped = $this->shippedById();

            foreach ($shipped as $id => $qty) {
                if (! $requested->has($id) || $qty > (float) $requested[$id]) {
                    $v->errors()->add("lines.{$id}", 'لا تُسلَّم كميةٌ أكبر من المطلوبة.');
                }
            }

            if (array_sum($shipped) <= 0) {
                $v->errors()->add('lines', 'سلّم صنفاً واحداً على الأقل، أو ارفض الطلب.');
            }
        }];
    }
}
