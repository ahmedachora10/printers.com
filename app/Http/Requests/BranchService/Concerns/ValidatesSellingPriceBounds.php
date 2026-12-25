<?php

namespace App\Http\Requests\BranchService\Concerns;

/**
 * A service's two selling price limits (Task 64), shared by the create and update requests so they
 * do not diverge.
 *
 * Both limits are optional and independent: an empty cap = open at the top, an empty floor = open
 * at the bottom. The only constraint between them is that the floor must not exceed the cap — or
 * the service could not be sold at any price, an error discovered in the POS rather than on the
 * screen that made it.
 */
trait ValidatesSellingPriceBounds
{
    /** @return array<int, string> */
    protected function sellingPriceFloorRules(): array
    {
        $cap = $this->input('max_selling_price');

        // A zero or empty cap is not read as a cap (the same reading as assertPriceWithinCap), so
        // the floor is not measured against it.
        return is_numeric($cap) && (float) $cap > 0 ? ['lte:max_selling_price'] : [];
    }

    /** @return array<string, string> */
    protected function sellingPriceBoundMessages(): array
    {
        return [
            'min_selling_price.lte' => 'أقل سعر للبيع لا يجوز أن يتجاوز أعلى سعر — لن تكون الخدمة قابلة للبيع بأي رقم.',
        ];
    }
}
