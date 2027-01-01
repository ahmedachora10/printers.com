<?php

namespace App\Exports;

use App\Models\Product;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Task 72: one branch's products — or all branches for a super admin who picks none — in a sheet
 * that imports back as it was exported: the key is `sku` within the branch, so the "export → edit →
 * import" cycle is safe.
 *
 * ⚠️ "Current stock" is computed from `stock_movements` and written only by `recalculateStock()`.
 * The import takes it as an opening balance for a product without movements (Task 290), and leaves
 * any other balance as it is, saying so in the preview report.
 */
class ProductsExport implements FromCollection, ShouldAutoSize, WithHeadings, WithStyles
{
    /** @param  array<string, mixed>  $filters  Screen filters — Product::scopeFilteredBy() */
    public function __construct(
        private readonly ?int $branchId = null,
        private readonly array $filters = [],
    ) {}

    /** @return array<int, string> */
    public function headings(): array
    {
        return [
            'SKU',
            'اسم المنتج',
            'الفئة',
            'الوحدة',
            'سعر التكلفة',
            'سعر البيع',
            'الحد الأدنى',
            'الباركود',
            'طريقة البيع',
            'وحدة الشراء',
            'معامل التحويل',
            'نشط',
            'الفرع',
            'المخزون الحالي',
            'تفعيل البيع في نقطة البيع',
            'عمولة الموظفين %',
            'خصم الخامات من العمولة',
        ];
    }

    /** @return Collection<int, mixed> */
    public function collection(): Collection
    {
        return Product::query()
            ->with(['category:id,name', 'unit:id,name', 'purchaseUnit:id,name', 'branch:id,name', 'branchService'])
            ->when($this->branchId, fn ($q) => $q->where('branch_id', $this->branchId))
            ->filteredBy($this->filters)
            ->orderBy('name')
            ->get()
            ->map(fn (Product $product) => [
                $product->sku,
                $product->name,
                $product->category?->name,
                $product->unit?->name,
                number_format((float) $product->cost_price, 2, '.', ''),
                number_format((float) $product->selling_price, 2, '.', ''),
                number_format((float) $product->min_stock_level, 2, '.', ''),
                $product->barcode,
                $product->pricing_type->label(),
                $product->purchaseUnit?->name,
                $product->purchase_unit_id !== null ? $product->purchase_unit_factor : null,
                $product->is_active ? 1 : 0,
                $product->branch?->name,
                number_format((float) $product->current_stock, 2, '.', ''),
                $product->isSoldInPos() ? 1 : 0,
                // Empty = each employee's base commission, which is stored as zero.
                (float) $product->branchService?->base_commission_pct ?: null,
                // Empty for a product never put on sale: the choice lives on its linked service.
                $product->branchService !== null ? (int) $product->branchService->deduct_materials : null,
            ]);
    }

    /** @return array<int, array<string, mixed>> */
    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
