<?php

namespace App\Exports;

use App\Models\ProductCategory;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Task 72: all product categories in one sheet that imports back as it was exported.
 *
 * Task 237: the sheet is what the user sees — every category for a super admin, general ones plus
 * those covering their branch for a branch manager. There is no "branches" column: scope is set on
 * the screen, not from the file.
 */
class ProductCategoriesExport implements FromCollection, ShouldAutoSize, WithHeadings, WithStyles
{
    /** @param  array<string, mixed>  $filters  Screen filters — ProductCategory::scopeFilteredBy() */
    public function __construct(private readonly array $filters = [], private readonly ?int $branchId = null) {}

    /** @return array<int, string> */
    public function headings(): array
    {
        return ['الاسم', 'نشط'];
    }

    /** @return Collection<int, mixed> */
    public function collection(): Collection
    {
        return ProductCategory::query()
            ->visibleToBranch($this->branchId)
            ->filteredBy($this->filters)
            ->orderBy('name')
            ->get()
            ->map(fn (ProductCategory $category) => [
                $category->name,
                $category->is_active ? 1 : 0,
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
