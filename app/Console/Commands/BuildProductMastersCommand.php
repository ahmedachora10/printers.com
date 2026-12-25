<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\ProductMaster;
use App\Support\ArabicName;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Client answers (10 December): the existing copies of a product across branches are gathered into
 * one master card — by SKU first, then by matching name after normalization. Run once after
 * deployment and a backup; without --force it only shows the report for review with the client.
 *
 * - The card takes the shared data from the oldest copy, and it is written to the others (the
 *   report lists every difference in name/category/unit/selling method before it is unified).
 * - A group with two copies in one branch is not merged by name: it is split by SKU alone and
 *   mentioned.
 * - A copy matching an existing card (created after deployment) is linked to it.
 */
class BuildProductMastersCommand extends Command
{
    protected $signature = 'inventory:build-masters {--force : التنفيذ فعلاً بدل عرض التقرير}';

    protected $description = 'جمع نسخ المنتج في الفروع في بطاقات رئيسية (بالرمز ثم بالاسم)';

    public function handle(): int
    {
        $rows = Product::withTrashed()->whereNull('product_master_id')->orderBy('id')->get();

        if ($rows->isEmpty()) {
            $this->info('كل المنتجات مربوطة ببطاقات.');

            return self::SUCCESS;
        }

        [$groups, $split] = $this->group($rows);

        $merged = $groups->filter(fn (Collection $g) => $g->count() > 1);
        $this->table(['البيان', 'العدد'], [
            ['نسخ بلا بطاقة', $rows->count()],
            ['بطاقات ستُنشأ أو تُستعمل', $groups->count()],
            ['بطاقات تجمع أكثر من فرع', $merged->count()],
            ['مجموعات قُسمت بالرمز (نسختان لفرعٍ واحد بالاسم نفسه)', $split->count()],
        ]);

        $this->reportDifferences($merged);

        if ($split->isNotEmpty()) {
            $this->warn('أسماء مكرَّرة داخل فرعٍ واحد — بقيت بطاقاتٍ منفصلة، راجعها يدوياً:');
            $this->table(['الاسم', 'الفرع', 'الرموز'], $split->all());
        }

        if (! $this->option('force')) {
            $this->warn('عرضٌ فقط. خذ نسخة احتياطية وراجع التقرير، ثم أعد التشغيل بـ --force.');

            return self::SUCCESS;
        }

        DB::transaction(fn () => $groups->each(fn (Collection $group) => $this->attach($group)));

        $this->info('تم ربط '.$rows->count().' نسخة بـ '.$groups->count().' بطاقة.');

        return self::SUCCESS;
    }

    /**
     * Union of groups: two copies are in one group if they share a SKU or a normalized name —
     * unless the name gathers two copies in one branch, in which case that group is split by SKU
     * alone.
     *
     * @param  Collection<int, Product>  $rows
     * @return array{0: Collection<int, Collection<int, Product>>, 1: Collection<int, array<int, string>>}
     */
    private function group(Collection $rows): array
    {
        $parent = [];
        $find = function (int $id) use (&$parent, &$find): int {
            return $parent[$id] === $id ? $id : ($parent[$id] = $find($parent[$id]));
        };
        $union = function (Collection $ids) use (&$parent, $find): void {
            $root = $find($ids->first());
            $ids->each(function (int $id) use (&$parent, $find, $root) {
                $parent[$find($id)] = $root;
            });
        };

        $rows->each(function (Product $p) use (&$parent) {
            $parent[$p->id] = $p->id;
        });
        $rows->groupBy(fn (Product $p) => $this->skuKey($p))->each(fn ($g) => $union($g->pluck('id')));
        $bySku = $rows->groupBy(fn (Product $p) => $find($p->id));

        $rows->groupBy(fn (Product $p) => ArabicName::normalize($p->name))->each(fn ($g) => $union($g->pluck('id')));
        $groups = $rows->groupBy(fn (Product $p) => $find($p->id))->values();

        $split = collect();
        $groups = $groups->flatMap(function (Collection $group) use ($bySku, $split) {
            if ($group->pluck('branch_id')->duplicates()->isEmpty()) {
                return [$group];
            }

            $group->groupBy('branch_id')->filter(fn ($g) => $g->count() > 1)
                ->each(fn ($g, $branchId) => $split->push([$g->first()->name, $branchId, $g->pluck('sku')->implode('، ')]));

            // A SKU is unique per branch, so SKU groups do not collide.
            return $bySku->filter(fn (Collection $g) => $group->contains('id', $g->first()->id))->values();
        })->values();

        return [$groups, $split];
    }

    /** @param  Collection<int, Collection<int, Product>>  $merged */
    private function reportDifferences(Collection $merged): void
    {
        $diffs = $merged->flatMap(function (Collection $group) {
            $oldest = $group->first();

            return $group->skip(1)->flatMap(fn (Product $p) => collect(['name' => 'الاسم', 'sku' => 'الرمز', 'category_id' => 'الفئة', 'unit_id' => 'الوحدة', 'pricing_type' => 'طريقة البيع'])
                ->filter(fn ($label, $field) => $p->{$field} != $oldest->{$field})
                ->map(fn ($label, $field) => [$oldest->name, $p->branch_id, $label, $this->show($p, $field), $this->show($oldest, $field)])
                ->values());
        });

        if ($diffs->isNotEmpty()) {
            $this->warn('اختلافات ستُوحَّد على بيانات أقدم نسخة:');
            $this->table(['المنتج', 'الفرع', 'الحقل', 'القيمة الحالية', 'تصبح'], $diffs->all());
        }
    }

    /** @param  Collection<int, Product>  $group */
    private function attach(Collection $group): void
    {
        $oldest = $group->first();

        // An existing card qualifies as long as it has no row in the group's branches.
        $free = fn ($q) => $q->whereDoesntHave('products', fn ($q) => $q->withTrashed()->whereIn('branch_id', $group->pluck('branch_id')));

        $master = ProductMaster::query()->whereIn('sku', $group->map(fn (Product $p) => $this->skuKey($p))->filter())->tap($free)->first()
            ?? ProductMaster::query()->where('name_key', ArabicName::normalize($oldest->name))->tap($free)->first()
            ?? ProductMaster::create($oldest->only(ProductMaster::SHARED));

        Product::fromMaster(fn () => $group->each(fn (Product $p) => $p
            ->fill(['product_master_id' => $master->id, ...$master->only(ProductMaster::SHARED)])
            ->save()));
    }

    private function skuKey(Product $product): string
    {
        return strtoupper(trim((string) $product->sku));
    }

    private function show(Product $product, string $field): string
    {
        $value = $product->{$field};

        return (string) ($value instanceof \BackedEnum ? $value->value : $value);
    }
}
