<?php

namespace App\Http\Requests\ProductMaster;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Card variants (colour × size) — each with its own SKU, generated from the parent's if left blank. */
class StoreProductVariantsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'variants' => ['required', 'array', 'min:1', 'max:200'],
            'variants.*.color' => ['nullable', 'string', 'max:50', 'required_without:variants.*.size'],
            'variants.*.size' => ['nullable', 'string', 'max:50'],
            'variants.*.sku' => ['nullable', 'string', 'max:100', 'distinct', Rule::unique('product_masters', 'sku')->withoutTrashed()],
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $v) {
            $parent = $this->route('productMaster');

            if ($parent->variant_of_id !== null) {
                $v->errors()->add('variants', 'هذه البطاقة متغيّرٌ لبطاقة أخرى — أضف المتغيّرات على الأصل.');

                return;
            }

            $key = fn ($color, $size) => mb_strtolower(trim((string) $color)).'|'.mb_strtolower(trim((string) $size));
            $taken = $parent->variants()->get(['color', 'size'])->map(fn ($m) => $key($m->color, $m->size))->all();

            foreach ((array) $this->input('variants') as $i => $variant) {
                $k = $key($variant['color'] ?? null, $variant['size'] ?? null);

                if (in_array($k, $taken, true)) {
                    $v->errors()->add("variants.{$i}.color", 'هذا المتغيّر موجود مسبقاً.');
                }
                $taken[] = $k;
            }
        }];
    }
}
