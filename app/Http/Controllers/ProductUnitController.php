<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProductUnit\SaveProductUnitRequest;
use App\Models\Product;
use App\Models\ProductUnit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

/**
 * Units of measure — a small general table (name only) managed by the super admin from a dialog on
 * the products screen. The route is protected by role:super-admin, so there is no separate policy.
 */
class ProductUnitController extends Controller
{
    public function store(SaveProductUnitRequest $request): RedirectResponse
    {
        ProductUnit::create($request->validated());

        return back()->with('success', 'تمت إضافة الوحدة');
    }

    public function update(SaveProductUnitRequest $request, ProductUnit $productUnit): RedirectResponse
    {
        $productUnit->update($request->validated());

        return back()->with('success', 'تم تعديل الوحدة');
    }

    public function destroy(ProductUnit $productUnit): RedirectResponse
    {
        // A unit with a product on it (selling or purchase, even a deleted one) stays — disabling
        // the product does not free it.
        $used = Product::withTrashed()
            ->where(fn ($q) => $q->where('unit_id', $productUnit->id)->orWhere('purchase_unit_id', $productUnit->id))
            ->exists();

        if ($used) {
            throw ValidationException::withMessages(['unit' => 'لا يمكن حذف وحدة مستعملة في منتج.']);
        }

        $productUnit->delete();

        return back()->with('success', 'تم حذف الوحدة');
    }
}
