<?php

namespace App\Imports;

use App\Imports\Concerns\ReadsArabicHeadings;
use App\Models\ProductCategory;
use App\Support\Import\ImportReport;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * Task 72: product categories from the sheet ProductCategoriesExport writes.
 *
 * Add and update only — no deletion: a category missing from the file stays in the system, since
 * products may hang on it. Matching is by name because it is the only unique key in the table
 * (`unique:product_categories,name` in the create form).
 *
 * Headings are read through ReadsArabicHeadings — see that trait for why looking a row up by its
 * Arabic heading never matches anything.
 */
class ProductCategoriesImport implements ToCollection, WithHeadingRow
{
    use ReadsArabicHeadings;

    public const NAME = ['الاسم', 'اسم الفئة', 'الفئة', 'name'];

    public const ACTIVE = ['نشط', 'الحالة', 'active'];

    public readonly ImportReport $report;

    /** @param  ?int  $branchId  The importing branch manager's branch, or null for the super admin (Task 237) */
    public function __construct(bool $dryRun = false, private readonly ?int $branchId = null)
    {
        $this->report = (new ImportReport($dryRun))
            ->declareCounter('categoriesCreated', 'فئات جديدة', 'success')
            ->declareCounter('categoriesUpdated', 'فئات محدَّثة', 'info')
            ->declareCounter('skipped', 'صفوف متجاهَلة', 'warning');
    }

    /** @param  Collection<int, Collection<string, mixed>>  $rows */
    public function collection(Collection $rows): void
    {
        foreach ($rows as $index => $row) {
            // +2: the heading row, and Excel counting from 1 — the number in the report is the
            // number the user sees in their sheet.
            $this->importRow($row, $index + 2);
        }
    }

    /** @param  Collection<string, mixed>  $row */
    private function importRow(Collection $row, int $number): void
    {
        if ($row->filter(fn ($value) => trim((string) $value) !== '')->isEmpty()) {
            return; // An empty row at the end of the sheet — nothing to report
        }

        $name = $this->cell($row, self::NAME);

        if ($name === null) {
            $this->report->skip($number, '—', 'الصف بلا اسم فئة');

            return;
        }

        // Task 237: matching among what the importer sees. A branch manager updates their branch's
        // categories only, and new ones are created for it; the super admin's new ones are general.
        $category = ProductCategory::query()->visibleToBranch($this->branchId)->where('name', $name)->first()
            ?? new ProductCategory(['name' => $name]);
        $existed = $category->exists;

        if ($existed && $this->branchId !== null && ! $category->isOwnedBy($this->branchId)) {
            $this->report->skip($number, $name, 'فئة عامة أو مشتركة — يعدّلها مدير النظام');

            return;
        }

        $category->fill([
            'is_active' => $this->bool($row, self::ACTIVE, $existed ? (bool) $category->is_active : true),
        ])->save();

        if (! $existed && $this->branchId !== null) {
            $category->branches()->sync([$this->branchId]);
        }

        $this->report->count($existed ? 'categoriesUpdated' : 'categoriesCreated');
        $this->report->row($number, $name, $existed ? 'update' : 'create');
    }
}
