<?php

namespace App\Actions\Product;

use App\Actions\BranchService\AttachBranchServiceAction;
use App\Actions\BranchService\SyncBranchServiceMaterialsAction;
use App\Actions\UserService\SeedUserServiceCommissionsAction;
use App\Models\BranchService;
use App\Models\Product;
use App\Models\ServiceTemplate;
use App\Models\UserService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Sell as a service": the product is sold from the employee screen as an ordinary service line, so
 * it gets everything services have — approval, commission, helpers, agents, shipping and returns —
 * through the same code.
 *
 * A branch service linked to it (`branch_services.product_id`) is created once, on a template
 * private to its branch, with the product itself at quantity 1 as its material — that is where
 * stock is drawn. It then follows the product on every save ({@see sync()}): name, selling price,
 * cost and status.
 *
 * The cost is written as the "materials cost", so it comes off the commission base: commission is
 * on the profit, unless `deduct_materials` is turned off for it. A product with zero cost becomes an open-cost service whose cost the employee
 * types at the sale (Task 77).
 */
class SellProductAsServiceAction
{
    public function __construct(
        private readonly AttachBranchServiceAction $attach,
        private readonly SyncBranchServiceMaterialsAction $syncMaterials,
        private readonly SeedUserServiceCommissionsAction $seedCommissions,
    ) {}

    /** @param  float|null  $commissionPct  null = each employee's base commission (Task 277), a number = for everyone. */
    public function handle(Product $product, ?float $commissionPct): BranchService
    {
        return DB::transaction(function () use ($product, $commissionPct): BranchService {
            $existing = $product->branchService;

            if ($existing !== null && $existing->product_sale_stopped_at === null) {
                return $existing;
            }

            // Converting again after stopping: the same service comes back — no duplicate template
            // — and the entered rate applies to all employees as in the first conversion; without a
            // rate the existing rows stay and missing ones are filled with the base commission.
            if ($existing !== null) {
                $existing->update([
                    'product_sale_stopped_at' => null,
                    'base_commission_pct' => $commissionPct ?? 0,
                    ...$this->mirrored($product),
                ]);
                $commissionPct !== null
                    ? $this->setCommission($existing, $commissionPct)
                    : $this->seedCommissions->handle($existing);

                return $existing;
            }

            $template = ServiceTemplate::create([
                'branch_id' => $product->branch_id,
                'name' => $product->name,
                'is_active' => true,
            ]);

            $branchService = $this->attach->handle([
                'service_template_id' => $template->id,
                'branch_id' => $product->branch_id,
                'product_id' => $product->id,
                'base_commission_pct' => $commissionPct ?? 0,
                'max_discount_pct' => 0,
                // Employee commission rows at the entered rate, or each one's base commission if
                // none was entered.
                'seed_commission_pct' => $commissionPct,
                ...$this->mirrored($product),
            ]);

            $this->syncMaterials->handle($branchService, [
                ['product_id' => $product->id, 'qty_per_unit' => 1, 'waste_pct' => 0],
            ]);

            return $branchService;
        });
    }

    /**
     * One commission for every employee, replacing the custom ones (a fixed amount too, since it
     * would win over the rate): the given rate, or each employee's base commission when null.
     */
    public function setCommission(BranchService $branchService, ?float $pct): void
    {
        DB::transaction(function () use ($branchService, $pct): void {
            $branchService->update(['base_commission_pct' => $pct ?? 0]);

            UserService::where('branch_service_id', $branchService->id)->with('user:id,base_commission_pct')->get()
                ->each(fn (UserService $row) => $row->update([
                    'commission_override_pct' => $pct ?? $row->user?->base_commission_pct ?? 0,
                    'commission_amount' => null,
                ]));

            $this->seedCommissions->handle($branchService, $pct);
        });
    }

    /**
     * "Convert to products" (client answers, 5 December 2026): an existing service becomes the
     * linked product — on the **same row** (`branch_service.id`), so nothing on it is lost:
     * employee and agent commissions, favourites, limits, note examples and every old invoice.
     *
     * A general template (or one shared with other branches) is copied for the branch and the
     * service repointed to it, because `sync()` renames the template after the product and must not
     * affect the other branches' services.
     */
    public function adopt(BranchService $branchService, Product $product): BranchService
    {
        $this->assertAdoptable($branchService, $product);

        return DB::transaction(function () use ($branchService, $product): BranchService {
            $template = $branchService->serviceTemplate;
            $shared = $template->branch_id === null
                || BranchService::where('service_template_id', $template->id)->whereKeyNot($branchService->id)->exists();

            if ($shared) {
                $own = ServiceTemplate::create([
                    'branch_id' => $branchService->branch_id,
                    'name' => $template->name,
                    'description' => $template->description,
                    'sort_order' => $template->sort_order,
                    'is_active' => true,
                ]);
                $branchService->service_template_id = $own->id;
            }

            $branchService->product_id = $product->id;
            $branchService->product_sale_stopped_at = null;
            $branchService->save();

            // Materials = the existing ones + the product itself at quantity 1 — that is where
            // stock is drawn.
            $materials = $branchService->materials()->get(['product_id', 'qty_per_unit', 'waste_pct'])
                ->reject(fn ($m) => $m->product_id === $product->id)
                ->map(fn ($m) => ['product_id' => $m->product_id, 'qty_per_unit' => (float) $m->qty_per_unit, 'waste_pct' => (float) $m->waste_pct])
                ->push(['product_id' => $product->id, 'qty_per_unit' => 1, 'waste_pct' => 0])
                ->values()
                ->all();
            $this->syncMaterials->handle($branchService, $materials);

            $this->sync($product);

            activity('services')
                ->performedOn($branchService)
                ->withProperties(['product_id' => $product->id, 'product' => $product->name])
                ->log('تحويل خدمة إلى منتج');

            return $branchService->refresh();
        });
    }

    private function assertAdoptable(BranchService $branchService, Product $product): void
    {
        $message = match (true) {
            $branchService->product_id !== null => 'الخدمة مربوطة بمنتج من قبل.',
            BranchService::where('product_id', $product->id)->exists() => "المنتج «{$product->name}» مربوط بخدمة أخرى.",
            $branchService->branch_id !== $product->branch_id => 'الخدمة والمنتج في فرعين مختلفين.',
            $branchService->pricing_type !== $product->pricing_type => "طريقة بيع «{$product->name}» ({$product->pricing_type->label()}) تخالف الخدمة ({$branchService->pricing_type->label()}) — عدّل إحداهما أولاً.",
            default => null,
        };

        if ($message !== null) {
            throw ValidationException::withMessages(['rows' => $message]);
        }
    }

    /**
     * "Stop selling as a service": the product becomes just a product again. The service is
     * disabled, not deleted — open invoices on it complete normally and draw their stock on
     * payment.
     */
    public function stop(Product $product): void
    {
        $product->branchService?->update(['product_sale_stopped_at' => now(), 'is_active' => false]);
    }

    /** Called when the product is saved or deleted (Product::booted). */
    public function sync(Product $product): void
    {
        $branchService = $product->branchService()->with('serviceTemplate')->first();

        // A stopped service does not follow the product's status, or activating the product would
        // bring it back to the employee screen.
        if ($branchService === null || $branchService->product_sale_stopped_at !== null) {
            return;
        }

        DB::transaction(function () use ($product, $branchService): void {
            $branchService->serviceTemplate?->update(['name' => $product->name]);
            $branchService->update($this->mirrored($product));
        });
    }

    /** @return array<string, mixed> What the service takes from the product */
    private function mirrored(Product $product): array
    {
        return [
            'pricing_type' => $product->pricing_type->value,
            // "Unit price": the price per piece or per meter, which fills the line in the POS.
            'price_per_sqm' => $product->selling_price,
            // Task 241: quantity tiers in the same shape — the employee sells with the product's
            // tiers and limits.
            'price_tiers' => $product->price_tiers,
            'has_materials' => true,
            'materials_cost' => $product->cost_price,
            'is_active' => $product->is_active && ! $product->trashed(),
        ];
    }
}
