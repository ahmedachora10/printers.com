<?php

namespace App\Imports;

use App\Actions\Product\SellProductAsServiceAction;
use App\Actions\StockMovement\RecordStockMovementAction;
use App\Enums\ServicePricingTypeEnum;
use App\Enums\StockMovementTypeEnum;
use App\Imports\Concerns\ReadsArabicHeadings;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductMaster;
use App\Models\ProductUnit;
use App\Support\ArabicName;
use App\Support\Import\ImportReport;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * Task 72: one branch's products from the sheet ProductsExport writes.
 *
 * Add and update only, keyed on `(sku, branch_id)` — the same unique key as the table, so an
 * existing row is updated rather than duplicated, and a new one is created. A new SKU next to the
 * name of an existing card changes that card's SKU (Task 295, super admin only). No deletion: a product
 * missing from the file still has stock movements and invoice lines.
 *
 * ⚠️ Three differences from the service catalogue import:
 *
 * 1. **`current_stock` is never written directly** — a column computed from `stock_movements` (an
 *    explicit rule in CLAUDE.md). Task 290: the file's quantity becomes an `opening_stock` movement
 *    for a product that has no movements at all, so importing the same file twice never doubles it.
 *    A product with movements keeps its balance (a file prepared in the morning would undo the day's
 *    sales), and a negative quantity is refused — both **out loud**, with the reason per row.
 * 2. **Category and unit are references, not text** — matched by name, and an unknown name rejects
 *    the row with its reason; no category is silently created from a products sheet.
 * 3. **The branch comes from the request, not the sheet** — the branch column in the export is for
 *    reading: the import assigns all its rows to the branch the user chose in the import dialog,
 *    which is what the dialog tells them explicitly.
 */
class ProductsImport implements ToCollection, WithHeadingRow
{
    use ReadsArabicHeadings;

    public const SKU = ['SKU', 'sku', 'رمز المنتج'];

    public const NAME = ['اسم المنتج', 'الاسم', 'name'];

    public const CATEGORY = ['الفئة', 'category'];

    public const UNIT = ['الوحدة', 'unit'];

    public const COST = ['سعر التكلفة', 'التكلفة', 'cost_price'];

    public const PRICE = ['سعر البيع', 'selling_price'];

    public const MIN_STOCK = ['الحد الأدنى', 'min_stock_level'];

    public const BARCODE = ['الباركود', 'barcode'];

    public const PRICING_TYPE = ['طريقة البيع', 'نوع التسعير', 'pricing_type'];

    /** The column of files from before `pricing_type` — "yes" = by the square meter. */
    public const SQM = ['بالمتر المربع', 'is_sqm'];

    public const PURCHASE_UNIT = ['وحدة الشراء', 'purchase_unit'];

    public const PURCHASE_FACTOR = ['معامل التحويل', 'purchase_unit_factor'];

    public const ACTIVE = ['نشط', 'active'];

    public const STOCK = ['المخزون الحالي', 'المخزون', 'current_stock'];

    public const POS_SALE = ['تفعيل البيع في نقطة البيع', 'تفعيل البيع في نقط البيع'];

    public const POS_COMMISSION = ['عمولة الموظفين %', 'عمولة الموظف'];

    public const DEDUCT_MATERIALS = ['خصم الخامات من العمولة', 'يتم خصم الخامات من العمولة'];

    public readonly ImportReport $report;

    /** @var array<string, int|null> */
    private array $categoryCache = [];

    /** @var array<string, int|null> */
    private array $unitCache = [];

    /** @var array<int, int> card id => the row of this file that wrote it */
    private array $writtenCards = [];

    /**
     * @param  bool  $canEditShared  only the super admin edits the shared data (the master card); anyone else updates their branch's row (price, cost, minimum, active state) and creates new ones.
     */
    public function __construct(private readonly int $branchId, bool $dryRun = false, private readonly bool $canEditShared = true)
    {
        $this->report = (new ImportReport($dryRun))
            ->declareCounter('productsCreated', 'منتجات جديدة', 'success')
            ->declareCounter('productsUpdated', 'منتجات محدَّثة', 'info')
            ->declareCounter('skuChanged', 'رموز محدَّثة', 'info')
            ->declareCounter('stockOpened', 'أرصدة افتتاحية', 'success')
            ->declareCounter('posEnabled', 'فُعّل بيعها في نقطة البيع', 'success')
            ->declareCounter('posStopped', 'أُوقف بيعها في نقطة البيع', 'warning')
            ->declareCounter('commissionChanged', 'عمولات محدَّثة', 'info')
            ->declareCounter('stockIgnored', 'كميات لم تُستورد', 'warning')
            ->declareCounter('skipped', 'صفوف متجاهَلة', 'warning');
    }

    /** @param  Collection<int, Collection<string, mixed>>  $rows */
    public function collection(Collection $rows): void
    {
        foreach ($rows as $index => $row) {
            $this->importRow($row, $index + 2);
        }
    }

    /** @param  Collection<string, mixed>  $row */
    private function importRow(Collection $row, int $number): void
    {
        if ($row->filter(fn ($value) => trim((string) $value) !== '')->isEmpty()) {
            return; // An empty row at the end of the sheet
        }

        $sku = $this->cell($row, self::SKU);
        $name = $this->cell($row, self::NAME);
        $label = $name ?? $sku ?? '—';

        if ($sku === null) {
            $this->skip($row, $number, $label, 'الصف بلا SKU — وهو مفتاح مطابقة المنتج');

            return;
        }

        $product = Product::query()->firstOrNew(['sku' => $sku, 'branch_id' => $this->branchId]);
        $existed = $product->exists;

        if (! $existed && $name === null) {
            $this->skip($row, $number, $sku, 'منتج جديد بلا اسم');

            return;
        }

        // The name the SKU carries now: the branch row's, or its card's when not linked here yet.
        $currentName = $existed ? $product->name : ProductMaster::query()->where('sku', strtoupper($sku))->value('name');

        // Task 302: only the super admin links another branch's card to this one.
        if (! $existed && ! $this->canEditShared && $currentName !== null) {
            $deleted = Product::onlyTrashed()->where('sku', strtoupper($sku))->where('branch_id', $this->branchId)->exists();
            $this->skip($row, $number, $label, $deleted
                ? 'المنتج محذوف من هذا الفرع — اطلب من مدير النظام إعادة ربطه'
                : "الرمز {$sku} مسجّل لمنتج غير مربوط بفرعك — اطلب من مدير النظام ربطه");

            return;
        }

        $nameDiffers = $name !== null && ArabicName::normalize($currentName) !== ArabicName::normalize($name);

        // A name that belongs to another card. Under a used SKU the row would overwrite a different
        // product; under a new one it is the same product with a new SKU (Task 295), which the super
        // admin's file writes on the card.
        $recoded = null;

        if ($nameDiffers) {
            $twins = ProductMaster::query()->where('name_key', ArabicName::normalize($name))->where('sku', '!=', strtoupper($sku))->get();
            $twin = $twins->first();

            if ($twin !== null) {
                $refusal = match (true) {
                    $currentName !== null => "الرمز {$sku} يخص «{$currentName}»، والاسم موجود برمز {$twin->sku} — صحّح الرمز",
                    ! $this->canEditShared && ! $twin->products()->where('branch_id', $this->branchId)->exists() => 'الاسم مسجّل لمنتج غير مربوط بفرعك — اطلب من مدير النظام ربطه',
                    ! $this->canEditShared => "الاسم موجود في البطاقات الرئيسية برمز {$twin->sku} — استعمل رمزها، وتغيير الرمز لمدير النظام",
                    $twins->count() > 1 => 'الاسم مكرر في البطاقات الرئيسية ('.$twins->pluck('sku')->join('، ').') — غيّر الرمز من البطاقة نفسها',
                    isset($this->writtenCards[$twin->id]) => "الاسم مكرر في الملف (الصف {$this->writtenCards[$twin->id]})",
                    mb_strlen($sku) > 100 => 'الرمز أطول من 100 حرف',
                    default => null,
                };

                if ($refusal !== null) {
                    $this->skip($row, $number, $label, $refusal);

                    return;
                }

                $recoded = $twin;
                $product = Product::query()->where('product_master_id', $twin->id)->where('branch_id', $this->branchId)->first() ?? $product;
                $existed = $product->exists;
            }
        }

        // Product::creating refuses a branch whose row was deleted, which would abort the whole file.
        if (! $existed && Product::onlyTrashed()->whereIn('sku', [strtoupper($sku), $recoded?->sku])->where('branch_id', $this->branchId)->exists()) {
            $this->skip($row, $number, $label, 'المنتج محذوف من هذا الفرع — أعد ربطه من «البطاقات الرئيسية» أولاً');

            return;
        }

        $editsShared = $this->canEditShared || ! $existed;
        $nameNote = match (true) {
            ! $nameDiffers || $currentName === null => null,
            $existed && $editsShared => "يتغيّر الاسم من «{$currentName}» إلى «{$name}»",
            default => "الاسم في الملف لم يُؤخذ: الرمز {$sku} يخص «{$currentName}»",
        };

        $categoryId = $this->resolveReference($row, self::CATEGORY, $this->categoryCache,
            // Task 237: a category the importing branch sees — not another branch's category of the
            // same name.
            fn (string $value) => ProductCategory::query()->visibleToBranch($this->branchId)->where('name', $value)->value('id'));

        if ($categoryId === false) {
            $this->skip($row, $number, $label, 'فئة غير معروفة: '.$this->cell($row, self::CATEGORY));

            return;
        }

        $unitId = $this->resolveReference($row, self::UNIT, $this->unitCache,
            fn (string $value) => ProductUnit::query()->where('name', $value)->value('id'));

        if ($unitId === false) {
            $this->skip($row, $number, $label, 'وحدة غير معروفة: '.$this->cell($row, self::UNIT));

            return;
        }

        $pricingType = $this->pricingType($row);

        if ($pricingType === false) {
            $this->skip($row, $number, $label, 'طريقة بيع غير معروفة: '.$this->cell($row, self::PRICING_TYPE));

            return;
        }

        $purchaseUnitId = $this->resolveReference($row, self::PURCHASE_UNIT, $this->unitCache,
            fn (string $value) => ProductUnit::query()->where('name', $value)->value('id'));
        $factor = $this->money($row, self::PURCHASE_FACTOR);

        if ($purchaseUnitId === false || $factor === false || ($purchaseUnitId !== null && ! ($factor > 0))) {
            $this->skip($row, $number, $label, 'وحدة شراء غير معروفة أو معامل تحويل غير صالح');

            return;
        }

        if (! $existed && ($categoryId === null || $unitId === null)) {
            $this->skip($row, $number, $label, 'منتج جديد بلا فئة أو وحدة');

            return;
        }

        $cost = $this->money($row, self::COST);
        $price = $this->money($row, self::PRICE);
        $minStock = $this->money($row, self::MIN_STOCK);
        $stock = $this->money($row, self::STOCK);

        if ($cost === false || $price === false || $minStock === false || $stock === false) {
            $this->skip($row, $number, $label, 'قيمة رقمية غير صالحة (سعر أو حد أدنى أو مخزون)');

            return;
        }

        if (! $existed && ($cost === null || $price === null)) {
            $this->skip($row, $number, $label, 'منتج جديد بلا سعر تكلفة أو سعر بيع');

            return;
        }

        $commission = $this->money($row, self::POS_COMMISSION);

        if ($commission === false || $commission < 0 || $commission > 100) {
            $this->skip($row, $number, $label, 'عمولة الموظفين يجب أن تكون رقماً بين 0 و100');

            return;
        }

        // Only after every check passed, so a skipped row leaves no changed SKU behind. The card
        // writes it on the row of every branch, and a branch without a row finds the card by it.
        if ($recoded !== null) {
            $nameNote = "يتغيّر الرمز من {$recoded->sku} إلى ".strtoupper($sku).' في كل الفروع';
            $recoded->update(['sku' => $sku]);
            $this->report->count('skuChanged');

            if ($existed) {
                $product->refresh();
            }
        }

        $product->fill(array_filter([
            ...($editsShared ? ['name' => $name, 'category_id' => $categoryId, 'unit_id' => $unitId] : []),
            'cost_price' => $cost,
            'selling_price' => $price,
            'min_stock_level' => $minStock,
        ], fn ($value) => $value !== null));

        if ($editsShared) {
            // The barcode is cleared by a deliberately emptied column, so it does not go through
            // the array_filter above.
            if ($row->has(self::headingKey(self::BARCODE[0]))) {
                $product->barcode = $this->cell($row, self::BARCODE);
            }

            $product->pricing_type = $pricingType ?? ($existed ? $product->pricing_type : ServicePricingTypeEnum::Unit);

            // The purchase unit is cleared by a deliberately emptied column, like the barcode.
            if ($row->has(self::headingKey(self::PURCHASE_UNIT[0]))) {
                $product->purchase_unit_id = $purchaseUnitId;
                $product->purchase_unit_factor = $purchaseUnitId !== null ? $factor : null;
            }
        }
        $product->is_active = $this->bool($row, self::ACTIVE, $existed ? (bool) $product->is_active : true);
        $product->save();
        $this->writtenCards[(int) $product->product_master_id] = $number;

        $this->report->count($existed ? 'productsUpdated' : 'productsCreated');
        $notes = array_filter([$nameNote, $this->openStock($product, $stock), $this->applyPosSale($product, $row, $commission), $this->applyDeductMaterials($product, $row)]);
        $this->report->row($number, $label, $existed ? 'update' : 'create', $notes === [] ? null : implode(' — ', $notes));
    }

    /**
     * Refuse a whole row. Its quantity goes unread with it, so the reason names it: a branch manager's
     * refused rows never reach openStock(), which is where the others are told about theirs.
     *
     * @param  Collection<string, mixed>  $row
     */
    private function skip(Collection $row, int $number, string $label, string $reason): void
    {
        $stock = $this->money($row, self::STOCK);

        // Empty and zero lose nothing; an invalid number is already the reason.
        $this->report->skip($number, $label, $stock ? "{$reason} — كمية الملف {$stock} لم تُستورد" : $reason);
    }

    /**
     * Task 290: the file's quantity as the opening balance of a product without movements.
     *
     * @return string|null why the quantity was not taken; null when it was, or when there was
     *                     nothing to take
     */
    private function openStock(Product $product, ?float $stock): ?string
    {
        if ($stock === null) {
            return null;
        }

        $stock = round($stock, 2);
        $hasMovements = $product->stockMovements()->exists();
        $balance = $hasMovements ? round((float) $product->current_stock, 2) : 0.0;

        // An untouched export re-imports in silence.
        if ($stock === $balance) {
            return null;
        }

        // The sign is checked here: RecordStockMovementAction takes abs(), so -90 would add 90.
        if (! $hasMovements && $stock > 0) {
            app(RecordStockMovementAction::class)->handle($product, StockMovementTypeEnum::OPENING_STOCK, $stock, [
                'unit_cost' => $product->cost_price,
                'notes' => 'رصيد افتتاحي من استيراد Excel',
            ]);
            $this->report->count('stockOpened');

            return null;
        }

        $this->report->count('stockIgnored');

        return $hasMovements
            ? "كمية الملف {$stock} لم تُؤخذ: للمنتج حركات سابقة ورصيده {$balance}، ويُعدَّل من جرد المخزون"
            : "كمية الملف سالبة ({$stock}) ولم تُؤخذ: أدخل الكمية الصحيحة من جرد المخزون";
    }

    /**
     * Selling in the POS and its commission. An empty cell means "not on sale" and "each employee's
     * base commission"; a file without the column (an older one) changes nothing. A rate equal to
     * the stored one leaves the employees' custom rates alone, so an untouched export is harmless.
     *
     * @param  Collection<string, mixed>  $row
     * @return string|null what the preview should point out
     */
    private function applyPosSale(Product $product, Collection $row, ?float $commission): ?string
    {
        $sell = app(SellProductAsServiceAction::class);
        $onSale = $product->isSoldInPos();
        $enable = $this->hasColumn($row, self::POS_SALE) ? $this->bool($row, self::POS_SALE, false) : $onSale;

        if (! $enable && ! $onSale) {
            return null;
        }

        if (! $enable) {
            $sell->stop($product);
            $this->report->count('posStopped');

            return 'يتوقف بيعه في نقطة البيع';
        }

        // Excel turns a typed "15%" into 0.15.
        $tooSmall = $commission > 0 && $commission < 1 ? "العمولة {$commission}% أقل من 1% — اكتب 15 وليس 15%" : null;

        if (! $onSale) {
            $sell->handle($product, $commission);

            // handle() keeps the earlier rates when none is given; an empty cell asks for the base.
            if ($commission === null && $this->hasColumn($row, self::POS_COMMISSION)) {
                $sell->setCommission($product->branchService()->first(), null);
            }
            $this->report->count('posEnabled');

            return $tooSmall;
        }

        $service = $product->branchService;
        $stored = (float) $service->base_commission_pct;
        $changed = match (true) {
            ! $this->hasColumn($row, self::POS_COMMISSION) => false,
            $commission === null => $stored > 0,
            // Always written: a stored zero also stands for "base commissions".
            $commission === 0.0 => true,
            default => round($commission, 2) !== $stored,
        };

        if (! $changed) {
            return null;
        }

        $sell->setCommission($service, $commission);
        $this->report->count('commissionChanged');

        return $tooSmall ?? 'تتغيّر عمولة كل الموظفين إلى '.($commission === null ? 'العمولة الأساسية' : "{$commission}%");
    }

    /**
     * Whether the cost comes off the employees' commission. An empty cell, like a file without the
     * column, leaves the choice as it is (client answer, 1 January 2027).
     *
     * @param  Collection<string, mixed>  $row
     * @return string|null what the preview should point out
     */
    private function applyDeductMaterials(Product $product, Collection $row): ?string
    {
        if ($this->cell($row, self::DEDUCT_MATERIALS) === null) {
            return null;
        }

        $deduct = $this->bool($row, self::DEDUCT_MATERIALS);
        // Queried again: applyPosSale() may have just created it.
        $service = $product->branchService()->first();

        if ($service === null) {
            return $deduct ? null : 'خيار خصم الخامات لم يُؤخذ: المنتج غير مفعّل في نقطة البيع';
        }

        if ($service->deduct_materials === $deduct) {
            return null;
        }

        $service->update(['deduct_materials' => $deduct]);

        return $deduct ? 'تُخصم الخامات من عمولة الموظفين' : 'لا تُخصم الخامات من عمولة الموظفين';
    }

    /**
     * The pricing type: from its own column, or from the "by square meter" column in old files.
     * null when there is no column (so it stays as it was), and false when the written text matches
     * no type.
     *
     * @param  Collection<string, mixed>  $row
     */
    private function pricingType(Collection $row): ServicePricingTypeEnum|false|null
    {
        $raw = $this->cell($row, self::PRICING_TYPE);

        if ($raw !== null) {
            return ServicePricingTypeEnum::fromLabel($raw) ?? false;
        }

        if ($this->cell($row, self::SQM) === null) {
            return null;
        }

        return $this->bool($row, self::SQM, false) ? ServicePricingTypeEnum::Sqm : ServicePricingTypeEnum::Unit;
    }

    /**
     * A reference id matched by name: null when there is no column or value, and false when a name
     * was written that matches nothing — a user error that is reported, not silently corrected.
     *
     * @param  Collection<string, mixed>  $row
     * @param  array<int, string>  $labels
     * @param  array<string, int|null>  $cache
     * @param  callable(string): (int|null)  $lookup
     */
    private function resolveReference(Collection $row, array $labels, array &$cache, callable $lookup): int|false|null
    {
        $value = $this->cell($row, $labels);

        if ($value === null) {
            return null;
        }

        if (! array_key_exists($value, $cache)) {
            $cache[$value] = $lookup($value);
        }

        return $cache[$value] ?? false;
    }
}
