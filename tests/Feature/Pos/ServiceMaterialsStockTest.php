<?php

use App\Actions\Product\ResolveReservedStockAction;
use App\Enums\Roles;
use App\Enums\ServicePricingTypeEnum;
use App\Enums\StockMovementTypeEnum;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\BranchServiceMaterial;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\ServiceInvoice;
use App\Models\ServiceTemplate;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** A branch service, by the piece or by the square meter. */
function stockService(array $attrs = []): BranchService
{
    $template = ServiceTemplate::factory()->create();

    BranchService::create(array_merge([
        'branch_id' => test()->branch->id,
        'service_template_id' => $template->id,
        'base_commission_pct' => 50,
        'max_discount_pct' => 50,
        'has_materials' => false,
        'materials_cost' => 0,
        'is_active' => true,
    ], $attrs));

    $service = BranchService::where('branch_id', test()->branch->id)
        ->where('service_template_id', $template->id)
        ->firstOrFail();

    UserService::create([
        'user_id' => test()->employee->id,
        'branch_service_id' => $service->id,
        'commission_override_pct' => 50,
    ]);

    return $service;
}

/** A product in the branch's stock with an opening balance. */
function stockProduct(float $openingStock, array $attrs = []): Product
{
    $product = Product::factory()->create(array_merge([
        'branch_id' => test()->branch->id,
        'category_id' => test()->category->id,
        'unit_id' => test()->unit->id,
        'cost_price' => 4.00,
        'selling_price' => 10.00,
        'min_stock_level' => 0,
        'current_stock' => 0,
    ], $attrs));

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'branch_id' => test()->branch->id,
        'type' => StockMovementTypeEnum::OPENING_STOCK,
        'qty' => $openingStock,
        'created_by' => test()->branchAdmin->id,
    ]);

    return $product->refresh();
}

/** Linking a product to a service as a material consumed at a set quantity per unit. */
function linkMaterial(BranchService $service, Product $product, float $qtyPerUnit, float $wastePct = 0): BranchServiceMaterial
{
    return BranchServiceMaterial::create([
        'branch_service_id' => $service->id,
        'product_id' => $product->id,
        'qty_per_unit' => $qtyPerUnit,
        'waste_pct' => $wastePct,
    ]);
}

/** A due service invoice of a single line. */
function stockPayload(BranchService $service, array $lineAttrs = [], array $overrides = []): array
{
    return array_merge([
        'payment_method_id' => paymentMethodId(),
        'status' => 'due',
        'lines' => [array_merge([
            'branch_service_id' => $service->id,
            'qty' => 1,
            'unit_price' => 100,
            'discount_pct' => 0,
        ], $lineAttrs)],
    ], $overrides);
}

function approveStockInvoice(ServiceInvoice $invoice): void
{
    test()->actingAs(test()->branchAdmin)
        ->patch(route('invoices.service.pay', payable($invoice)))
        ->assertRedirect();

    test()->actingAs(test()->employee);
}

describe('Service materials drawn from stock (تاسك 50 + شقّ المخزون من 54)', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);

        // Branch admins are linked through branches.owner_id, not users.branch_id.
        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch->update(['owner_id' => $this->branchAdmin->id]);

        $this->category = ProductCategory::factory()->create();
        $this->unit = ProductUnit::factory()->create();

        $this->actingAs($this->employee);
    });

    // ---- Deducted on approval, not on creation --------------------------------

    it('draws nothing while the invoice is still due', function () {
        $service = stockService();
        $product = stockProduct(100);
        linkMaterial($service, $product, 2);

        $this->post(route('pos.service.store'), stockPayload($service, ['qty' => 3]))->assertRedirect();

        expect($product->refresh()->current_stock)->toEqual(100.0)
            ->and(StockMovement::where('type', StockMovementTypeEnum::SALE_OUT)->count())->toBe(0);
    });

    it('draws qty_per_unit × line qty out of stock when the invoice is approved', function () {
        $service = stockService();
        $product = stockProduct(100);
        linkMaterial($service, $product, 2);

        $this->post(route('pos.service.store'), stockPayload($service, ['qty' => 3]))->assertRedirect();
        approveStockInvoice(ServiceInvoice::firstOrFail());

        // 2 per piece × 3 pieces = 6
        expect($product->refresh()->current_stock)->toEqual(94.0);

        $movement = StockMovement::where('type', StockMovementTypeEnum::SALE_OUT)->firstOrFail();

        expect((float) $movement->qty)->toEqual(-6.0)
            ->and($movement->reference_type)->toBe(ServiceInvoice::class)
            ->and($movement->reference_id)->toBe(ServiceInvoice::firstOrFail()->id);
    });

    it('draws every material the service defines', function () {
        $service = stockService();
        $vinyl = stockProduct(100);
        $ink = stockProduct(50);
        linkMaterial($service, $vinyl, 2);
        linkMaterial($service, $ink, 0.5);

        $this->post(route('pos.service.store'), stockPayload($service, ['qty' => 4]))->assertRedirect();
        approveStockInvoice(ServiceInvoice::firstOrFail());

        expect($vinyl->refresh()->current_stock)->toEqual(92.0)
            ->and($ink->refresh()->current_stock)->toEqual(48.0);
    });

    it('moves no stock for a service with no materials defined', function () {
        $service = stockService(['has_materials' => true, 'materials_cost' => 20]);
        $product = stockProduct(100);

        $this->post(route('pos.service.store'), stockPayload($service))->assertRedirect();
        approveStockInvoice(ServiceInvoice::firstOrFail());

        expect($product->refresh()->current_stock)->toEqual(100.0)
            ->and(StockMovement::where('type', StockMovementTypeEnum::SALE_OUT)->count())->toBe(0);
    });

    it('draws the materials immediately for an invoice created already paid', function () {
        $service = stockService();
        $product = stockProduct(100);
        linkMaterial($service, $product, 2);

        // Only the branch manager creates a paid invoice — the employee is confined to due ones
        // (Task M12).
        UserService::create([
            'user_id' => $this->branchAdmin->id,
            'branch_service_id' => $service->id,
            'commission_override_pct' => 50,
        ]);

        $this->actingAs($this->branchAdmin)
            ->post(route('pos.service.store'), stockPayload($service, ['qty' => 2], ['status' => 'paid']))
            ->assertRedirect();

        expect($product->refresh()->current_stock)->toEqual(96.0);
    });

    // ---- A service priced by the square meter consumes by area --------------------

    it('consumes a sqm service by area, not by piece count', function () {
        $service = stockService([
            'pricing_type' => ServicePricingTypeEnum::Sqm,
            'price_per_sqm' => 50,
        ]);
        $vinyl = stockProduct(100, ['pricing_type' => 'sqm']);
        linkMaterial($service, $vinyl, 1); // A meter of vinyl for every meter sold

        $this->post(route('pos.service.store'), stockPayload($service, [
            'payment_method_id' => paymentMethodId(),
            'qty' => 2,
            'unit_price' => 0,
            'width_cm' => 100,
            'height_cm' => 50,
        ]))->assertRedirect();

        approveStockInvoice(ServiceInvoice::firstOrFail());

        // (100/100) × (50/100) = 0.5 m² per piece × two pieces = 1 m²
        expect($vinyl->refresh()->current_stock)->toEqual(99.0);
    });

    // ---- A return gives back what was deducted ---------------------------------------------

    it('puts the materials back when the invoice is returned', function () {
        $service = stockService();
        $product = stockProduct(100);
        linkMaterial($service, $product, 2);

        $this->post(route('pos.service.store'), stockPayload($service, ['qty' => 3]))->assertRedirect();
        $invoice = ServiceInvoice::firstOrFail();
        approveStockInvoice($invoice);

        expect($product->refresh()->current_stock)->toEqual(94.0);

        // Returning is for the employee owning the invoice alone (ServiceInvoicePolicy).
        returnServiceInvoice($invoice, ['reason' => 'اختبار'])->assertSessionHasNoErrors();

        expect($product->refresh()->current_stock)->toEqual(100.0);

        // Both movements are kept — the log is insert-only and is not corrected by deleting.
        expect(StockMovement::where('reference_type', ServiceInvoice::class)->count())->toBe(2)
            ->and(StockMovement::where('type', StockMovementTypeEnum::RETURN_IN)->count())->toBe(1);
    });

    it('returns exactly what was drawn even if the recipe changed since', function () {
        $service = stockService();
        $product = stockProduct(100);
        $material = linkMaterial($service, $product, 2);

        $this->post(route('pos.service.store'), stockPayload($service, ['qty' => 3]))->assertRedirect();
        $invoice = ServiceInvoice::firstOrFail();
        approveStockInvoice($invoice);

        // The material's definition changed after the sale — the return reads the movements, not
        // the definition.
        $material->update(['qty_per_unit' => 10]);

        // Returning is for the employee owning the invoice alone (ServiceInvoicePolicy).
        returnServiceInvoice($invoice, ['reason' => 'اختبار'])->assertSessionHasNoErrors();

        expect($product->refresh()->current_stock)->toEqual(100.0);
    });

    it('moves no stock when a never-approved invoice is returned', function () {
        $service = stockService();
        $product = stockProduct(100);
        linkMaterial($service, $product, 2);

        $this->post(route('pos.service.store'), stockPayload($service, ['qty' => 3]))->assertRedirect();
        $invoice = ServiceInvoice::firstOrFail();

        // Returning is for the employee owning the invoice alone (ServiceInvoicePolicy).
        returnServiceInvoice($invoice, ['reason' => 'اختبار'])->assertSessionHasNoErrors();

        expect($product->refresh()->current_stock)->toEqual(100.0)
            ->and(StockMovement::where('reference_type', ServiceInvoice::class)->count())->toBe(0);
    });

    // ---- The accounting figure is independent of the stock movement ---------------------------

    it('leaves the accounting materials cost alone — it never doubles', function () {
        $service = stockService(['has_materials' => true, 'materials_cost' => 20]);
        $product = stockProduct(100);
        linkMaterial($service, $product, 2);

        $this->post(route('pos.service.store'), stockPayload($service, ['qty' => 2]))->assertRedirect();
        $invoice = ServiceInvoice::firstOrFail();
        approveStockInvoice($invoice);

        $line = $invoice->lines()->firstOrFail();

        // The amount is as it is in the service definition, and the stock movement is entirely
        // separate from it.
        expect((float) $line->materials_cost)->toEqual(20.00)
            ->and((float) $line->materials_total)->toEqual(40.00)
            ->and($product->refresh()->current_stock)->toEqual(96.0);
    });

    // ---- The materials definition screen ------------------------------------------------

    it('lets the branch admin set a service’s materials', function () {
        $service = stockService();
        $product = stockProduct(100);

        $this->actingAs($this->branchAdmin)
            ->put(route('branch-services.materials.update', $service), [
                'materials' => [['product_id' => $product->id, 'qty_per_unit' => 2.5]],
            ])
            ->assertRedirect();

        expect($service->materials()->count())->toBe(1)
            ->and((float) $service->materials()->firstOrFail()->qty_per_unit)->toEqual(2.5);
    });

    it('removes a material left out of the submitted list', function () {
        $service = stockService();
        $product = stockProduct(100);
        linkMaterial($service, $product, 2);

        $this->actingAs($this->branchAdmin)
            ->put(route('branch-services.materials.update', $service), ['materials' => []])
            ->assertRedirect();

        expect($service->materials()->count())->toBe(0);
    });

    it('refuses a material belonging to another branch', function () {
        $service = stockService();
        $otherBranch = Branch::factory()->create();
        $foreign = Product::factory()->create([
            'branch_id' => $otherBranch->id,
            'category_id' => $this->category->id,
            'unit_id' => $this->unit->id,
        ]);

        $this->actingAs($this->branchAdmin)
            ->put(route('branch-services.materials.update', $service), [
                'materials' => [['product_id' => $foreign->id, 'qty_per_unit' => 1]],
            ])
            ->assertSessionHasErrors('materials.0.product_id');

        expect($service->materials()->count())->toBe(0);
    });

    it('forbids an employee from editing a service’s materials', function () {
        $service = stockService();
        $product = stockProduct(100);

        $this->put(route('branch-services.materials.update', $service), [
            'materials' => [['product_id' => $product->id, 'qty_per_unit' => 1]],
        ])->assertForbidden();
    });

    // ---- The waste percentage ------------------------------------------------------

    it('draws the waste on top of the recipe quantity', function () {
        $service = stockService();
        $product = stockProduct(100);
        linkMaterial($service, $product, 2, 10);

        $this->post(route('pos.service.store'), stockPayload($service, ['qty' => 3]))->assertRedirect();
        approveStockInvoice(ServiceInvoice::firstOrFail());

        // 2 × 3 = 6, plus 10% waste = 6.6
        expect($product->refresh()->current_stock)->toEqual(93.4);
    });

    it('returns the waste too, since the return reads the movements', function () {
        $service = stockService();
        $product = stockProduct(100);
        linkMaterial($service, $product, 2, 25);

        $this->post(route('pos.service.store'), stockPayload($service, ['qty' => 2]))->assertRedirect();
        $invoice = ServiceInvoice::firstOrFail();
        approveStockInvoice($invoice);

        expect($product->refresh()->current_stock)->toEqual(95.0);

        returnServiceInvoice($invoice, ['reason' => 'اختبار'])->assertSessionHasNoErrors();

        expect($product->refresh()->current_stock)->toEqual(100.0);
    });

    it('stores the waste percentage from the materials screen', function () {
        $service = stockService();
        $product = stockProduct(100);

        $this->actingAs($this->branchAdmin)
            ->put(route('branch-services.materials.update', $service), [
                'materials' => [['product_id' => $product->id, 'qty_per_unit' => 2, 'waste_pct' => 7.5]],
            ])
            ->assertRedirect();

        expect((float) $service->materials()->firstOrFail()->waste_pct)->toEqual(7.5);
    });

    it('refuses a waste percentage above 100', function () {
        $service = stockService();
        $product = stockProduct(100);

        $this->actingAs($this->branchAdmin)
            ->put(route('branch-services.materials.update', $service), [
                'materials' => [['product_id' => $product->id, 'qty_per_unit' => 2, 'waste_pct' => 150]],
            ])
            ->assertSessionHasErrors('materials.0.waste_pct');
    });

    // ---- Stock shortage: a warning and a confirmation, not a block
    // ---------------------------------

    it('stops the first approval when stock cannot cover the materials', function () {
        $service = stockService();
        $product = stockProduct(5);
        linkMaterial($service, $product, 2);

        $this->post(route('pos.service.store'), stockPayload($service, ['qty' => 4]))->assertRedirect();
        $invoice = ServiceInvoice::firstOrFail();

        $this->actingAs($this->branchAdmin)
            ->patch(route('invoices.service.pay', payable($invoice)))
            ->assertSessionHasErrors('materials_shortage');

        // Nothing happened: the invoice is as it was and the stock is as it was.
        expect($invoice->refresh()->status->value)->toBe('due')
            ->and($product->refresh()->current_stock)->toEqual(5.0)
            ->and(StockMovement::where('type', StockMovementTypeEnum::SALE_OUT)->count())->toBe(0);
    });

    it('approves anyway once the accountant confirms, letting stock go negative', function () {
        $service = stockService();
        $product = stockProduct(5);
        linkMaterial($service, $product, 2);

        $this->post(route('pos.service.store'), stockPayload($service, ['qty' => 4]))->assertRedirect();
        $invoice = ServiceInvoice::firstOrFail();

        $this->actingAs($this->branchAdmin)
            ->patch(route('invoices.service.pay', payable($invoice)), ['confirm_materials_shortage' => true])
            ->assertRedirect();

        expect($invoice->refresh()->status->value)->toBe('paid')
            ->and($product->refresh()->current_stock)->toEqual(-3.0);
    });

    it('sums a shared material across lines before judging the shortage', function () {
        $service = stockService();
        $other = stockService();
        $product = stockProduct(10);
        linkMaterial($service, $product, 6);
        linkMaterial($other, $product, 6);

        // Each line alone is covered (6 of 10), while their sum of 12 is not.
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [
                ['branch_service_id' => $service->id, 'qty' => 1, 'unit_price' => 100, 'discount_pct' => 0],
                ['branch_service_id' => $other->id, 'qty' => 1, 'unit_price' => 100, 'discount_pct' => 0],
            ],
        ])->assertRedirect();

        $this->actingAs($this->branchAdmin)
            ->patch(route('invoices.service.pay', payable(ServiceInvoice::firstOrFail())))
            ->assertSessionHasErrors('materials_shortage');
    });

    it('approves without a confirmation when stock is sufficient', function () {
        $service = stockService();
        $product = stockProduct(100);
        linkMaterial($service, $product, 2);

        $this->post(route('pos.service.store'), stockPayload($service, ['qty' => 3]))->assertRedirect();

        $this->actingAs($this->branchAdmin)
            ->patch(route('invoices.service.pay', payable(ServiceInvoice::firstOrFail())))
            ->assertSessionHasNoErrors();
    });

    // ---- Attributing the movement to the service line ---------------------------------------

    it('stamps the consuming service line on the movement', function () {
        $service = stockService();
        $product = stockProduct(100);
        linkMaterial($service, $product, 2);

        $this->post(route('pos.service.store'), stockPayload($service, ['qty' => 2]))->assertRedirect();
        $invoice = ServiceInvoice::firstOrFail();
        approveStockInvoice($invoice);

        $lineId = $invoice->lines()->firstOrFail()->id;

        expect(StockMovement::where('type', StockMovementTypeEnum::SALE_OUT)->firstOrFail()->service_invoice_line_id)
            ->toBe($lineId);

        returnServiceInvoice($invoice, ['reason' => 'اختبار'])->assertSessionHasNoErrors();

        // The return movement carries the same attribution, so the report balances at the service
        // level.
        expect(StockMovement::where('type', StockMovementTypeEnum::RETURN_IN)->firstOrFail()->service_invoice_line_id)
            ->toBe($lineId);
    });

    // ---- Task 276: separating the balances -----------------------------------------------

    it('reserves what an unpaid invoice will draw, shows it on both POS screens and releases it on approval (task 276)', function () {
        $service = stockService();
        $product = stockProduct(100);
        linkMaterial($service, $product, 2, 10);

        $this->post(route('pos.service.store'), stockPayload($service, ['qty' => 3]))->assertRedirect();

        // 2 × 3 × 1.10 = 6.6 — the same formula as the consumption.
        expect(app(ResolveReservedStockAction::class)->handle([$product->id])->all())->toBe([$product->id => 6.6]);

        $this->get(route('pos.service.create'))
            ->assertInertia(fn ($page) => $page->where('services.0.materials.0.reservedStock', 6.6));
        $this->actingAs($this->branchAdmin)->get(route('pos.product.create'))
            ->assertInertia(fn ($page) => $page->where('products.0.reservedStock', 6.6));
        $this->get(route('inventory.products.index'))
            ->assertInertia(fn ($page) => $page->where('items.data.0.reserved', 6.6)->where('items.data.0.currentStock', 100));

        approveStockInvoice(ServiceInvoice::firstOrFail());

        expect(app(ResolveReservedStockAction::class)->handle([$product->id])->all())->toBe([]);
    });

    it('records damage as its own outbound type and sums it next to stock and what is on order (task 276)', function () {
        $product = stockProduct(100);
        $this->actingAs($this->branchAdmin);

        $this->post(route('inventory.stock-movements.store'), ['product_id' => $product->id, 'type' => 'damage_out', 'qty' => 150])
            ->assertSessionHasErrors('qty');
        $this->post(route('inventory.stock-movements.store'), ['product_id' => $product->id, 'type' => 'damage_out', 'qty' => 5])
            ->assertSessionHasNoErrors();

        // Sent with 6 cartons remaining × 12 = 72; a draft is not counted.
        $sent = PurchaseOrder::factory()->sent()->create(['branch_id' => $this->branch->id]);
        PurchaseOrderLine::factory()->create(['po_id' => $sent->id, 'product_id' => $product->id, 'ordered_qty' => 10, 'received_qty' => 4, 'unit_factor' => 12]);
        $draft = PurchaseOrder::factory()->create(['branch_id' => $this->branch->id]);
        PurchaseOrderLine::factory()->create(['po_id' => $draft->id, 'product_id' => $product->id, 'ordered_qty' => 50]);

        $this->get(route('inventory.products.index'))
            ->assertInertia(fn ($page) => $page->where('items.data.0.currentStock', 95)
                ->where('items.data.0.damaged', 5)
                ->where('items.data.0.onOrder', 72));
    });
});
