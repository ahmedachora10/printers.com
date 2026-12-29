<?php

use App\Enums\ProductPermissionEnum;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use App\Models\User;
use App\Notifications\StockTransferNotification;
use Database\Seeders\RolesAndPermissionsSeeder;

/*
 * Task 312 — the products manager: the products of one branch, and beyond them only what the super
 * admin granted.
 */
beforeEach(function () {
    $this->withoutVite();
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->branch = Branch::factory()->create();
    $this->superAdmin = User::factory()->create();
    $this->superAdmin->addRole(Roles::SUPER_ADMIN->value);
    $this->manager = User::factory()->create(['branch_id' => $this->branch->id]);
    $this->manager->addRole(Roles::PRODUCTS_MANAGER->value);
    $this->product = Product::factory()->create(['branch_id' => $this->branch->id, 'cost_price' => 7, 'selling_price' => 20, 'current_stock' => 10]);
    $this->grant = fn (ProductPermissionEnum ...$p) => $this->manager->syncPermissions(array_column($p, 'value'));
});

it('lands on the products of their branch, without costs', function () {
    Product::factory()->create(['branch_id' => Branch::factory()]);

    $this->actingAs($this->manager)->get(route('dashboard'))->assertRedirect(route('inventory.products.index'));
    $this->get(route('inventory.products.index'))->assertOk()->assertInertia(fn ($page) => $page
        ->count('items.data', 1)
        ->where('items.data.0.costPrice', null)
        ->where('items.data.0.valuation', null)
        ->where('stats.costValue', null)
        ->where('stats.saleValue', null)
        ->where('stats.stagnantValue', null)
        ->where('canBulkEdit', false)
        ->where('canAdjustStock', false)
        ->where('commissionEditors', null));

    ($this->grant)(ProductPermissionEnum::COSTS);
    $this->get(route('inventory.products.index'))->assertInertia(fn ($page) => $page->where('items.data.0.costPrice', 7)->where('stats.costValue', 70));
});

it('adds and edits products without touching the cost it cannot see', function () {
    $this->actingAs($this->manager)->post(route('inventory.products.store'), [
        'name' => 'كوب', 'category_id' => ProductCategory::factory()->create()->id, 'unit_id' => ProductUnit::factory()->create()->id,
        'cost_price' => 99, 'selling_price' => 15,
    ])->assertSessionHasNoErrors();
    expect(Product::where('name', 'كوب')->sole())->branch_id->toBe($this->branch->id)->cost_price->toEqual(0);

    $this->put(route('inventory.products.update', $this->product), ['cost_price' => 1, 'selling_price' => 25])->assertSessionHasNoErrors();
    expect($this->product->fresh())->cost_price->toEqual(7)->selling_price->toEqual(25);

    $other = Product::factory()->create(['branch_id' => Branch::factory()]);
    $this->put(route('inventory.products.update', $other), ['selling_price' => 25])->assertForbidden();
});

it('never enters what is the managers\' alone', function (string $method, string $route) {
    ($this->grant)(...ProductPermissionEnum::cases());

    $this->actingAs($this->manager)->{$method}(route($route, str_contains($route, 'products.') && ! str_ends_with($route, 'export') && ! str_ends_with($route, 'bulk') ? $this->product : []))->assertForbidden();
})->with([
    ['delete', 'inventory.products.destroy'],
    ['post', 'inventory.products.sell-as-service'],
    ['get', 'inventory.products.export'],
    ['post', 'inventory.products.bulk'],
    ['get', 'inventory.product-masters.index'],
    ['get', 'users.index'],
    ['get', 'invoices.index'],
    ['get', 'reports.sales'],
    ['get', 'expenses.index'],
]);

it('opens each area, and its sidebar item, by its own permission', function (ProductPermissionEnum $permission, array $routes) {
    $urls = fn () => collect($this->get(route('inventory.products.index'))->inertiaProps('auth.sidebarItems'))->pluck('items')->flatten(1)->pluck('url');

    ($this->grant)(...array_filter(ProductPermissionEnum::cases(), fn ($p) => $p !== $permission));
    $this->actingAs($this->manager);
    foreach ($routes as $route) {
        $this->get(route($route))->assertForbidden();
        expect($urls())->not->toContain(route($route));
    }

    ($this->grant)($permission);
    foreach ($routes as $route) {
        $this->get(route($route))->assertOk();
        expect($urls())->toContain(route($route));
    }
    expect($urls())->toHaveCount(count($routes) + 2); // + products and notifications
})->with([
    [ProductPermissionEnum::CATEGORIES, ['product-categories.index']],
    [ProductPermissionEnum::ADJUST_STOCK, ['inventory.stock-movements.index']],
    [ProductPermissionEnum::TRANSFER, ['inventory.stock-transfers.index']],
    [ProductPermissionEnum::PURCHASING, ['inventory.suppliers.index', 'inventory.purchase-orders.index']],
    [ProductPermissionEnum::RECONCILE, ['inventory.stock-reconciliations.index']],
]);

it('adjusts the stock when granted, dropping a cost it cannot see', function () {
    $post = fn () => $this->actingAs($this->manager)->post(route('inventory.stock-movements.store'), [
        'product_id' => $this->product->id, 'type' => 'adjustment_in', 'qty' => 3, 'unit_cost' => 5,
    ]);
    $post()->assertForbidden();

    ($this->grant)(ProductPermissionEnum::ADJUST_STOCK);
    $post()->assertSessionHasNoErrors();
    expect($this->product->stockMovements()->sole())->qty->toEqual(3)->unit_cost->toBeNull();
});

it('is told of the branch transfers only when granted', function () {
    StockTransferNotification::toBranch($this->branch->id, 'ع', 'ن');
    expect($this->manager->notifications()->count())->toBe(0);

    ($this->grant)(ProductPermissionEnum::TRANSFER);
    StockTransferNotification::toBranch($this->branch->id, 'ع', 'ن');
    expect($this->manager->notifications()->count())->toBe(1);
});

it('takes its permissions from the super admin alone', function () {
    $payload = fn (array $extra) => [
        'name' => 'مسؤول', 'username' => $this->manager->username, 'email' => $this->manager->email,
        'role' => Roles::PRODUCTS_MANAGER->value, 'branch_id' => $this->branch->id, ...$extra,
    ];
    $granted = fn () => $this->manager->permissions()->pluck('name')->sort()->values()->all();

    $this->actingAs($this->superAdmin)->put(route('users.update', $this->manager), $payload(['branch_id' => null]))->assertSessionHasErrors('branch_id');
    $this->put(route('users.update', $this->manager), $payload(['permissions' => ['manage-branches']]))->assertSessionHasErrors('permissions.0');
    $this->put(route('users.update', $this->manager), $payload(['permissions' => ['transfer-stock', 'adjust-stock']]))->assertSessionHasNoErrors();
    expect($granted())->toBe(['adjust-stock', 'transfer-stock']);

    $admin = User::factory()->create();
    $admin->addRole(Roles::BRANCH_ADMIN->value);
    $this->branch->update(['owner_id' => $admin->id]);
    $this->actingAs($admin)->put(route('users.update', $this->manager), $payload(['permissions' => ['view-product-costs']]))->assertSessionHasNoErrors();
    expect($granted())->toBe(['adjust-stock', 'transfer-stock']);

    $this->actingAs($this->superAdmin)->put(route('users.update', $this->manager), $payload(['permissions' => []]))->assertSessionHasNoErrors();
    expect($granted())->toBe([]);
});
