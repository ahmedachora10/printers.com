<?php

use App\Enums\Roles;
use App\Enums\ServicePricingTypeEnum;
use App\Enums\StockMovementTypeEnum;
use App\Models\AgentService;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use App\Models\ServiceInvoice;
use App\Models\ServiceTemplate;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

/**
 * Client answers (5 December 2026): a service entered from the start becomes a stock product — the
 * same row, so no commission or invoice is lost.
 */
beforeEach(function () {
    $this->withoutVite();
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->admin = User::factory()->create();
    $this->admin->addRole(Roles::BRANCH_ADMIN->value);
    $this->branch = Branch::factory()->create(['owner_id' => $this->admin->id, 'vat_rate_override' => 15]);
    $this->admin->update(['branch_id' => $this->branch->id]);

    $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
    $this->employee->addRole(Roles::EMPLOYEE->value);

    $this->category = ProductCategory::factory()->create();
    $this->unit = ProductUnit::factory()->create();

    $this->template = ServiceTemplate::factory()->create(['branch_id' => $this->branch->id, 'name' => 'رول أب']);
    $this->service = convertibleService([
        'branch_id' => $this->branch->id,
        'service_template_id' => $this->template->id,
        'pricing_type' => ServicePricingTypeEnum::Unit,
        'price_per_sqm' => 150,
        'materials_cost' => 60,
        'max_selling_price' => 200,
        'note_examples' => ['مقاس 80×200'],
        'is_active' => true,
    ]);
    UserService::create(['user_id' => $this->employee->id, 'branch_service_id' => $this->service->id, 'commission_override_pct' => 10]);
});

function convertibleService(array $attrs): BranchService
{
    $attrs['service_template_id'] ??= ServiceTemplate::factory()->create(['branch_id' => $attrs['branch_id']])->id;

    // BranchService is a Pivot row that does not return its id from create — it is read afterwards.
    BranchService::create([
        'base_commission_pct' => 0,
        'max_discount_pct' => 0,
        'pricing_type' => ServicePricingTypeEnum::Unit,
        'price_per_sqm' => 10,
        'is_active' => true,
        ...$attrs,
    ]);

    return BranchService::where('branch_id', $attrs['branch_id'])->where('service_template_id', $attrs['service_template_id'])->firstOrFail();
}

function convertRows(array $rows)
{
    return test()->actingAs(test()->admin)->post(route('branch-services.convert-to-products'), ['rows' => $rows]);
}

function newProductRow(BranchService $service, array $overrides = []): array
{
    return [
        'branch_service_id' => $service->id,
        'category_id' => test()->category->id,
        'unit_id' => test()->unit->id,
        'selling_price' => 150,
        'cost_price' => 60,
        'opening_stock' => 20,
        ...$overrides,
    ];
}

it('turns the same service row into a stocked product and keeps everything on it', function () {
    $agent = User::factory()->create(['branch_id' => $this->branch->id]);
    $agent->addRole(Roles::AGENT->value);
    $agentService = AgentService::create([
        'agent_id' => $agent->id,
        'branch_service_id' => $this->service->id,
        'commission_type' => 'fixed',
        'commission_value' => 3,
    ]);

    convertRows([newProductRow($this->service)])->assertSessionHasNoErrors();

    $service = $this->service->refresh();
    $product = Product::where('name', 'رول أب')->firstOrFail();

    expect($service->product_id)->toBe($product->id)
        ->and($product->selling_price)->toEqual(150)
        ->and($product->cost_price)->toEqual(60)
        ->and($product->current_stock)->toEqual(20)
        ->and($product->pricing_type)->toBe(ServicePricingTypeEnum::Unit)
        // The same row: the employee's and agent's commission, the price limits and the note
        // examples remain.
        ->and(UserService::where('branch_service_id', $service->id)->value('commission_override_pct'))->toEqual(10)
        ->and(AgentService::find($agentService->id)?->branch_service_id)->toBe($service->id)
        ->and($service->max_selling_price)->toEqual(200)
        ->and($service->note_examples)->toBe(['مقاس 80×200'])
        ->and($service->materials()->pluck('product_id')->all())->toBe([$product->id])
        ->and(StockMovement::where('product_id', $product->id)->where('type', StockMovementTypeEnum::OPENING_STOCK)->sum('qty'))->toEqual(20)
        ->and(Activity::where('description', 'تحويل خدمة إلى منتج')->where('subject_id', $service->id)->exists())->toBeTrue();
});

it('links to an existing product, applies the approved price to both and keeps old invoices as they were', function () {
    $existing = Product::factory()->create([
        'branch_id' => $this->branch->id,
        'category_id' => $this->category->id,
        'unit_id' => $this->unit->id,
        'name' => 'رول أب ستاند',
        'selling_price' => 140,
        'cost_price' => 55,
    ]);

    $cash = PaymentMethod::factory()->create(['is_active' => true, 'requires_attachment' => false]);
    $this->actingAs($this->employee)->post(route('pos.service.store'), [
        'payment_method_id' => $cash->id,
        'status' => 'due',
        'lines' => [['branch_service_id' => $this->service->id, 'qty' => 1, 'unit_price' => 150, 'discount_pct' => 0]],
    ])->assertSessionHasNoErrors();
    $oldLine = ServiceInvoice::firstOrFail()->lines()->firstOrFail();

    convertRows([[
        'branch_service_id' => $this->service->id,
        'product_id' => $existing->id,
        'selling_price' => 145,
        'cost_price' => 58,
        'opening_stock' => 5,
    ]])->assertSessionHasNoErrors();

    expect(Product::count())->toBe(1)
        ->and($existing->refresh()->selling_price)->toEqual(145)
        ->and($existing->current_stock)->toEqual(5)
        ->and($this->service->refresh()->price_per_sqm)->toEqual(145)
        ->and($this->service->materials_cost)->toEqual(58)
        ->and((float) $oldLine->refresh()->unit_price)->toEqual(150.0)
        ->and($oldLine->service_name)->toBe('رول أب');
});

it('splits a general template off for the converted branch so other branches keep the service', function () {
    $general = ServiceTemplate::factory()->create(['branch_id' => null, 'name' => 'كوب مطبوع']);
    $mine = convertibleService(['branch_id' => $this->branch->id, 'service_template_id' => $general->id, 'price_per_sqm' => 25]);
    $other = convertibleService(['branch_id' => Branch::factory()->create()->id, 'service_template_id' => $general->id]);

    convertRows([newProductRow($mine, ['selling_price' => 25, 'cost_price' => 8])])->assertSessionHasNoErrors();

    expect($mine->refresh()->service_template_id)->not->toBe($general->id)
        ->and($mine->serviceTemplate->branch_id)->toBe($this->branch->id)
        ->and($mine->serviceTemplate->name)->toBe('كوب مطبوع')
        ->and($other->refresh()->service_template_id)->toBe($general->id)
        ->and($other->product_id)->toBeNull()
        ->and($general->refresh()->name)->toBe('كوب مطبوع');
});

it('converts a linear service into a linear product', function () {
    $this->service->update(['pricing_type' => ServicePricingTypeEnum::Linear]);

    convertRows([newProductRow($this->service)])->assertSessionHasNoErrors();

    expect($this->service->refresh()->product->pricing_type)->toBe(ServicePricingTypeEnum::Linear);
});

it('refuses a pricing-type mismatch and rolls the whole batch back', function () {
    $sqmProduct = Product::factory()->create([
        'branch_id' => $this->branch->id,
        'category_id' => $this->category->id,
        'unit_id' => $this->unit->id,
        'pricing_type' => 'sqm',
    ]);
    $second = convertibleService(['branch_id' => $this->branch->id]);

    convertRows([
        newProductRow($second),
        ['branch_service_id' => $this->service->id, 'product_id' => $sqmProduct->id, 'selling_price' => 1, 'cost_price' => 1],
    ])->assertSessionHasErrors('rows');

    expect($second->refresh()->product_id)->toBeNull()
        ->and(Product::count())->toBe(1);
});

it('refuses a product from another branch and a branch admin converting another branch', function () {
    $otherAdmin = User::factory()->create();
    $otherAdmin->addRole(Roles::BRANCH_ADMIN->value);
    $otherBranch = Branch::factory()->create(['owner_id' => $otherAdmin->id]);
    $foreign = Product::factory()->create(['branch_id' => $otherBranch->id, 'category_id' => $this->category->id, 'unit_id' => $this->unit->id]);

    convertRows([['branch_service_id' => $this->service->id, 'product_id' => $foreign->id, 'selling_price' => 1, 'cost_price' => 1]])
        ->assertSessionHasErrors('rows.0.product_id');

    $this->actingAs($otherAdmin)->post(route('branch-services.convert-to-products'), ['rows' => [newProductRow($this->service)]])
        ->assertForbidden();
});

it('lets the products screen edit the sale settings of a converted product', function () {
    convertRows([newProductRow($this->service)]);

    $this->patch(route('branch-services.sale-settings.update', $this->service), [
        'max_discount_pct' => 5,
        'max_selling_price' => 180,
        'min_selling_price' => 120,
        'note_examples' => ['مقاس 85×200', 'مع شنطة'],
    ])->assertSessionHasNoErrors();

    expect($this->service->refresh()->min_selling_price)->toEqual(120)
        ->and($this->service->max_discount_pct)->toEqual(5)
        ->and($this->service->note_examples)->toBe(['مقاس 85×200', 'مع شنطة'])
        // What the product mirrors is not touched by this save.
        ->and($this->service->price_per_sqm)->toEqual(150);
});

it('takes the converted service off the services screen and marks its product linked', function () {
    $kept = convertibleService(['branch_id' => $this->branch->id]);
    convertRows([newProductRow($this->service)]);

    $this->get(route('branch-services.index'))
        ->assertInertia(fn ($page) => $page
            ->has('branchServices.data', 1)
            ->where('branchServices.data.0.id', $kept->id)
            ->where('products', fn ($products) => collect($products)->firstWhere('name', 'رول أب')['linked'] === true));
});

it('gives the super admin the conversion options of one branch on demand', function () {
    $super = User::factory()->create();
    $super->addRole(Roles::SUPER_ADMIN->value);
    $product = Product::factory()->create(['branch_id' => $this->branch->id, 'category_id' => $this->category->id, 'unit_id' => $this->unit->id]);

    $this->actingAs($super)->get(route('service-templates.index'))
        ->assertInertia(fn ($page) => $page->missing('convertOptions'));

    $this->actingAs($super)->get(route('service-templates.index', ['convert_branch' => $this->branch->id]))
        ->assertInertia(fn ($page) => $page->reloadOnly('convertOptions', fn ($reload) => $reload
            ->where('convertOptions.products.0.id', $product->id)
            ->where('convertOptions.products.0.linked', false)));
});

it('hands the products screen the commission editors and sale settings of a converted product', function () {
    convertRows([newProductRow($this->service)]);
    $serviceId = $this->service->id;

    $this->actingAs($this->admin)->get(route('inventory.products.index'))
        ->assertInertia(fn ($page) => $page
            ->where('items.data.0.branchServiceId', $serviceId)
            ->where('items.data.0.saleSettings.maxSellingPrice', 200)
            ->where("commissionEditors.employeeCommissions.{$serviceId}.0.userId", $this->employee->id)
            ->where("commissionEditors.branchEmployees.{$this->branch->id}.0.id", $this->employee->id));

    $accountant = User::factory()->create(['branch_id' => $this->branch->id]);
    $accountant->addRole(Roles::ACCOUNTANT->value);

    $this->actingAs($accountant)->get(route('inventory.products.index'))
        ->assertInertia(fn ($page) => $page->missing('commissionEditors.branchEmployees'));
});

it('logs who changed the product price and the sale settings, with old and new values', function () {
    convertRows([newProductRow($this->service)]);
    $product = $this->service->refresh()->product;

    $this->actingAs($this->admin);
    $product->update(['selling_price' => 160]);
    $this->patch(route('branch-services.sale-settings.update', $this->service), ['max_discount_pct' => 7])->assertSessionHasNoErrors();

    $productLog = Activity::where('log_name', 'inventory')->where('subject_type', Product::class)->latest('id')->firstOrFail();
    $serviceLog = Activity::where('log_name', 'services')->where('description', 'updated')->latest('id')->firstOrFail();

    expect($productLog->causer_id)->toBe($this->admin->id)
        ->and((float) $productLog->properties['old']['selling_price'])->toBe(150.0)
        ->and((float) $productLog->properties['attributes']['selling_price'])->toBe(160.0)
        ->and($productLog->properties['attributes'])->not->toHaveKey('current_stock')
        ->and((float) $serviceLog->properties['attributes']['max_discount_pct'])->toBe(7.0);
});

it('moves the product share of a mixed service invoice to the product row without changing any total', function () {
    convertRows([newProductRow($this->service)]);
    $plain = convertibleService(['branch_id' => $this->branch->id, 'price_per_sqm' => 450]);
    UserService::create(['user_id' => $this->employee->id, 'branch_service_id' => $plain->id, 'commission_override_pct' => 10]);

    $cash = PaymentMethod::factory()->create(['is_active' => true, 'requires_attachment' => false]);
    $this->actingAs($this->employee)->post(route('pos.service.store'), [
        'payment_method_id' => $cash->id,
        'status' => 'due',
        'lines' => [
            ['branch_service_id' => $this->service->id, 'qty' => 1, 'unit_price' => 150, 'discount_pct' => 0],
            ['branch_service_id' => $plain->id, 'qty' => 1, 'unit_price' => 450, 'discount_pct' => 0],
        ],
    ])->assertSessionHasNoErrors();

    $invoice = ServiceInvoice::firstOrFail();
    $accountant = User::factory()->create(['branch_id' => $this->branch->id]);
    $accountant->addRole(Roles::ACCOUNTANT->value);
    $this->actingAs($accountant)->post(route('invoices.payments.store', ['type' => 'service', 'id' => $invoice->id]), [
        'amount' => 300, 'payment_method_id' => $cash->id,
    ])->assertSessionHasNoErrors();

    // A product of 150 out of 600 = a quarter of the invoice: a quarter of what was collected goes
    // to products, and the rest to services.
    $this->actingAs($this->admin)->get(route('reports.sales'))
        ->assertInertia(fn ($page) => $page
            ->where('byType.0.type', 'product')
            ->where('byType.0.total', 75)
            ->where('byType.0.count', 1)
            ->where('byType.1.type', 'service')
            ->where('byType.1.total', 225)
            ->where('byType.1.count', 1)
            ->where('totals.total', 300)
            ->where('totals.invoiceCount', 1));
});
