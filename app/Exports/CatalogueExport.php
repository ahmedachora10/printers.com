<?php

namespace App\Exports;

use App\Models\CatalogCategory;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithDrawings;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\BaseDrawing;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Full catalogue export: one flat sheet, one row per price. The owning
 * category and subcategory are repeated on every row so the file round-trips
 * through CatalogueImport. Categories/subcategories with no prices still get
 * a row (with empty price columns) so the structure is preserved.
 *
 * تاسك 47 — the sheet holds **one owner's rows**: `$branchId = null` is the
 * shared catalogue, a branch id is that branch's own additions and price
 * overrides. Exporting only what the owner wrote is what makes the file safe
 * to re-import: dumping the effective view a branch *sees* would turn every
 * inherited row into a branch-owned duplicate on the way back in, quietly
 * cutting the branch off from later edits to the shared catalogue.
 *
 * تاسك 122 — the category and subcategory pictures travel inside the sheet:
 * each is embedded in its own column on the first row that names it, which is
 * where CatalogueImport looks for it on the way back in.
 */
class CatalogueExport implements FromCollection, ShouldAutoSize, WithColumnWidths, WithDrawings, WithHeadings, WithStyles
{
    private const CATEGORY_IMAGE_COLUMN = 'H';

    private const SUBCATEGORY_IMAGE_COLUMN = 'I';

    /** @var array<string, Media> picture per cell, filled while the rows are built */
    private array $images = [];

    public function __construct(private readonly ?int $branchId = null) {}

    /** @return array<int, string> */
    public function headings(): array
    {
        return ['الفئة', 'الخدمة الفرعية', 'اسم البند', 'أقل سعر', 'أعلى سعر', 'السعر الأساسي', 'نشط', 'صورة الفئة', 'صورة الخدمة الفرعية'];
    }

    /** @return Collection<int, array<int, mixed>> */
    public function collection(): Collection
    {
        $rows = collect();

        // A subcategory belongs in the sheet when the owner wrote it, or when
        // it merely *holds* one of the owner's prices — a branch usually
        // re-prices inside the shared tree, and those price rows have to name
        // their (general) parents to find their way back in on import.
        $subcategoryInScope = fn ($q) => $q->where(fn ($q) => $this->ownedBy($q)
            ->orWhereHas('prices', fn ($q) => $this->ownedBy($q)));

        $categories = CatalogCategory::query()
            ->where(fn ($q) => $this->ownedBy($q)
                ->orWhereHas('subcategories', $subcategoryInScope))
            ->ordered()
            ->with([
                'media',
                'subcategories' => fn ($q) => $subcategoryInScope($q)
                    ->ordered()
                    ->with(['media', 'prices' => fn ($q) => $this->ownedBy($q)->ordered()]),
            ])
            ->get();

        $this->images = [];

        foreach ($categories as $category) {
            // The sheet row this push lands on: +1 for the heading, +1 as Excel counts from 1.
            $this->placeImage($category->getFirstMedia('image'), self::CATEGORY_IMAGE_COLUMN.($rows->count() + 2));

            if ($category->subcategories->isEmpty()) {
                $rows->push([$category->name_ar, '', '', '', '', '', '', '', '']);

                continue;
            }

            foreach ($category->subcategories as $subcategory) {
                $this->placeImage($subcategory->getFirstMedia('image'), self::SUBCATEGORY_IMAGE_COLUMN.($rows->count() + 2));

                if ($subcategory->prices->isEmpty()) {
                    $rows->push([$category->name_ar, $subcategory->name_ar, '', '', '', '', '', '', '']);

                    continue;
                }

                foreach ($subcategory->prices as $price) {
                    $rows->push([
                        $category->name_ar,
                        $subcategory->name_ar,
                        $price->name,
                        number_format((float) $price->min_price, 2, '.', ''),
                        number_format((float) $price->max_price, 2, '.', ''),
                        number_format((float) $price->base_price, 2, '.', ''),
                        $price->is_active ? 1 : 0,
                        '',
                        '',
                    ]);
                }
            }
        }

        return $rows;
    }

    private function placeImage(?Media $media, string $cell): void
    {
        if ($media !== null) {
            $this->images[$cell] = $media;
        }
    }

    /**
     * Called after collection(), which placed the pictures.
     *
     * @return array<int, BaseDrawing>
     */
    public function drawings(): array
    {
        return collect($this->images)
            ->map(fn (Media $media, string $cell) => $this->drawing($media)
                ?->setName($media->name)
                ->setCoordinates($cell)
                ->setOffsetX(4)
                ->setOffsetY(4)
                ->setWidthAndHeight(80, 44))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * PNG, JPEG and GIF go in byte for byte, so a re-imported sheet finds the
     * same picture and leaves it alone. Anything else GD can read (WebP, BMP)
     * is re-encoded as PNG, the formats Excel shows; what it cannot read
     * (SVG) is left out rather than breaking the file.
     *
     * ponytail: local media disks only (getPath()); stream the file if MEDIA_DISK ever moves to S3.
     */
    private function drawing(Media $media): ?BaseDrawing
    {
        $path = $media->getPath();

        if (! is_file($path)) {
            return null;
        }

        if (in_array($media->mime_type, ['image/png', 'image/jpeg', 'image/gif'], true)) {
            return (new Drawing)->setPath($path);
        }

        $image = @imagecreatefromstring((string) file_get_contents($path));

        return $image === false ? null : (new MemoryDrawing)
            ->setImageResource($image)
            ->setRenderingFunction(MemoryDrawing::RENDERING_PNG)
            ->setMimeType(MemoryDrawing::MIMETYPE_PNG);
    }

    /** @return array<string, int> */
    public function columnWidths(): array
    {
        return [self::CATEGORY_IMAGE_COLUMN => 14, self::SUBCATEGORY_IMAGE_COLUMN => 14];
    }

    /**
     * Rows this sheet's owner wrote — and only those.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<*>  $query
     * @return \Illuminate\Database\Eloquent\Builder<*>
     */
    private function ownedBy($query)
    {
        return $this->branchId === null
            ? $query->whereNull('branch_id')
            : $query->where('branch_id', $this->branchId);
    }

    /** @return array<int, array<string, mixed>> */
    public function styles(Worksheet $sheet): array
    {
        foreach (array_keys($this->images) as $cell) {
            $sheet->getRowDimension((int) substr($cell, 1))->setRowHeight(40);
        }

        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
