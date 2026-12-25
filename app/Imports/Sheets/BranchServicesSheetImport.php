<?php

namespace App\Imports\Sheets;

use App\Actions\BranchService\AttachBranchServiceAction;
use App\Actions\BranchService\UpdateBranchServiceAction;
use App\Enums\ServicePricingTypeEnum;
use App\Imports\Concerns\ReadsArabicHeadings;
use App\Models\BranchService;
use App\Models\ServiceTemplate;
use App\Support\Import\ImportReport;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * The first sheet: one row per branch service.
 *
 * Matching is by service name, the only key the user has in their sheet (ids are deliberately not
 * exported — a file moved between two environments has its ids turn false). A name matching no
 * template available to the branch creates a **branch-owned** template (Task 45): building a new
 * branch's service list from a single file is half the purpose of this screen, and the alternative
 * — ignoring the row — would have required the user to create every service by hand before
 * uploading their file.
 *
 * A column missing from the sheet is not touched at all: whoever trimmed their file down to the
 * service and commission rate columns edits commissions alone, without sweeping the other settings
 * to zero.
 */
class BranchServicesSheetImport implements ToCollection, WithHeadingRow
{
    use ReadsArabicHeadings;

    public const SERVICE = ['الخدمة', 'اسم الخدمة', 'service'];

    public const COMMISSION = ['نسبة العمولة', 'العمولة', 'base_commission_pct'];

    public const MAX_DISCOUNT = ['أقصى خصم', 'max_discount_pct'];

    public const MAX_PRICE = ['أعلى سعر', 'أعلى سعر للبيع', 'max_selling_price'];

    public const MIN_PRICE = ['أقل سعر', 'أقل سعر للبيع', 'min_selling_price'];

    public const PRICING_TYPE = ['نوع التسعير', 'pricing_type'];

    public const PRICE_PER_SQM = ['سعر المتر', 'سعر المتر المربع', 'price_per_sqm'];

    public const AGENT_PER_SQM = ['عمولة الوكيل للمتر', 'agent_commission_per_sqm'];

    public const HAS_MATERIALS = ['لها خامات', 'has_materials'];

    public const MATERIALS_COST = ['تكلفة الخامات', 'materials_cost'];

    public const NOTES = ['أمثلة الملاحظات', 'note_examples'];

    public const ACTIVE = ['نشط', 'الحالة', 'active'];

    public function __construct(
        private readonly int $branchId,
        private readonly ImportReport $report,
    ) {}

    /** @param  Collection<int, Collection<string, mixed>>  $rows */
    public function collection(Collection $rows): void
    {
        $attach = app(AttachBranchServiceAction::class);
        $update = app(UpdateBranchServiceAction::class);

        foreach ($rows as $index => $row) {
            // +2: the heading row, and Excel counting from 1 — the number in the report is the
            // number the user sees in their sheet.
            $this->importRow($row, $index + 2, $attach, $update);
        }
    }

    /** @param  Collection<string, mixed>  $row */
    private function importRow(
        Collection $row,
        int $number,
        AttachBranchServiceAction $attach,
        UpdateBranchServiceAction $update,
    ): void {
        if ($row->filter(fn ($value) => trim((string) $value) !== '')->isEmpty()) {
            return; // An empty row at the end of the sheet — nothing to report
        }

        $name = $this->cell($row, self::SERVICE);

        if ($name === null) {
            $this->report->skip($number, '—', 'الصف بلا اسم خدمة');

            return;
        }

        $numbers = [
            'base_commission_pct' => $this->money($row, self::COMMISSION),
            'max_discount_pct' => $this->money($row, self::MAX_DISCOUNT),
            'max_selling_price' => $this->money($row, self::MAX_PRICE),
            'min_selling_price' => $this->money($row, self::MIN_PRICE),
            'price_per_sqm' => $this->money($row, self::PRICE_PER_SQM),
            'agent_commission_per_sqm' => $this->money($row, self::AGENT_PER_SQM),
            'materials_cost' => $this->money($row, self::MATERIALS_COST),
        ];

        if (in_array(false, $numbers, true)) {
            $this->report->skip($number, $name, 'قيمة غير رقمية في أحد أعمدة النسب أو الأسعار');

            return;
        }

        if (collect($numbers)->contains(fn (?float $value) => $value !== null && $value < 0)) {
            $this->report->skip($number, $name, 'قيمة سالبة — النسب والأسعار لا تقلّ عن صفر');

            return;
        }

        foreach (['base_commission_pct' => 'نسبة العمولة', 'max_discount_pct' => 'أقصى خصم'] as $key => $label) {
            if ($numbers[$key] !== null && $numbers[$key] > 100) {
                $this->report->skip($number, $name, $label.' يجب أن تكون بين 0 و100');

                return;
            }
        }

        $pricingType = $this->pricingType($row);

        if ($pricingType === false) {
            $this->report->skip($number, $name, 'نوع تسعير غير معروف: '.$this->cell($row, self::PRICING_TYPE));

            return;
        }

        $notes = $this->noteExamples($row);

        if ($notes === false) {
            $this->report->skip($number, $name, 'أمثلة الملاحظات: 10 كحدٍّ أقصى، وكلٌّ منها 120 حرفاً فأقل');

            return;
        }

        // Task 236: matching is among the branch's services alone — what it owns or was attached to
        // it (so re-importing the branch's own file updates rather than duplicates). A file
        // exported from another branch creates the importing branch its own copies and does not
        // attach it to the general ones.
        $template = ServiceTemplate::query()
            ->where(fn ($q) => $q->where('branch_id', $this->branchId)
                ->orWhereIn('id', BranchService::query()->where('branch_id', $this->branchId)->select('service_template_id')))
            ->where('name', $name)
            ->first();

        $service = $template === null ? null : BranchService::query()
            ->where('branch_id', $this->branchId)
            ->where('service_template_id', $template->id)
            ->first();

        // A service that became a stock product: its price and cost come from the product, and its
        // settings from the products screen.
        if ($service?->product_id !== null) {
            $this->report->skip($number, $name, 'منتج — يُعدَّل من المخزون');

            return;
        }

        // Only the limit prices need telling "missing column" from "deliberately emptied cell": the
        // former keeps the limit, the latter opens it. The other columns are fine falling back to
        // the existing value.
        $maxPrice = $this->hasColumn($row, self::MAX_PRICE)
            ? $numbers['max_selling_price']
            : $this->floatOrNull($service?->max_selling_price);

        $minPrice = $this->hasColumn($row, self::MIN_PRICE)
            ? $numbers['min_selling_price']
            : $this->floatOrNull($service?->min_selling_price);

        if ($maxPrice !== null && $maxPrice > 0 && $minPrice !== null && $minPrice > $maxPrice) {
            $this->report->skip($number, $name, 'أقل سعر للبيع لا يجوز أن يتجاوز أعلى سعر');

            return;
        }

        $data = [
            'base_commission_pct' => $this->effective($numbers['base_commission_pct'], $service?->base_commission_pct),
            'max_discount_pct' => $this->effective($numbers['max_discount_pct'], $service?->max_discount_pct),
            'max_selling_price' => $maxPrice,
            'min_selling_price' => $minPrice,
            'pricing_type' => $pricingType ?? $service?->pricing_type?->value ?? ServicePricingTypeEnum::Unit->value,
            'price_per_sqm' => $this->effective($numbers['price_per_sqm'], $service?->price_per_sqm),
            'agent_commission_per_sqm' => $this->effective($numbers['agent_commission_per_sqm'], $service?->agent_commission_per_sqm),
            'materials_cost' => $this->effective($numbers['materials_cost'], $service?->materials_cost),
            'note_examples' => $notes ?? $service?->note_examples ?? [],
            'has_materials' => $this->bool($row, self::HAS_MATERIALS, (bool) $service?->has_materials),
            'is_active' => $this->bool($row, self::ACTIVE, $service === null ? true : (bool) $service->is_active),
        ];

        // A zero unit price is accepted, as the screen accepts it (min:0): a service priced at sale
        // time. Refusing it here used to reject a file the system itself exported.

        if ($service !== null) {
            $update->handle($service, $data);
            $this->report->count('servicesUpdated');
            $this->report->row($number, $name, 'update');

            return;
        }

        if ($template === null) {
            // Task 45: a service owned by this branch, not a general one that appears to every
            // branch.
            $template = ServiceTemplate::query()->create([
                'name' => $name,
                'branch_id' => $this->branchId,
                'is_active' => true,
            ]);

            $this->report->count('templatesCreated');
        }

        $attach->handle([
            ...$data,
            'branch_id' => $this->branchId,
            'service_template_id' => $template->id,
        ]);

        $this->report->count('servicesCreated');
        $this->report->row($number, $name, 'create');
    }

    /**
     * The pricing type written in the sheet: null when there is no value (so what was there stays),
     * and false when the written text matches no type — an error that is reported, not silently
     * corrected.
     *
     * @param  Collection<string, mixed>  $row
     */
    private function pricingType(Collection $row): string|false|null
    {
        $raw = $this->cell($row, self::PRICING_TYPE);

        if ($raw === null) {
            return null;
        }

        return ServicePricingTypeEnum::fromLabel($raw)?->value ?? false;
    }

    /**
     * Note examples from a single cell separated by "|" or a new line: null when there is no
     * column, and false when they break the screen's own limits (10 examples, 120 characters).
     *
     * @param  Collection<string, mixed>  $row
     * @return array<int, string>|false|null
     */
    private function noteExamples(Collection $row): array|false|null
    {
        if (! $this->hasColumn($row, self::NOTES)) {
            return null;
        }

        $examples = collect(preg_split('/[|\r\n]+/u', (string) $this->cell($row, self::NOTES)) ?: [])
            ->map(fn (string $example) => trim($example))
            ->filter(fn (string $example) => $example !== '')
            ->unique()
            ->values();

        if ($examples->count() > 10 || $examples->contains(fn (string $example) => mb_strlen($example) > 120)) {
            return false;
        }

        return $examples->all();
    }

    /** The sheet's value, then the existing one, then zero — in that order. */
    private function effective(?float $fromSheet, mixed $current): float
    {
        return $fromSheet ?? (float) ($current ?? 0);
    }

    private function floatOrNull(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
