<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProductUnit\SaveProductUnitRequest;
use App\Models\Product;
use App\Models\ProductUnit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

/**
 * وحدات القياس — جدولٌ عامٌّ صغير (اسمٌ فقط) يديره السوبر أدمن من نافذة في
 * شاشة المنتجات. المسار محميّ بـ role:super-admin فلا سياسة منفصلة.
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
        // وحدةٌ عليها منتج (بيعاً أو شراءً، ولو محذوفاً) تبقى — تعطيله لا يحرّرها.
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
