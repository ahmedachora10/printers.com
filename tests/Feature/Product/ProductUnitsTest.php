<?php

use App\Enums\PurchaseOrderStatusEnum;
use App\Enums\Roles;
use App\Enums\ServicePricingTypeEnum;
use App\Enums\StockMovementTypeEnum;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductInvoice;
use App\Models\ProductUnit;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Client answers (5 December 2026) — question 1: the linear meter and a purchase unit with a factor
 * (carton = 12 pieces, roll = 50 meters). Stock is always in the product's unit.
 */
describe('Product units: linear metre and purchase unit', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);
        $this->admin = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->admin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch->update(['owner_id' => $this->admin->id]);
        $this->accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->accountant->addRole(Roles::ACCOUNTANT->value);

        $this->category = ProductCategory::factory()->create();
        $this->piece = ProductUnit::factory()->create(['name' => 'قطعة']);
        $this->carton = ProductUnit::factory()->create(['name' => 'كرتون']);
    });

    $product = function (array $attrs = [], float $stock = 0): Product {
        $product = Product::factory()->create([
            'branch_id' => test()->branch->id,
            'category_id' => test()->category->id,
            'unit_id' => test()->piece->id,
            'cost_price' => 6,
            'selling_price' => 10,
            'current_stock' => 0,
            ...$attrs,
        ]);

        if ($stock > 0) {
            StockMovement::factory()->create([
                'product_id' => $product->id,
                'branch_id' => test()->branch->id,
                'type' => StockMovementTypeEnum::OPENING_STOCK,
                'qty' => $stock,
                'created_by' => test()->admin->id,
            ]);
        }

        return $product->refresh();
    };

    it('stores the pricing type and purchase unit from the product form', function () {
        $this->actingAs($this->admin)->post(route('inventory.products.store'), [
            'name' => 'بنر رول',
            'category_id' => $this->category->id,
            'unit_id' => $this->piece->id,
            'pricing_type' => 'linear',
            'purchase_unit_id' => $this->carton->id,
            'purchase_unit_factor' => 50,
            'cost_price' => 4,
            'selling_price' => 9,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $saved = Product::where('name', 'بنر رول')->firstOrFail();

        expect($saved->pricing_type)->toBe(ServicePricingTypeEnum::Linear)
            ->and($saved->is_sqm)->toBeFalse()
            ->and($saved->purchaseFactor())->toEqual(50.0);
    });

    it('sells a linear product by its length only and draws metres from stock', function () use ($product) {
        $banner = $product(['pricing_type' => 'linear', 'selling_price' => 20], stock: 30);

        // 250 cm × 2 pieces = 5 linear meters × 20 = 100
        $this->actingAs($this->accountant)->post(route('pos.product.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'paid',
            'lines' => [[
                'product_id' => $banner->id,
                'qty' => 5,
                'width_cm' => 250,
                'pieces' => 2,
                'unit_price' => 20,
                'discount_pct' => 0,
            ]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $line = ProductInvoice::firstOrFail()->lines()->firstOrFail();

        expect($line->qty)->toEqual(5)
            ->and($line->height_cm)->toBeNull()
            ->and((float) $line->subtotal)->toEqual(100.00)
            ->and($banner->refresh()->current_stock)->toEqual(25);
    });

    it('refuses a linear line without a length', function () use ($product) {
        $banner = $product(['pricing_type' => 'linear'], stock: 30);

        $this->actingAs($this->accountant)->post(route('pos.product.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'paid',
            'lines' => [['product_id' => $banner->id, 'qty' => 1, 'unit_price' => 10, 'discount_pct' => 0]],
        ])->assertSessionHasErrors('lines');
    });

    it('receives a purchase order in cartons and stocks pieces at the per-piece cost', function () use ($product) {
        $pens = $product(['purchase_unit_id' => $this->carton->id, 'purchase_unit_factor' => 12]);
        $supplier = Supplier::factory()->create(['branch_id' => $this->branch->id]);

        $this->actingAs($this->admin)->post(route('inventory.purchase-orders.store'), [
            'supplier_id' => $supplier->id,
            'order_date' => now()->format('Y-m-d'),
            // 3 cartons at 60 SAR per carton
            'lines' => [['product_id' => $pens->id, 'ordered_qty' => 3, 'unit_cost' => 60]],
        ])->assertRedirect();

        $po = PurchaseOrder::latest('id')->firstOrFail();
        $line = $po->lines()->firstOrFail();

        expect($line->unit_factor)->toEqual(12.0)
            ->and($line->unit_id)->toBe($this->carton->id);

        $po->update(['status' => PurchaseOrderStatusEnum::SENT]);
        $this->post(route('inventory.purchase-orders.receive', $po), [
            'receipts' => [['line_id' => $line->id, 'qty' => 2]],
        ])->assertRedirect();

        $movement = StockMovement::where('product_id', $pens->id)->where('type', StockMovementTypeEnum::PURCHASE_IN)->firstOrFail();

        // Two cartons × 12 = 24 pieces, and 60 ÷ 12 = 5 SAR per piece
        expect($pens->refresh()->current_stock)->toEqual(24)
            ->and((float) $movement->unit_cost)->toEqual(5.0)
            ->and($line->refresh()->received_qty)->toEqual(2);
    });

    it('keeps the factor snapshot when the product changes after ordering', function () use ($product) {
        $pens = $product(['purchase_unit_id' => $this->carton->id, 'purchase_unit_factor' => 12]);
        $supplier = Supplier::factory()->create(['branch_id' => $this->branch->id]);

        $this->actingAs($this->admin)->post(route('inventory.purchase-orders.store'), [
            'supplier_id' => $supplier->id,
            'order_date' => now()->format('Y-m-d'),
            'lines' => [['product_id' => $pens->id, 'ordered_qty' => 1, 'unit_cost' => 60]],
        ]);

        $pens->update(['purchase_unit_factor' => 24]);
        $po = PurchaseOrder::latest('id')->firstOrFail();
        $po->update(['status' => PurchaseOrderStatusEnum::SENT]);

        $this->post(route('inventory.purchase-orders.receive', $po), [
            'receipts' => [['line_id' => $po->lines()->firstOrFail()->id, 'qty' => 1]],
        ]);

        expect($pens->refresh()->current_stock)->toEqual(12);
    });

    it('lets a super admin manage units but not delete one in use', function () use ($product) {
        $superAdmin = User::factory()->create();
        $superAdmin->addRole(Roles::SUPER_ADMIN->value);
        $product();

        $this->actingAs($superAdmin)->post(route('product-units.store'), ['name' => 'رول'])->assertRedirect();
        expect(ProductUnit::where('name', 'رول')->exists())->toBeTrue();

        $this->delete(route('product-units.destroy', $this->piece))->assertSessionHasErrors('unit');
        $this->delete(route('product-units.destroy', $this->carton))->assertSessionHasNoErrors();
        expect(ProductUnit::find($this->carton->id))->toBeNull();

        $this->actingAs($this->admin)->post(route('product-units.store'), ['name' => 'بكج'])->assertForbidden();
    });

    it('mirrors a linear product to its employee-POS service', function () use ($product) {
        $banner = $product(['pricing_type' => 'linear']);

        $this->actingAs($this->admin)->post(route('inventory.products.sell-as-service', $banner), ['commission_pct' => 5]);

        expect($banner->refresh()->branchService->pricing_type)->toBe(ServicePricingTypeEnum::Linear);
    });
});
