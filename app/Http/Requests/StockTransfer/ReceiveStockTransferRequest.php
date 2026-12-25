<?php

namespace App\Http\Requests\StockTransfer;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Approve receipt by what actually arrived — a shortage needs its reason. */
class ReceiveStockTransferRequest extends FormRequest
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
            'lines.*.received_qty' => ['required', 'numeric', 'min:0'],
            'lines.*.note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<int, array{received_qty: float, note: string|null}> */
    public function receivedById(): array
    {
        return collect($this->validated('lines'))->mapWithKeys(fn ($l) => [(int) $l['id'] => [
            'received_qty' => (float) $l['received_qty'],
            'note' => filled($l['note'] ?? null) ? trim($l['note']) : null,
        ]])->all();
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $shipped = $this->route('stockTransfer')->lines()->pluck('shipped_qty', 'id');

            foreach ($this->receivedById() as $id => $line) {
                if (! $shipped->has($id) || $line['received_qty'] > (float) $shipped[$id]) {
                    $v->errors()->add("lines.{$id}", 'المستلَم لا يزيد على المسلَّم.');
                } elseif ($line['received_qty'] < (float) $shipped[$id] && $line['note'] === null) {
                    $v->errors()->add("lines.{$id}", 'اكتب سبب النقص (فقد أو تلف…).');
                }
            }
        }];
    }
}
