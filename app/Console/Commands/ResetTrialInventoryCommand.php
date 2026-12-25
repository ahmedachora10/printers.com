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
 * Client answers (5 December 2026) — question 3: current stock balances are trial ones, to be
 * zeroed before the correct opening balances are entered again. Run once after a full backup.
 *
 * A "hybrid" reset that respects the immutable stock ledger:
 *  1. every product with a balance ≠ 0 → an adjustment movement for the difference (nothing is
 *     deleted from stock_movements).
 *  2. a product never used → soft-deleted.
 *  3. a used one (on an invoice, linked to a service, a service material, or drawn for a sale)
 *     stays with a zero balance.
 *
 * Without --force it only shows the counts.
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
     * Products with a trace that cannot be erased: a product invoice line, a service linked to it
     * ("sell as a service"), a material in a service, or a draw/return for a sale.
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
