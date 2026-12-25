<?php

use App\Enums\Roles;
use App\Enums\StockMovementTypeEnum;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\BranchServiceMaterial;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductInvoice;
use App\Models\ProductUnit;
use App\Models\ServiceInvoice;
use App\Models\ServiceTemplate;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function reportService(): BranchService
{
    $template = ServiceTemplate::factory()->create();

    BranchService::create([
        'branch_id' => test()->branch->id,
        'service_template_id' => $template->id,
        'base_commission_pct' => 50,
        'max_discount_pct' => 50,
        'has_materials' => false,
        'materials_cost' => 0,
        'is_active' => true,
    ]);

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

function reportProduct(float $openingStock, float $costPrice = 4.00): Product
{
    $product = Product::factory()->create([
        'branch_id' => test()->branch->id,
        'category_id' => test()->category->id,
        'unit_id' => test()->unit->id,
        'cost_price' => $costPrice,
        'selling_price' => 10.00,
        'min_stock_level' => 0,
        'current_stock' => 0,
    ]);

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'branch_id' => test()->branch->id,
        'type' => StockMovementTypeEnum::OPENING_STOCK,
        'qty' => $openingStock,
        'created_by' => test()->branchAdmin->id,
    ]);

    return $product->refresh();
}

/** An approved invoice consumes its material from stock. */
function reportInvoice(BranchService $service, int $qty = 3): ServiceInvoice
{
    test()->actingAs(test()->employee)
        ->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $service->id,
                'qty' => $qty,
                'unit_price' => 100,
                'discount_pct' => 0,
            ]],
        ])
        ->assertRedirect();

    $invoice = ServiceInvoice::latest('id')->firstOrFail();

    test()->actingAs(test()->branchAdmin)
        ->patch(route('invoices.service.pay', payable($invoice)))
        ->assertRedirect();

    return $invoice->refresh();
}

/** A direct sale: the accountant sells the same material on a product invoice. */
function reportProductInvoice(Product $product, float $qty = 5, string $status = 'paid'): ProductInvoice
{
    test()->actingAs(test()->accountant)
        ->post(route('pos.product.store'), [
            'payment_method_id' => paymentMethodId(test()->branch->id),
            'status' => $status,
            'lines' => [[
                'product_id' => $product->id,
                'qty' => $qty,
                'unit_price' => 10,
                'discount_pct' => 0,
            ]],
        ])
        ->assertRedirect();

    return ProductInvoice::latest('id')->firstOrFail();
}

describe('تقرير استهلاك الخامات', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);

        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch->update(['owner_id' => $this->branchAdmin->id]);

        $this->accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->accountant->addRole(Roles::ACCOUNTANT->value);

        $this->category = ProductCategory::factory()->create();
        $this->unit = ProductUnit::factory()->create();
    });

    it('totals the consumed quantity and its cost', function () {
        $service = reportService();
        $product = reportProduct(100, 4.00);
        BranchServiceMaterial::create([
            'branch_service_id' => $service->id,
            'product_id' => $product->id,
            'qty_per_unit' => 2,
        ]);

        reportInvoice($service, 3);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.materials'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('reports/materials/index')
                // 2 × 3 = 6 units at a cost price of 4.00. Inertia ships a whole number without a
                // fraction, and where compares by identity — so what is expected is an int.
                ->where('totals.netQty', 6)
                ->where('totals.netCost', 24)
                ->where('totals.productCount', 1)
                ->where('totals.invoiceCount', 1)
            );
    });

    it('nets the return out of the consumption', function () {
        $service = reportService();
        $product = reportProduct(100, 4.00);
        BranchServiceMaterial::create([
            'branch_service_id' => $service->id,
            'product_id' => $product->id,
            'qty_per_unit' => 2,
        ]);

        $invoice = reportInvoice($service, 3);

        returnServiceInvoice($invoice, ['reason' => 'اختبار'])->assertSessionHasNoErrors();

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.materials'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('totals.netQty', 0)
                ->where('totals.netCost', 0)
            );
    });

    it('attributes the consumption to the service that drew it', function () {
        $service = reportService();
        $product = reportProduct(100);
        BranchServiceMaterial::create([
            'branch_service_id' => $service->id,
            'product_id' => $product->id,
            'qty_per_unit' => 2,
        ]);

        $invoice = reportInvoice($service, 2);
        $lineName = $invoice->lines()->firstOrFail()->service_name;

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.materials'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('byService.0.name', $lineName)
                ->where('byService.0.netQty', 4)
                ->where('byProduct.0.productId', $product->id)
            );
    });

    it('prices the consumption from the cost stored on the movement, not today’s', function () {
        $service = reportService();
        $product = reportProduct(100, 4.00);
        BranchServiceMaterial::create([
            'branch_service_id' => $service->id,
            'product_id' => $product->id,
            'qty_per_unit' => 1,
        ]);

        reportInvoice($service, 2);

        // The cost price changed after the sale — the report reads what was saved on the movement.
        $product->update(['cost_price' => 99.00]);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.materials'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('totals.netCost', 8));
    });

    it('keeps a branch admin out of another branch’s consumption', function () {
        $service = reportService();
        $product = reportProduct(100);
        BranchServiceMaterial::create([
            'branch_service_id' => $service->id,
            'product_id' => $product->id,
            'qty_per_unit' => 2,
        ]);

        reportInvoice($service, 3);

        $otherBranch = Branch::factory()->create();
        $otherAdmin = User::factory()->create();
        $otherAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $otherBranch->update(['owner_id' => $otherAdmin->id]);

        $this->actingAs($otherAdmin)
            ->get(route('reports.materials'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('totals.netQty', 0));
    });

    it('counts a settled product invoice as direct consumption', function () {
        $product = reportProduct(100, 4.00);

        reportProductInvoice($product, 5);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.materials'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                // 5 units at a cost price of 4.00
                ->where('totals.netQty', 5)
                ->where('totals.netCost', 20)
                ->where('totals.invoiceCount', 1)
                ->where('byProduct.0.productId', $product->id)
            );
    });

    it('leaves a due product invoice out until it is settled', function () {
        $product = reportProduct(100, 4.00);

        $invoice = reportProductInvoice($product, 5, 'due');

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.materials'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('totals.netQty', 0));

        $invoice->update(['status' => 'paid', 'paid_at' => now()]);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.materials'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('totals.netQty', 5));
    });

    it('nets a product refund out of the direct consumption', function () {
        $product = reportProduct(100, 4.00);
        $invoice = reportProductInvoice($product, 5);

        $this->actingAs($this->branchAdmin)
            ->post(route('refunds.store'), [
                'source_type' => 'product',
                'invoice_id' => $invoice->id,
                'payment_method_id' => $invoice->payment_method_id ?? paymentMethodId($invoice->branch_id),
                'amount' => $invoice->total_amount,
                'reason' => 'اختبار',
                'reverse_stock' => true,
            ])
            ->assertRedirect();

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.materials'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('totals.netQty', 0)
                ->where('totals.netCost', 0)
            );
    });

    it('collapses every direct sale into one row instead of repeating product names', function () {
        $first = reportProduct(100, 4.00);
        $second = reportProduct(100, 6.00);

        reportProductInvoice($first, 5);
        reportProductInvoice($second, 2);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.materials'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                // Two materials in the materials table, and one row in the sources table.
                ->has('byProduct', 2)
                ->has('byService', 1)
                ->where('byService.0.name', 'بيع مباشر')
                ->where('byService.0.netQty', 7)
                ->where('byService.0.netCost', 32)
                ->where('byService.0.invoiceCount', 2)
            );
    });

    it('shows a direct sale under its own invoice number, not a service invoice with the same id', function () {
        $service = reportService();
        $material = reportProduct(100);
        BranchServiceMaterial::create([
            'branch_service_id' => $service->id,
            'product_id' => $material->id,
            'qty_per_unit' => 2,
        ]);

        // A service invoice first, so it carries number 1 in its table — then a product invoice
        // carrying number 1 in its own table. The join not conditioned on the type used to mix the
        // two up.
        reportInvoice($service, 2);
        $sold = reportProduct(100, 4.00);
        $productInvoice = reportProductInvoice($sold, 3);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.materials'))
            ->assertOk()
            ->assertInertia(function ($page) use ($productInvoice, $sold) {
                $rows = collect($page->toArray()['props']['movements']);
                $row = $rows->firstWhere('productName', $sold->name);

                expect($row['invoiceNumber'])->toBe($productInvoice->invoice_number)
                    ->and($row['serviceName'])->toBe('بيع مباشر');
            });
    });

    it('forbids an employee from opening the report', function () {
        $this->actingAs($this->employee)
            ->get(route('reports.materials'))
            ->assertForbidden();
    });

    it('exports the movements as a spreadsheet', function () {
        $service = reportService();
        $product = reportProduct(100);
        BranchServiceMaterial::create([
            'branch_service_id' => $service->id,
            'product_id' => $product->id,
            'qty_per_unit' => 2,
        ]);

        reportInvoice($service, 3);

        $this->actingAs($this->branchAdmin)
            ->get(route('reports.materials.export'))
            ->assertOk();
    });
});
