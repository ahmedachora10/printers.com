<?php

namespace App\Http\Requests\StockMovement;

use App\Enums\StockMovementTypeEnum;
use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Validator;

class StoreStockMovementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            // Only the manual movement types may be recorded here; sale_out /
            // purchase_in / return_in are written by the system (POS, POs, refunds).
            'type' => ['required', 'string', (new Enum(StockMovementTypeEnum::class))->only([
                StockMovementTypeEnum::OPENING_STOCK,
                StockMovementTypeEnum::ADJUSTMENT_IN,
                StockMovementTypeEnum::ADJUSTMENT_OUT,
                StockMovementTypeEnum::DAMAGE_OUT,
                StockMovementTypeEnum::DAMAGE_RETURN,
            ])],
            // Task 306: with damage_return — correct the damaged figure alone, the stock stays.
            'keep_stock' => ['boolean'],
            // Decimal since Task 51: an opening balance or adjustment in square meters.
            'qty' => ['required', 'numeric', 'min:0.01'],
            'unit_cost' => $this->user()->seesProductCosts() ? ['nullable', 'numeric', 'min:0'] : ['exclude'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Guard against driving stock negative on an outbound adjustment, or the damaged figure
     * negative on a reduction of it.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $type = StockMovementTypeEnum::tryFrom((string) $this->input('type'));
            $product = Product::find($this->input('product_id'));

            if ($type === StockMovementTypeEnum::DAMAGE_RETURN && $product && (float) $this->input('qty') > $product->damagedQty()) {
                $validator->errors()->add('qty', "الكمية ({$this->input('qty')}) تتجاوز التالف المسجّل ({$product->damagedQty()}).");
            }

            if ($type?->isInbound() !== false) {
                return;
            }

            if ($product && (float) $this->input('qty') > (float) $product->current_stock) {
                $validator->errors()->add(
                    'qty',
                    "الكمية المطلوب خصمها ({$this->input('qty')}) تتجاوز المخزون الحالي ({$product->current_stock}).",
                );
            }
        });
    }
}
