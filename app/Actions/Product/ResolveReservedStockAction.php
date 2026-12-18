<?php

namespace App\Actions\Product;

use App\Enums\InvoiceStatusEnum;
use App\Enums\StockMovementTypeEnum;
use App\Models\BranchServiceMaterial;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceLine;
use App\Models\StockMovement;
use Illuminate\Support\Collection;

/**
 * تاسك 276: «المحجوز» — ما ستسحبه فواتير الخدمات غير المسدّدة (آجلة أو مدفوعة جزئياً) من
 * المخزون ولم تسحبه بعد: خامات خدماتها، والمنتج المبيع كخدمة (يُسحب مع أول دفعة). الكمية
 * بصيغة الصرف نفسها (`billableQty` × `consumptionFor`)، والسطر المسحوب يُعرف بصافي حركاته كما
 * في ConsumeServiceMaterialsAction::pendingLines. فاتورة المنتجات تسحب عند البيع فلا حجز لها.
 *
 * للعرض والتنبيه وحدهما — لا يمنع بيعاً (أجوبة العميل 17/12).
 */
class ResolveReservedStockAction
{
    /**
     * @param  iterable<int>  $productIds  صفوف الفروع
     * @return Collection<int, float> productId ⇒ الكمية المحجوزة
     */
    public function handle(iterable $productIds): Collection
    {
        $ids = collect($productIds)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        $ofProducts = fn ($q) => $q->whereIn('product_id', $ids);

        $lines = ServiceInvoiceLine::query()
            ->whereHas('invoice', fn ($q) => $q->whereIn('status', [InvoiceStatusEnum::DUE, InvoiceStatusEnum::PARTIALLY_PAID]))
            ->whereHas('branchService.materials', $ofProducts)
            ->with(['branchService.materials' => $ofProducts])
            ->get();

        $drawn = StockMovement::query()
            ->where('reference_type', ServiceInvoice::class)
            ->whereIn('service_invoice_line_id', $lines->modelKeys())
            ->whereIn('type', [StockMovementTypeEnum::SALE_OUT, StockMovementTypeEnum::RETURN_IN])
            ->groupBy('service_invoice_line_id', 'product_id')
            ->havingRaw('ROUND(SUM(qty), 2) < 0')
            ->pluck('service_invoice_line_id')
            ->flip();

        return $lines
            ->reject(fn (ServiceInvoiceLine $line) => $drawn->has($line->id))
            ->flatMap(fn (ServiceInvoiceLine $line) => $line->branchService->materials->map(fn (BranchServiceMaterial $m) => [
                'product' => $m->product_id,
                'qty' => $m->consumptionFor($line->billableQty()),
            ]))
            ->groupBy('product')
            ->map(fn (Collection $rows) => round($rows->sum('qty'), 2));
    }
}
