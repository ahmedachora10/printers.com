<?php

namespace App\Console\Commands;

use App\Actions\StockMovement\RecordStockMovementAction;
use App\Enums\Roles;
use App\Enums\StockMovementTypeEnum;
use App\Models\BranchService;
use App\Models\BranchServiceMaterial;
use App\Models\Product;
use App\Models\ProductInvoiceLine;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * أجوبة العميل (5 ديسمبر 2026) — السؤال 3: أرصدة المخزون الحالية تجريبية،
 * تُصفَّر ثم تُدخل الأرصدة الافتتاحية الصحيحة من جديد. يُشغَّل مرةً واحدة بعد
 * نسخة احتياطية كاملة.
 *
 * تصفيرٌ «هجين» يحترم دفتر المخزون غير القابل للتعديل:
 *  1. كل منتج رصيده ≠ 0 ← حركة تسوية بالفرق (لا يُحذف شيء من stock_movements).
 *  2. منتج لم يُستعمل قط ← يُحذف حذفاً ناعماً.
 *  3. المستعمل (في فاتورة، أو مربوط بخدمة، أو خامة خدمة، أو سُحب لبيع) يبقى برصيد صفر.
 *
 * بدون --force يعرض الأعداد فقط.
 */
class ResetTrialInventoryCommand extends Command
{
    protected $signature = 'inventory:reset-trial
        {--branch=* : فروع بعينها (المعرّف) — الافتراضي كل الفروع}
        {--user= : معرّف السوبر أدمن الذي تُنسب إليه حركات التسوية — الافتراضي أول سوبر أدمن}
        {--force : التنفيذ فعلاً بدل العرض}';

    protected $description = 'تصفير المخزون التجريبي: تسوية كل الأرصدة إلى صفر وحذف المنتجات غير المستعملة (ناعماً)';

    public function handle(RecordStockMovementAction $record): int
    {
        $user = $this->option('user')
            ? User::find($this->option('user'))
            : User::whereHas('roles', fn ($q) => $q->where('name', Roles::SUPER_ADMIN->value))->orderBy('id')->first();

        if ($user === null) {
            $this->error('لا يوجد مستخدم تُنسب إليه حركات التسوية — مرّر --user=');

            return self::FAILURE;
        }

        $products = Product::query()
            ->when($this->option('branch'), fn ($q, $branches) => $q->whereIn('branch_id', $branches))
            ->get();

        $used = $this->usedProductIds();
        $toZero = $products->filter(fn (Product $p) => round((float) $p->current_stock, 2) != 0.0);
        $toDelete = $products->reject(fn (Product $p) => isset($used[$p->id]));

        $this->table(['البيان', 'العدد'], [
            ['منتجات في النطاق', $products->count()],
            ['أرصدة تُسوّى إلى صفر', $toZero->count()],
            ['منتجات غير مستعملة تُحذف (ناعماً)', $toDelete->count()],
            ['منتجات مستعملة تبقى برصيد صفر', $products->count() - $toDelete->count()],
        ]);

        if (! $this->option('force')) {
            $this->warn('عرضٌ فقط. خذ نسخة احتياطية ثم أعد التشغيل بـ --force للتنفيذ.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($toZero, $toDelete, $record, $user): void {
            foreach ($toZero as $product) {
                $stock = round((float) $product->current_stock, 2);

                $record->handle(
                    $product,
                    $stock > 0 ? StockMovementTypeEnum::ADJUSTMENT_OUT : StockMovementTypeEnum::ADJUSTMENT_IN,
                    abs($stock),
                    ['notes' => 'تصفير مخزون تجريبي', 'created_by' => $user->id, 'silent' => true],
                );
            }

            $toDelete->each(fn (Product $product) => $product->delete());
        });

        $this->info('تم التصفير. أدخل الأرصدة الافتتاحية الصحيحة من شاشة المخزون أو من نافذة التحويل.');

        return self::SUCCESS;
    }

    /**
     * منتجاتٌ لها أثرٌ لا يُمحى: سطر فاتورة منتجات، خدمة مربوطة به («بيع كخدمة»)،
     * خامةٌ في خدمة، أو سحبٌ/إرجاعٌ لبيع.
     *
     * @return array<int, true>
     */
    private function usedProductIds(): array
    {
        return collect()
            ->merge(ProductInvoiceLine::query()->whereNotNull('product_id')->distinct()->pluck('product_id'))
            ->merge(BranchService::query()->whereNotNull('product_id')->pluck('product_id'))
            ->merge(BranchServiceMaterial::query()->distinct()->pluck('product_id'))
            ->merge(StockMovement::query()
                ->whereIn('type', [StockMovementTypeEnum::SALE_OUT, StockMovementTypeEnum::RETURN_IN])
                ->distinct()
                ->pluck('product_id'))
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }
}
