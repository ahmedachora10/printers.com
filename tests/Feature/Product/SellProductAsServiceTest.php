<?php

use App\Actions\InvoicePayment\RecordInvoicePaymentAction;
use App\Enums\Roles;
use App\Enums\StockMovementTypeEnum;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\BranchServiceMaterial;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductInvoice;
use App\Models\ProductUnit;
use App\Models\Quotation;
use App\Models\ServiceInvoice;
use App\Models\ServiceTemplate;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->branchAdmin = User::factory()->create();
    $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
    $this->branch = Branch::factory()->create(['owner_id' => $this->branchAdmin->id, 'vat_rate_override' => 15]);
    $this->branchAdmin->update(['branch_id' => $this->branch->id]);

    $this->employee = User::factory()->create(['branch_id' => $this->branch->id, 'base_commission_pct' => 30]);
    $this->employee->addRole(Roles::EMPLOYEE->value);

    $this->accountant = User::factory()->create(['branch_id' => $this->branch->id]);
    $this->accountant->addRole(Roles::ACCOUNTANT->value);

    $this->cash = PaymentMethod::factory()->create(['is_active' => true, 'requires_attachment' => false]);

    $this->product = Product::factory()->create([
        'branch_id' => $this->branch->id,
        'category_id' => ProductCategory::factory()->create()->id,
        'unit_id' => ProductUnit::factory()->create()->id,
        'name' => 'ورق A4',
        'cost_price' => 15,
        'selling_price' => 23,
        'is_active' => true,
    ]);

    StockMovement::factory()->create([
        'product_id' => $this->product->id,
        'branch_id' => $this->branch->id,
        'type' => StockMovementTypeEnum::OPENING_STOCK,
        'qty' => 10,
        'created_by' => $this->branchAdmin->id,
    ]);
});

function sellAsService(float $pct = 10): BranchService
{
    test()->actingAs(test()->branchAdmin)
        ->post(route('inventory.products.sell-as-service', test()->product), ['commission_pct' => $pct])
        ->assertSessionHasNoErrors();

    return BranchService::where('product_id', test()->product->id)->firstOrFail();
}

/**
 * A due invoice from the employee: the product line, and with it a regular service line whose
 * material is the product itself, if requested.
 */
function productInvoice(BranchService $service, int $qty = 2, ?BranchService $ordinary = null): ServiceInvoice
{
    $lines = [['branch_service_id' => $service->id, 'qty' => $qty, 'unit_price' => 23, 'discount_pct' => 0]];

    if ($ordinary) {
        $lines[] = ['branch_service_id' => $ordinary->id, 'qty' => 1, 'unit_price' => 100, 'discount_pct' => 0];
    }

    test()->actingAs(test()->employee)
        ->post(route('pos.service.store'), ['payment_method_id' => test()->cash->id, 'status' => 'due', 'lines' => $lines])
        ->assertSessionHasNoErrors();

    return ServiceInvoice::latest('id')->firstOrFail();
}

function payProductInvoice(ServiceInvoice $invoice, float $amount): void
{
    test()->actingAs(test()->accountant)->post(
        route('invoices.payments.store', ['type' => 'service', 'id' => $invoice->id]),
        ['amount' => $amount, 'payment_method_id' => test()->cash->id, 'confirm_materials_shortage' => 1],
    )->assertSessionHasNoErrors();
}

it('creates one linked service mirroring the product, with the product as its x1 material', function () {
    $service = sellAsService(10);

    expect($service->serviceTemplate->name)->toBe('ورق A4')
        ->and($service->serviceTemplate->branch_id)->toBe($this->branch->id)
        ->and((float) $service->price_per_sqm)->toBe(23.0)
        ->and((float) $service->materials_cost)->toBe(15.0)
        ->and($service->has_materials)->toBeTrue()
        ->and((float) $service->base_commission_pct)->toBe(10.0);

    $material = BranchServiceMaterial::where('branch_service_id', $service->id)->sole();
    expect($material->product_id)->toBe($this->product->id)
        ->and((float) $material->qty_per_unit)->toBe(1.0);

    // The entered percentage, not the employee's base commission (30).
    expect((float) UserService::where('branch_service_id', $service->id)->where('user_id', $this->employee->id)->value('commission_override_pct'))
        ->toBe(10.0);

    // A second press does not create a second service.
    sellAsService(10);
    expect(BranchService::where('product_id', $this->product->id)->count())->toBe(1);
});

it('pays the employee on the whole sale when the cost is not deducted, on new invoices only', function () {
    $service = sellAsService(10);
    $settings = fn (bool $deduct) => $this->actingAs($this->branchAdmin)
        ->patch(route('branch-services.sale-settings.update', $service), ['max_discount_pct' => 0, 'deduct_materials' => $deduct])
        ->assertSessionHasNoErrors();

    // 2 × 23 = 46, 40 net of VAT, less the cost of 30 = 10.
    $before = productInvoice($service);
    expect((float) $before->employee_commission)->toBe(1.0);

    $settings(false);
    $after = productInvoice($service);
    $line = $after->lines()->sole();
    expect((float) $after->employee_commission)->toBe(4.0)
        // The cost itself stays on the line for the reports.
        ->and((float) $line->materials_total)->toBe(30.0)
        ->and($line->deduct_materials)->toBeFalse();

    // Saving an earlier invoice again keeps the choice it was sold under, either way.
    $resave = fn (ServiceInvoice $invoice) => $this->actingAs($this->employee)->put(route('pos.service.update', $invoice), [
        'payment_method_id' => $this->cash->id,
        'lines' => [['branch_service_id' => $service->id, 'qty' => 2, 'unit_price' => 23, 'discount_pct' => 0]],
    ])->assertSessionHasNoErrors();

    $resave($before);
    expect((float) $before->refresh()->employee_commission)->toBe(1.0);

    $settings(true);
    $resave($after);
    expect((float) $after->refresh()->employee_commission)->toBe(4.0);

    // And so does a discount given at collection: 41.40 → 36 net → 3.60.
    $this->actingAs($this->branchAdmin)->post(
        route('invoices.payments.store', ['type' => 'service', 'id' => $after->id]),
        ['amount' => 41.4, 'discount' => 4.6, 'payment_method_id' => $this->cash->id, 'confirm_materials_shortage' => 1],
    )->assertSessionHasNoErrors();
    expect((float) $after->refresh()->total_amount)->toBe(41.4)
        ->and((float) $after->employee_commission)->toBe(3.6);
});

it('sends the product category to the POS so the products tab can group by it', function () {
    $service = sellAsService();

    $this->actingAs($this->employee)
        ->get(route('pos.service.create'))
        ->assertInertia(fn ($page) => $page->where('services', fn ($services) => collect($services)
            ->firstWhere('id', $service->id)['productCategory'] === $this->product->category->name));
});

it('follows the product on every save and deactivates on delete', function () {
    $service = sellAsService();

    $tiers = [['to' => 9, 'price' => 30, 'min_price' => null, 'max_price' => null], ['to' => null, 'price' => 26, 'min_price' => 25, 'max_price' => null]];
    $this->product->update(['name' => 'ورق A3', 'selling_price' => 30, 'cost_price' => 18, 'price_tiers' => $tiers]);
    $service->refresh();
    expect($service->serviceTemplate->name)->toBe('ورق A3')
        ->and((float) $service->price_per_sqm)->toBe(30.0)
        ->and((float) $service->materials_cost)->toBe(18.0)
        ->and($service->price_tiers)->toBe($tiers);

    $this->actingAs($this->branchAdmin)->patch(route('inventory.products.toggle-status', $this->product));
    expect($service->refresh()->is_active)->toBeFalse();

    $this->product->refresh()->update(['is_active' => true]);
    expect($service->refresh()->is_active)->toBeTrue();

    $this->product->delete();
    expect($service->refresh()->is_active)->toBeFalse();
});

it('draws the product at the first payment and ordinary materials only at full payment', function () {
    $service = sellAsService();

    $vinyl = Product::factory()->create(['branch_id' => $this->branch->id, 'cost_price' => 1]);
    StockMovement::factory()->create([
        'product_id' => $vinyl->id, 'branch_id' => $this->branch->id,
        'type' => StockMovementTypeEnum::OPENING_STOCK, 'qty' => 50, 'created_by' => $this->branchAdmin->id,
    ]);
    $template = ServiceTemplate::factory()->create();
    BranchService::create(['branch_id' => $this->branch->id, 'service_template_id' => $template->id, 'base_commission_pct' => 0, 'max_discount_pct' => 0, 'is_tahazir' => false, 'is_active' => true]);
    $ordinary = BranchService::where('service_template_id', $template->id)->firstOrFail();
    BranchServiceMaterial::create(['branch_service_id' => $ordinary->id, 'product_id' => $vinyl->id, 'qty_per_unit' => 3, 'waste_pct' => 0]);

    $invoice = productInvoice($service, 2, $ordinary);
    expect($this->product->refresh()->current_stock)->toEqual(10.0);

    payProductInvoice($invoice, 60);
    expect($this->product->refresh()->current_stock)->toEqual(8.0)
        ->and($vinyl->refresh()->current_stock)->toEqual(50.0);

    payProductInvoice($invoice, 86);
    expect($invoice->refresh()->status->value)->toBe('paid')
        ->and($this->product->refresh()->current_stock)->toEqual(8.0)
        ->and($vinyl->refresh()->current_stock)->toEqual(47.0);
});

it('puts the product back when a correction brings collected to zero, and draws again on the next payment', function () {
    $invoice = productInvoice(sellAsService());

    payProductInvoice($invoice, 40);
    expect($this->product->refresh()->current_stock)->toEqual(8.0);

    // A negative correction does not pass through the form — directly from the Action.
    $this->actingAs($this->accountant);
    app(RecordInvoicePaymentAction::class)->handle($invoice->refresh(), ['amount' => -40, 'payment_method_id' => $this->cash->id], $this->accountant);
    expect($this->product->refresh()->current_stock)->toEqual(10.0);

    payProductInvoice($invoice, 40);
    expect($this->product->refresh()->current_stock)->toEqual(8.0);
});

it('stops selling as a service and converts back to the same service with the new rate', function () {
    $service = sellAsService(10);
    $invoice = productInvoice($service);

    $this->actingAs($this->branchAdmin)
        ->delete(route('inventory.products.stop-selling-as-service', $this->product))
        ->assertSessionHasNoErrors();

    expect($service->refresh()->is_active)->toBeFalse();

    // Saving or activating the product does not bring it back to the employee's screen.
    $this->product->refresh()->update(['selling_price' => 25, 'is_active' => true]);
    expect($service->refresh()->is_active)->toBeFalse();

    // The open invoice carries on, and stock is drawn at payment.
    payProductInvoice($invoice, 40);
    expect($this->product->refresh()->current_stock)->toEqual(8.0);

    $this->actingAs($this->branchAdmin)->get(route('inventory.products.index'))
        ->assertInertia(fn ($page) => $page->where('items.data.0.soldAsService', false)->where('items.data.0.serviceCommissionPct', 10));

    $templates = ServiceTemplate::count();
    expect(sellAsService(12)->id)->toBe($service->id);

    $service->refresh();
    expect($service->is_active)->toBeTrue()
        ->and($service->product_sale_stopped_at)->toBeNull()
        ->and((float) $service->price_per_sqm)->toBe(25.0)
        ->and((float) $service->base_commission_pct)->toBe(12.0)
        ->and(ServiceTemplate::count())->toBe($templates)
        ->and((float) UserService::where('branch_service_id', $service->id)->where('user_id', $this->employee->id)->value('commission_override_pct'))->toBe(12.0);
});

it('returns the product to stock when an invoice with a deposit is returned', function () {
    $invoice = productInvoice(sellAsService());

    payProductInvoice($invoice, 40);
    expect($this->product->refresh()->current_stock)->toEqual(8.0);

    returnServiceInvoice($invoice, ['reason' => 'ألغى العميل', 'payment_method_id' => $this->cash->id])->assertSessionHasNoErrors();

    expect($invoice->refresh()->status->value)->toBe('returned')
        ->and($this->product->refresh()->current_stock)->toEqual(10.0);
});

describe('task 277 — the employees\' base commission by default', function () {
    function sellWithoutRate(): BranchService
    {
        test()->actingAs(test()->branchAdmin)
            ->post(route('inventory.products.sell-as-service', test()->product), ['commission_pct' => null])
            ->assertSessionHasNoErrors();

        return BranchService::where('product_id', test()->product->id)->firstOrFail();
    }

    it('seeds each employee\'s base rate when no rate is typed, skipping a zero base', function () {
        $zero = User::factory()->create(['branch_id' => $this->branch->id, 'base_commission_pct' => 0]);
        $zero->addRole(Roles::EMPLOYEE->value);

        $service = sellWithoutRate();

        expect(UserService::where('branch_service_id', $service->id)->pluck('commission_override_pct', 'user_id')->map(fn ($p) => (float) $p)->all())
            ->toBe([$this->employee->id => 30.0]);
    });

    it('keeps the custom rows when switched back on without a rate', function () {
        $service = sellAsService(10);
        UserService::where('branch_service_id', $service->id)->update(['commission_override_pct' => 15]);
        $this->delete(route('inventory.products.stop-selling-as-service', $this->product));

        sellWithoutRate();

        expect((float) UserService::where('branch_service_id', $service->id)->value('commission_override_pct'))->toBe(15.0);
    });

    it('sends each employee\'s base rate to the commissions modal', function () {
        sellWithoutRate();

        $this->get(route('inventory.products.index'))
            ->assertInertia(fn ($page) => $page->where("commissionEditors.branchEmployees.{$this->branch->id}.0.baseCommissionPct", 30));
    });
});

it('sends the product card picture to the POS line, null without one (task 281)', function () {
    sellAsService();

    $this->actingAs($this->employee)->get(route('pos.service.create'))
        ->assertInertia(fn ($page) => $page->where('services.0.imageUrl', null));

    Storage::fake(config('media-library.disk_name'));
    $this->product->master->addMedia(UploadedFile::fake()->image('cup.png'))->toMediaCollection('images');

    $this->get(route('pos.service.create'))
        ->assertInertia(fn ($page) => $page->where('services.0.imageUrl', fn ($url) => str_contains((string) $url, 'cup.png')));
});

it('sends the product codes to both POS screens for the search (task 288)', function () {
    $this->product->update(['barcode' => '6281000000017']);
    $service = sellAsService();
    $template = ServiceTemplate::factory()->create();
    BranchService::create(['branch_id' => $this->branch->id, 'service_template_id' => $template->id, 'is_active' => true]);
    $ordinary = BranchService::where('service_template_id', $template->id)->firstOrFail();

    $this->actingAs($this->employee)->get(route('pos.service.create'))
        ->assertInertia(fn ($page) => $page->where('services', function ($services) use ($service, $ordinary) {
            $rows = collect($services)->keyBy('id');

            return $rows[$service->id]['sku'] === $this->product->sku
                && $rows[$service->id]['barcode'] === '6281000000017'
                && $rows[$ordinary->id]['sku'] === null
                && $rows[$ordinary->id]['barcode'] === null;
        }));

    $this->actingAs($this->accountant)->get(route('pos.product.create'))
        ->assertInertia(fn ($page) => $page->where('products.0.barcode', '6281000000017'));
});

it('sends the card picture to the product POS without a query per product (task 291)', function () {
    Storage::fake('public');
    $queries = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->actingAs($this->accountant)->get(route('pos.product.create'))->assertOk();
        DB::disableQueryLog();

        return [count(DB::getQueryLog()), collect($response->viewData('page')['props']['products'])->keyBy('id')];
    };
    $queries(); // Warms the role caches.

    [$before, $products] = $queries();
    expect($products[$this->product->id]['imageUrl'])->toBeNull();

    $this->product->master->addMedia(UploadedFile::fake()->image('cup.png'))->toMediaCollection('images');
    Product::factory()->count(5)->create(['branch_id' => $this->branch->id]);

    [$after, $products] = $queries();
    expect($products[$this->product->id]['imageUrl'])->toContain('cup.png')
        ->and($products)->toHaveCount(6)
        ->and($after)->toBe($before);
});

it('sends each line\'s product picture to the print sheet, invoices and quotations alike (task 291)', function () {
    Storage::fake('public');
    $service = sellAsService();
    $this->product->master->addMedia(UploadedFile::fake()->image('cup.png'))->toMediaCollection('images');

    $invoice = fn (string $class, string $prefix) => $class::create([
        'invoice_number' => "{$prefix}-1-00001", 'branch_id' => $this->branch->id, 'user_id' => $this->accountant->id,
        'subtotal' => 20, 'vat_pct' => 15, 'vat_amount' => 3, 'total_amount' => 23, 'status' => 'paid', 'paid_at' => now(),
    ]);
    $line = ['qty' => 1, 'unit_price' => 10, 'discount_pct' => 0, 'subtotal' => 10];
    $images = fn ($page) => $page->component('invoices/print')
        ->where('lineImages', fn ($images) => count($images) === 2 && $images[0] === null && str_contains($images[1], 'cup.png'));

    $sinv = $invoice(ServiceInvoice::class, 'SINV');
    $sinv->lines()->create([...$line, 'service_name' => 'خدمة', 'commission_pct' => 0, 'commission_amount' => 0]);
    $sinv->lines()->create([...$line, 'service_name' => 'ورق', 'branch_service_id' => $service->id, 'commission_pct' => 0, 'commission_amount' => 0]);
    $this->get(route('invoices.print', ['type' => 'service', 'id' => $sinv->id]))->assertOk()->assertInertia($images);

    $inv = $invoice(ProductInvoice::class, 'INV');
    $inv->lines()->create([...$line, 'product_name' => 'يدوي']);
    $inv->lines()->create([...$line, 'product_name' => 'ورق', 'product_id' => $this->product->id]);
    $this->get(route('invoices.print', ['type' => 'product', 'id' => $inv->id]))->assertOk()->assertInertia($images);

    $this->actingAs($this->accountant)
        ->post(route('quotations.store', 'product'), ['lines' => [['product_id' => $this->product->id, 'qty' => 1, 'unit_price' => 23]]])
        ->assertSessionHasNoErrors();
    $this->get(route('pos.product.quotation.print', Quotation::sole()))
        ->assertInertia(fn ($page) => $page->where('lineImages.0', fn ($url) => str_contains((string) $url, 'cup.png')));
});

describe('task 289 — bulk start and stop of the POS sale', function () {
    beforeEach(function () {
        $this->others = Product::factory()->count(2)->create(['branch_id' => $this->branch->id]);
        $this->bulk = fn (array $data) => $this->actingAs($this->branchAdmin)
            ->post(route('inventory.products.bulk'), ['ids' => [$this->product->id, ...$this->others->modelKeys()], ...$data]);
        $this->rate = fn (Product $p) => (float) UserService::where('branch_service_id', BranchService::where('product_id', $p->id)->value('id'))
            ->where('user_id', $this->employee->id)->value('commission_override_pct');
    });

    it('previews without writing, then enables all but the ones already on sale', function () {
        sellAsService(10);

        ($this->bulk)(['action' => 'pos_enable', 'commission_pct' => 5, 'preview' => true])
            ->assertJsonCount(2, 'rows')->assertJsonPath('rows.0.before', 'غير مفعّل')->assertJsonPath('rows.0.after', 'مفعّل — عمولة 5%');
        expect(BranchService::whereNotNull('product_id')->count())->toBe(1);

        ($this->bulk)(['action' => 'pos_enable', 'commission_pct' => 5])->assertSessionHas('success');
        expect(BranchService::whereNotNull('product_id')->count())->toBe(3)
            ->and(($this->rate)($this->product))->toBe(10.0)
            ->and(($this->rate)($this->others[0]))->toBe(5.0);
    });

    it('uses the base commission without a rate, and keeps the earlier one after a stop', function () {
        sellAsService(10);

        ($this->bulk)(['action' => 'pos_disable'])->assertSessionHas('success');
        expect(BranchService::where('product_id', $this->product->id)->sole()->product_sale_stopped_at)->not->toBeNull()
            ->and(BranchService::whereNotNull('product_id')->count())->toBe(1);

        ($this->bulk)(['action' => 'pos_enable', 'commission_pct' => '', 'preview' => true])
            ->assertJsonPath('rows.0.after', 'مفعّل — العمولات السابقة')->assertJsonPath('rows.1.after', 'مفعّل — العمولة الأساسية');
        ($this->bulk)(['action' => 'pos_enable', 'commission_pct' => '']);
        expect(($this->rate)($this->product))->toBe(10.0)
            ->and(($this->rate)($this->others[0]))->toBe(30.0);
    });

    it('refuses a rate above 100 and another branch\'s product', function () {
        ($this->bulk)(['action' => 'pos_enable', 'commission_pct' => 101])->assertSessionHasErrors('commission_pct');

        $foreign = Product::factory()->create(['branch_id' => Branch::factory()->create()->id]);
        ($this->bulk)(['ids' => [$foreign->id], 'action' => 'pos_enable'])->assertForbidden();
    });
});

it('names the invoice in the list from its lines: products, mixed, services (task 280)', function () {
    $service = sellAsService();
    $template = ServiceTemplate::factory()->create();
    BranchService::create(['branch_id' => $this->branch->id, 'service_template_id' => $template->id, 'base_commission_pct' => 0, 'max_discount_pct' => 0, 'is_tahazir' => false, 'is_active' => true]);
    $ordinary = BranchService::where('service_template_id', $template->id)->firstOrFail();
    UserService::create(['user_id' => $this->employee->id, 'branch_service_id' => $ordinary->id]);

    $products = productInvoice($service, 1);
    $mixed = productInvoice($service, 1, $ordinary);
    $this->actingAs($this->employee)->post(route('pos.service.store'), [
        'payment_method_id' => $this->cash->id, 'status' => 'due',
        'lines' => [['branch_service_id' => $ordinary->id, 'qty' => 1, 'unit_price' => 100, 'discount_pct' => 0]],
    ])->assertSessionHasNoErrors();
    $services = ServiceInvoice::latest('id')->firstOrFail();

    $items = collect($this->actingAs($this->branchAdmin)->get(route('invoices.index'))->viewData('page')['props']['items']['data']);
    $labels = $items->pluck('typeLabel', 'id');

    expect($labels[$products->id])->toBe('فاتورة منتجات')
        ->and($labels[$mixed->id])->toBe('فاتورة خدمات ومنتجات')
        ->and($labels[$services->id])->toBe('فاتورة خدمات')
        ->and($items->pluck('type')->unique()->all())->toBe(['service']);

    // The invoice page and the refund lookup name it the same.
    foreach ([$products, $mixed, $services] as $invoice) {
        $this->get(route('invoices.show', ['type' => 'service', 'id' => $invoice->id]))
            ->assertInertia(fn ($page) => $page->where('invoice.typeLabel', $labels[$invoice->id]));
    }
    payProductInvoice($products, 23);
    $this->actingAs($this->branchAdmin)->getJson(route('refunds.lookup', ['number' => $products->invoice_number]))
        ->assertJsonPath('invoice.typeLabel', 'فاتورة منتجات');
});

it('sends the other linked branches\' quantities to the POS card, active rows only (task 282)', function () {
    sellAsService();
    $stockIn = function (Branch $branch, float $qty, bool $active = true) {
        $row = Product::factory()->create(['branch_id' => $branch->id, 'product_master_id' => $this->product->product_master_id, 'is_active' => $active]);
        StockMovement::factory()->create([
            'product_id' => $row->id, 'branch_id' => $branch->id,
            'type' => StockMovementTypeEnum::OPENING_STOCK, 'qty' => $qty, 'created_by' => $this->branchAdmin->id,
        ]);
    };
    $stockIn(Branch::factory()->create(['name' => 'الجوف']), 30);
    $stockIn(Branch::factory()->create(['name' => 'الذهبية']), 15);
    $stockIn(Branch::factory()->create(['name' => 'موقوف']), 99, false);

    $this->actingAs($this->employee)->get(route('pos.service.create'))
        ->assertInertia(fn ($page) => $page->where('services.0.otherBranchesStock', [
            ['branchName' => 'الجوف', 'stock' => 30],
            ['branchName' => 'الذهبية', 'stock' => 15],
        ]));
});
