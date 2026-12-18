<?php

namespace App\Actions\ProductMaster;

use App\Enums\StockMovementTypeEnum;
use App\Models\Product;
use App\Models\ProductMaster;
use App\Models\PurchaseOrderLine;
use App\Models\StockMovement;
use App\Models\StockTransferLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * حذف البطاقة الرئيسية مع متغيّراتها وصفوف فروعها (تاسك 263، أجوبة العميل 17/12):
 * فقط إن لم تُبع ولم تُشترَ ولم تُنقل — الرصيد الافتتاحي والتسويات لا تمنع (أُضيفت
 * بالخطأ). وإلا تُوقف في كل الفروع ({@see deactivate}) حفاظاً على السجلات.
 */
class DeleteProductMasterAction
{
    public function handle(ProductMaster $master): void
    {
        $masters = $master->variants()->get()->push($master);
        $productIds = Product::withTrashed()->whereIn('product_master_id', $masters->modelKeys())->pluck('id');

        if (StockMovement::query()->whereIn('product_id', $productIds)
            ->whereNotIn('type', [StockMovementTypeEnum::OPENING_STOCK, StockMovementTypeEnum::ADJUSTMENT_IN, StockMovementTypeEnum::ADJUSTMENT_OUT])->exists()
            || DB::table('product_invoice_lines')->whereIn('product_id', $productIds)->exists()
            || DB::table('service_invoice_lines')->join('branch_services', 'branch_services.id', '=', 'service_invoice_lines.branch_service_id')
                ->whereIn('branch_services.product_id', $productIds)->exists()
            || PurchaseOrderLine::query()->whereIn('product_id', $productIds)->exists()
            || StockTransferLine::query()->whereIn('product_master_id', $masters->modelKeys())->exists()) {
            throw ValidationException::withMessages(['productMaster' => 'للمنتج مبيعات أو مشتريات أو نقل — أوقفه في كل الفروع بدل حذفه.']);
        }

        DB::transaction(fn () => $masters->each(function (ProductMaster $m): void {
            // يتحرّر الرمز لمنتجٍ جديد: UNIQUE على البطاقة وعلى (الرمز، الفرع) يشمل المحذوف،
            // والحفظ يكتبه على صفوف الفروع كلها (pushToBranches).
            $m->update(['sku' => "{$m->sku}-DEL{$m->id}"]);
            $m->products->each->delete();
            $m->delete();
        }));
    }

    /** «إيقاف في كل الفروع»: صفوف البطاقة ومتغيّراتها — بأحداثها، فتتوقف خدمة المنتج معها. */
    public function deactivate(ProductMaster $master): void
    {
        DB::transaction(fn () => Product::query()
            ->whereIn('product_master_id', $master->variants()->pluck('id')->push($master->id))
            ->where('is_active', true)
            ->get()
            ->each->update(['is_active' => false]));
    }
}
