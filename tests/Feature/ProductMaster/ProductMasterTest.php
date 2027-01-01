<?php

use App\Actions\Product\SellProductAsServiceAction;
use App\Enums\Roles;
use App\Exports\ProductsExport;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductMaster;
use App\Models\ProductUnit;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;

beforeEach(function () {
    $this->withoutVite();
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->superAdmin = User::factory()->create();
    $this->superAdmin->addRole(Roles::SUPER_ADMIN->value);

    $this->admin = User::factory()->create();
    $this->admin->addRole(Roles::BRANCH_ADMIN->value);
    $this->branch = Branch::factory()->create(['owner_id' => $this->admin->id]);
    $this->otherBranch = Branch::factory()->create();
    $this->branch->syncLinks([$this->otherBranch->id]);

    $this->category = ProductCategory::factory()->create();
    $this->unit = ProductUnit::factory()->create();
});

function productPayload(array $overrides = []): array
{
    return [
        'name' => 'كوب مطبوع',
        'category_id' => test()->category->id,
        'unit_id' => test()->unit->id,
        'cost_price' => 5,
        'selling_price' => 15,
        'is_active' => true,
        ...$overrides,
    ];
}

it('creates one master card with the same SKU in every chosen branch', function () {
    $this->actingAs($this->superAdmin)
        ->post(route('inventory.products.store'), productPayload(['branch_ids' => [$this->branch->id, $this->otherBranch->id]]))
        ->assertSessionHasNoErrors();

    $master = ProductMaster::sole();
    expect($master->products()->pluck('sku')->unique()->all())->toBe([$master->sku])
        ->and($master->products()->count())->toBe(2);
});

it('links a card a branch admin creates to their own branch', function () {
    $this->actingAs($this->admin)->post(route('inventory.products.store'), productPayload())->assertSessionHasNoErrors();

    expect(ProductMaster::sole()->products()->pluck('branch_id')->all())->toBe([$this->branch->id]);
});

it('refuses a second card with the same name after normalisation', function () {
    $this->actingAs($this->admin)->post(route('inventory.products.store'), productPayload(['name' => 'كوب  مطبوعة']))->assertSessionHasNoErrors();

    $this->actingAs($this->superAdmin)
        ->post(route('inventory.products.store'), productPayload(['name' => 'كوب مطبوعه', 'branch_ids' => [$this->otherBranch->id]]))
        ->assertSessionHasErrors('name');

    expect(ProductMaster::count())->toBe(1);
});

it('pushes a super admin edit of the card to every branch row', function () {
    $this->actingAs($this->superAdmin)
        ->post(route('inventory.products.store'), productPayload(['branch_ids' => [$this->branch->id, $this->otherBranch->id]]));
    $master = ProductMaster::sole();

    $this->put(route('inventory.product-masters.update', $master), [
        'name' => 'كوب حراري',
        'sku' => 'CUP-1',
        'category_id' => $this->category->id,
        'unit_id' => $this->unit->id,
        'pricing_type' => 'unit',
        'description' => 'سعة 330 مل',
    ])->assertSessionHasNoErrors();

    expect(Product::pluck('name')->unique()->all())->toBe(['كوب حراري'])
        ->and(Product::pluck('sku')->unique()->all())->toBe(['CUP-1']);
});

it('lets a branch admin change only the branch price, not the shared data', function () {
    $this->actingAs($this->superAdmin)
        ->post(route('inventory.products.store'), productPayload(['branch_ids' => [$this->branch->id, $this->otherBranch->id]]));
    $mine = Product::where('branch_id', $this->branch->id)->sole();

    $this->actingAs($this->admin)
        ->put(route('inventory.products.update', $mine), productPayload(['name' => 'اسم آخر', 'selling_price' => 22]))
        ->assertSessionHasNoErrors();

    expect($mine->fresh()->name)->toBe('كوب مطبوع')
        ->and((float) $mine->fresh()->selling_price)->toBe(22.0)
        ->and((float) Product::where('branch_id', $this->otherBranch->id)->sole()->selling_price)->toBe(15.0);

    $this->put(route('inventory.product-masters.update', $mine->master), [
        'name' => 'x', 'sku' => 'X', 'category_id' => $this->category->id, 'unit_id' => $this->unit->id, 'pricing_type' => 'unit',
    ])->assertForbidden();
});

it('hides an unlinked card from the branch admin, who does not link it — the super admin does (task 302)', function () {
    $this->actingAs($this->superAdmin)
        ->post(route('inventory.products.store'), productPayload(['branch_ids' => [$this->otherBranch->id]]));
    $master = ProductMaster::sole();
    $prices = ['cost_price' => 6, 'selling_price' => 18];
    $seen = fn (int $count) => $this->actingAs($this->admin)->get(route('inventory.product-masters.index'))
        ->assertInertia(fn ($page) => $page->count('masters.data', $count));

    $seen(0);
    $this->post(route('inventory.product-masters.link', $master), $prices)->assertForbidden();
    $this->post(route('inventory.products.store'), productPayload())
        ->assertSessionHasErrors(['name' => 'يوجد منتجٌ بهذا الاسم غير مربوط بفرعك — اطلب من مدير النظام ربطه.']);

    $link = fn () => $this->actingAs($this->superAdmin)->post(route('inventory.product-masters.link', $master), ['branch_ids' => [$this->branch->id], ...$prices]);
    $link()->assertSessionHasNoErrors();
    $row = Product::where('branch_id', $this->branch->id)->sole();
    expect($row->product_master_id)->toBe($master->id)
        ->and($row->sku)->toBe($master->sku)
        ->and((float) $row->selling_price)->toBe(18.0);
    // A second link for the same branch is refused.
    $link()->assertSessionHasErrors('name');
    $seen(1);
});

it('creates variants with their own SKU, linked where the parent is sold', function () {
    $this->actingAs($this->superAdmin)
        ->post(route('inventory.products.store'), productPayload(['name' => 'تيشيرت', 'sku' => 'TS', 'branch_ids' => [$this->branch->id]]));
    $parent = ProductMaster::sole();

    $this->post(route('inventory.product-masters.variants.store', $parent), ['variants' => [
        ['color' => 'أحمر', 'size' => 'L'],
        ['color' => 'أزرق', 'size' => 'M', 'sku' => 'TS-BLUE-M'],
    ]])->assertSessionHasNoErrors();

    $variants = $parent->variants()->orderBy('id')->get();
    expect($variants->pluck('name')->all())->toBe(['تيشيرت — أحمر — L', 'تيشيرت — أزرق — M'])
        ->and($variants[0]->sku)->toBe('TS-'.$variants[0]->id)
        ->and($variants[1]->sku)->toBe('TS-BLUE-M')
        ->and(Product::where('branch_id', $this->branch->id)->count())->toBe(3);

    // A duplicate variant is refused.
    $this->post(route('inventory.product-masters.variants.store', $parent), ['variants' => [['color' => 'أحمر', 'size' => 'l']]])
        ->assertSessionHasErrors('variants.0.color');

    // Renaming the parent applies to the variants' names and their branches' rows.
    $parent->update(['name' => 'قميص']);
    expect(Product::where('product_master_id', $variants[0]->id)->value('name'))->toBe('قميص — أحمر — L');
});

it('keeps the product-sold-as-service name in step with the card', function () {
    $this->actingAs($this->superAdmin)
        ->post(route('inventory.products.store'), productPayload(['branch_ids' => [$this->branch->id]]));
    $product = Product::sole();
    app(SellProductAsServiceAction::class)->handle($product, 5);

    $product->master->update(['name' => 'كوب سيراميك']);

    expect($product->fresh()->branchService->serviceTemplate->name)->toBe('كوب سيراميك');
});

describe('task 260 — branch rows in the «فروع المنتج» modal', function () {
    beforeEach(function () {
        $this->actingAs($this->superAdmin)
            ->post(route('inventory.products.store'), productPayload(['branch_ids' => [$this->branch->id, $this->otherBranch->id]]));
        $this->master = ProductMaster::sole();
        $this->row = Product::where('branch_id', $this->branch->id)->sole();
    });

    it('edits one branch price with the branch fields alone, leaving the other branch', function () {
        $this->put(route('inventory.products.update', $this->row), ['selling_price' => 20, 'cost_price' => 7, 'min_stock_level' => 3, 'is_active' => false])
            ->assertSessionHasNoErrors();

        expect((float) $this->row->fresh()->selling_price)->toBe(20.0)
            ->and($this->row->fresh()->is_active)->toBeFalse()
            ->and((float) Product::where('branch_id', $this->otherBranch->id)->sole()->selling_price)->toBe(15.0)
            ->and($this->master->fresh()->name)->toBe('كوب مطبوع');
    });

    it('refuses to unlink a branch that still holds stock or has an open purchase order', function () {
        StockMovement::factory()->create(['product_id' => $this->row->id, 'branch_id' => $this->branch->id, 'qty' => 5]);
        $this->delete(route('inventory.products.destroy', $this->row))->assertSessionHasErrors('product');

        StockMovement::factory()->create(['product_id' => $this->row->id, 'branch_id' => $this->branch->id, 'qty' => -5]);
        PurchaseOrderLine::factory()->create(['product_id' => $this->row->id, 'po_id' => PurchaseOrder::factory()->sent()->create(['branch_id' => $this->branch->id])]);
        $this->delete(route('inventory.products.destroy', $this->row))->assertSessionHasErrors('product');

        expect($this->row->fresh()->trashed())->toBeFalse();
    });

    it('unlinks at zero stock keeping the movements, and relinking restores the same row', function () {
        $movement = StockMovement::factory()->create(['product_id' => $this->row->id, 'branch_id' => $this->branch->id, 'qty' => 3]);
        StockMovement::factory()->create(['product_id' => $this->row->id, 'branch_id' => $this->branch->id, 'qty' => -3]);

        $this->delete(route('inventory.products.destroy', $this->row))->assertSessionHasNoErrors();
        expect($this->row->fresh()->trashed())->toBeTrue()
            ->and($movement->fresh())->not->toBeNull();

        $this->post(route('inventory.product-masters.link', $this->master), ['branch_ids' => [$this->branch->id], 'cost_price' => 8, 'selling_price' => 25])
            ->assertSessionHasNoErrors();

        $row = Product::where('branch_id', $this->branch->id)->sole();
        expect($row->id)->toBe($this->row->id)
            ->and((float) $row->selling_price)->toBe(25.0);
    });

    it('stops a branch admin from unlinking another branch', function () {
        $other = Product::where('branch_id', $this->otherBranch->id)->sole();

        $this->actingAs($this->admin)->delete(route('inventory.products.destroy', $other))->assertForbidden();
    });
});

describe('task 261 — the card branches inside «تعديل منتج»', function () {
    beforeEach(function () {
        $this->actingAs($this->superAdmin)
            ->post(route('inventory.products.store'), productPayload(['branch_ids' => [$this->branch->id, $this->otherBranch->id]]));
        $this->master = ProductMaster::sole();
    });

    it('loads the card branch rows on the products screen only when asked with ?master=', function () {
        $this->get(route('inventory.products.index'))
            ->assertInertia(fn ($page) => $page->where('masterBranches', null));

        $this->get(route('inventory.products.index', ['master' => $this->master->id]))
            ->assertInertia(fn ($page) => $page->where('masterBranches.id', $this->master->id)->has('masterBranches.branches', 2));
    });

    it('gives a branch admin no card branches', function () {
        $this->actingAs($this->admin)->get(route('inventory.products.index', ['master' => $this->master->id]))
            ->assertInertia(fn ($page) => $page->where('masterBranches', null));
    });
});

describe('task 262 — the category follows the chosen branches', function () {
    it('sends the super admin every category with its branches', function () {
        $this->category->branches()->sync([$this->branch->id]);

        $this->actingAs($this->superAdmin)->get(route('inventory.products.index'))
            ->assertInertia(fn ($page) => $page->where('categories.0.branchIds', [$this->branch->id]));
    });

    it('saves a product for two branches with a general category, refuses a one-branch category', function () {
        $this->actingAs($this->superAdmin)
            ->post(route('inventory.products.store'), productPayload(['branch_ids' => [$this->branch->id, $this->otherBranch->id]]))
            ->assertSessionHasNoErrors();

        $narrow = ProductCategory::factory()->create();
        $narrow->branches()->sync([$this->branch->id]);
        $this->post(route('inventory.products.store'), productPayload(['name' => 'دفتر', 'category_id' => $narrow->id, 'branch_ids' => [$this->branch->id, $this->otherBranch->id]]))
            ->assertSessionHasErrors('category_id');
    });
});

describe('task 263 — deleting a master card', function () {
    beforeEach(function () {
        $this->actingAs($this->superAdmin)->post(route('inventory.products.store'), productPayload([
            'name' => 'أكواب سحرية', 'sku' => 'MUG', 'branch_ids' => [$this->branch->id, $this->otherBranch->id],
        ]))->assertSessionHasNoErrors();
        $this->master = ProductMaster::sole();
        $this->post(route('inventory.product-masters.variants.store', $this->master), ['variants' => [['color' => 'أحمر']]])->assertSessionHasNoErrors();
        $this->row = $this->master->products()->where('branch_id', $this->branch->id)->sole();
    });

    it('deletes an unsold card with its variant and branch rows, freeing the SKU, despite opening stock', function () {
        StockMovement::factory()->create(['product_id' => $this->row->id, 'branch_id' => $this->branch->id, 'type' => 'opening_stock', 'qty' => 5, 'created_by' => $this->superAdmin->id]);

        $this->delete(route('inventory.product-masters.destroy', $this->master))->assertSessionHasNoErrors();

        expect(ProductMaster::count())->toBe(0)->and(Product::count())->toBe(0)
            ->and(StockMovement::count())->toBe(1);

        $this->post(route('inventory.products.store'), productPayload(['name' => 'أكواب جديدة', 'sku' => 'MUG', 'branch_ids' => [$this->branch->id]]))
            ->assertSessionHasNoErrors();
        expect(ProductMaster::sole()->sku)->toBe('MUG');
    });

    it('refuses a sold card, and «إيقاف في كل الفروع» deactivates every row instead', function () {
        StockMovement::factory()->create(['product_id' => $this->row->id, 'branch_id' => $this->branch->id, 'type' => 'sale_out', 'qty' => -1, 'created_by' => $this->superAdmin->id]);

        $this->delete(route('inventory.product-masters.destroy', $this->master))->assertSessionHasErrors('productMaster');
        expect(ProductMaster::count())->toBe(2);

        $this->patch(route('inventory.product-masters.deactivate', $this->master))->assertSessionHasNoErrors();
        expect(Product::where('is_active', true)->count())->toBe(0)->and(Product::count())->toBe(4);
    });

    it('is the super admin\'s alone', function () {
        $this->actingAs($this->admin)->delete(route('inventory.product-masters.destroy', $this->master))->assertForbidden();
        $this->actingAs($this->admin)->patch(route('inventory.product-masters.deactivate', $this->master))->assertForbidden();
    });
});

describe('task 262(b) — category merge and per-branch stop', function () {
    it('moves products and cards to the main category, widens its scope and deletes the duplicates', function () {
        $main = ProductCategory::factory()->create(['name' => 'دعاية وإعلان']);
        $main->branches()->sync([$this->branch->id]);
        $dup = ProductCategory::factory()->create(['name' => 'دعايه واعلان']);
        $dup->branches()->sync([$this->otherBranch->id]);

        $this->actingAs($this->superAdmin)->post(route('inventory.products.store'), productPayload([
            'category_id' => $dup->id, 'branch_ids' => [$this->otherBranch->id],
        ]))->assertSessionHasNoErrors();
        Product::sole()->delete(); // An unlinked row moves as well

        $this->actingAs($this->admin)->post(route('product-categories.merge'), ['target_id' => $main->id, 'source_ids' => [$dup->id]])->assertForbidden();
        $this->actingAs($this->superAdmin)->post(route('product-categories.merge'), ['target_id' => $main->id, 'source_ids' => [$dup->id]])
            ->assertSessionHasNoErrors();

        expect(ProductCategory::find($dup->id))->toBeNull()
            ->and(Product::withTrashed()->sole()->category_id)->toBe($main->id)
            ->and(ProductMaster::sole()->category_id)->toBe($main->id)
            ->and($main->fresh()->branchIds())->toEqualCanonicalizing([$this->branch->id, $this->otherBranch->id]);
    });

    it('makes the main category general when a duplicate is general', function () {
        $main = ProductCategory::factory()->create();
        $main->branches()->sync([$this->branch->id]);
        $general = ProductCategory::factory()->create();

        $this->actingAs($this->superAdmin)->post(route('product-categories.merge'), ['target_id' => $main->id, 'source_ids' => [$general->id]])
            ->assertSessionHasNoErrors();

        expect($main->fresh()->branchIds())->toBe([]);
    });

    it('hides a category stopped in a branch from new products there, keeping old ones', function () {
        $this->admin->update(['branch_id' => $this->branch->id]);
        $this->actingAs($this->superAdmin)->post(route('inventory.products.store'), productPayload(['branch_ids' => [$this->branch->id]]))
            ->assertSessionHasNoErrors();

        $this->put(route('product-categories.update', $this->category), ['name' => $this->category->name, 'is_active' => true, 'branch_ids' => [], 'stopped_branch_ids' => [$this->branch->id]])
            ->assertSessionHasNoErrors();

        $this->post(route('inventory.products.store'), productPayload(['name' => 'جديد', 'branch_ids' => [$this->branch->id, $this->otherBranch->id]]))
            ->assertSessionHasErrors('category_id');
        $this->post(route('inventory.products.store'), productPayload(['name' => 'جديد', 'branch_ids' => [$this->otherBranch->id]]))
            ->assertSessionHasNoErrors();

        expect(Product::where('branch_id', $this->branch->id)->sole()->category_id)->toBe($this->category->id);

        $this->actingAs($this->admin)->get(route('inventory.products.index'))
            ->assertInertia(fn ($page) => $page->where('categories.0.stoppedBranchIds', [$this->branch->id]));
    });
});

it('shows one row per card with each branch stock and the total in the unified view (task 265)', function () {
    $third = Branch::factory()->create();
    $this->actingAs($this->superAdmin)->post(route('inventory.products.store'), productPayload([
        'name' => 'ورق تصوير', 'branch_ids' => [$this->branch->id, $this->otherBranch->id, $third->id],
    ]))->assertSessionHasNoErrors();
    $this->post(route('inventory.products.store'), productPayload(['name' => 'حبر', 'branch_ids' => [$this->otherBranch->id]]))
        ->assertSessionHasNoErrors();
    foreach ([[$this->branch, 50], [$this->otherBranch, 30], [$third, 20]] as [$branch, $qty]) {
        StockMovement::factory()->create([
            'product_id' => Product::where('name', 'ورق تصوير')->where('branch_id', $branch->id)->value('id'),
            'branch_id' => $branch->id, 'type' => 'opening_stock', 'qty' => $qty, 'created_by' => $this->superAdmin->id,
        ]);
    }
    $paper = ProductMaster::where('name', 'ورق تصوير')->value('id');

    $this->get(route('inventory.products.index', ['view' => 'unified']))
        ->assertInertia(fn ($page) => $page->count('unified.data', 2)
            ->where('unified.data.1.masterId', $paper)
            // Task 308: the linked branches alone, as a list.
            ->where('unified.data.1.stocks.1', ['branchId' => $this->otherBranch->id, 'branch' => $this->otherBranch->name, 'stock' => 30, 'min' => 0])
            ->count('unified.data.0.stocks', 1)
            ->count('unified.data.1.stocks', 3)
            ->where('unified.data.1.total', 100));

    // The branch manager: their branch's cards alone, with the balances of all its branches.
    $this->admin->update(['branch_id' => $this->branch->id]);
    $this->actingAs($this->admin)->get(route('inventory.products.index', ['view' => 'unified']))
        ->assertInertia(fn ($page) => $page->count('unified.data', 1)->where('unified.data.0.total', 100));
    $this->get(route('inventory.products.index'))->assertInertia(fn ($page) => $page->where('unified', null));
});

it('saves the global stock warning ratio for the super admin only and sends it to the products screen (task 266)', function () {
    $this->actingAs($this->superAdmin)->put(route('app-settings.update-inventory-alerts'), ['min_stock_alert_threshold' => 10, 'stock_warning_pct' => 30])
        ->assertSessionHasNoErrors();
    $this->admin->update(['branch_id' => $this->branch->id]);
    $this->actingAs($this->admin)->put(route('app-settings.update-inventory-alerts'), ['min_stock_alert_threshold' => 10, 'stock_warning_pct' => 90])
        ->assertSessionHasNoErrors();

    $this->get(route('inventory.products.index'))->assertInertia(fn ($page) => $page->where('stockWarningPct', 30));
});

it('filters the products screen by stock state, on screen and in the export (task 269)', function () {
    $this->actingAs($this->superAdmin);
    $both = [$this->branch->id, $this->otherBranch->id];
    $this->post(route('inventory.products.store'), productPayload(['name' => 'ورق', 'branch_ids' => $both, 'min_stock_level' => 30]));
    $this->post(route('inventory.products.store'), productPayload(['name' => 'حبر', 'branch_ids' => [$this->branch->id], 'min_stock_level' => 30]));
    $this->post(route('inventory.products.store'), productPayload(['name' => 'كوب', 'branch_ids' => $both]));
    $this->post(route('inventory.products.store'), productPayload(['name' => 'قلم', 'branch_ids' => [$this->branch->id], 'cost_price' => 14]));
    Product::where('name', 'كوب')->where('branch_id', $this->otherBranch->id)->update(['selling_price' => 20]);

    $move = fn (string $name, string $type, float $qty) => StockMovement::factory()->create([
        'product_id' => Product::where('name', $name)->where('branch_id', $this->branch->id)->value('id'),
        'branch_id' => $this->branch->id, 'type' => $type, 'qty' => $qty, 'created_by' => $this->superAdmin->id,
    ]);
    $move('ورق', 'opening_stock', 100);
    $move('ورق', 'sale_out', -10);
    $move('قلم', 'opening_stock', 5);
    $this->travelTo(now()->subDays(40), function () use ($move) {
        $move('حبر', 'opening_stock', 50);
        $move('حبر', 'sale_out', -30); // Its balance of 20 is below its minimum of 30, and its last sale was 40 days ago
    });

    $names = fn (array $query) => collect($this->get(route('inventory.products.index', ['branch' => $this->branch->id, ...$query]))
        ->inertiaProps('items.data'))->pluck('name')->all();

    expect($names(['stock' => 'out']))->toBe(['كوب'])
        ->and($names(['stock' => 'low']))->toBe(['حبر'])
        ->and($names(['stock' => 'stagnant']))->toEqualCanonicalizing(['حبر', 'قلم'])
        ->and($names(['stock' => 'stagnant', 'days' => 60]))->toBe(['قلم'])
        ->and($names(['stock' => 'top']))->toBe(['ورق'])
        ->and($names(['stock' => 'top', 'days' => 60]))->toBe(['حبر', 'ورق'])
        ->and($names(['stock' => 'least', 'days' => 60]))->toBe(['ورق', 'حبر'])
        ->and($names(['stock' => 'partial']))->toEqualCanonicalizing(['حبر', 'قلم'])
        ->and($names(['stock' => 'price_diff']))->toBe(['كوب'])
        ->and($names(['stock' => 'below_cost']))->toBe(['قلم']) // 15 inclusive < 14 × 1.15
        ->and($names(['stock' => 'no_movement']))->toBe(['كوب']);

    $this->get(route('inventory.products.index', ['stock' => 'top', 'days' => 60, 'branch' => $this->branch->id]))
        ->assertInertia(fn ($page) => $page->where('items.data.0.soldQty', 30)->where('filters.days', '60'));
    $this->get(route('inventory.products.index', ['view' => 'unified', 'stock' => 'top']))
        ->assertInertia(fn ($page) => $page->count('unified.data', 1));
    expect((new ProductsExport($this->branch->id, ['stock' => 'below_cost']))->collection())->toHaveCount(1);
});

it('filters to the products with a damage movement, on screen and in the export (task 298)', function () {
    $this->actingAs($this->superAdmin);
    $both = [$this->branch->id, $this->otherBranch->id];
    foreach (['ورق', 'حبر', 'كوب'] as $name) {
        $this->post(route('inventory.products.store'), productPayload(['name' => $name, 'branch_ids' => $both]));
    }
    $move = fn (string $name, int $branchId, string $type) => StockMovement::factory()->create([
        'product_id' => Product::where('name', $name)->where('branch_id', $branchId)->value('id'),
        'branch_id' => $branchId, 'type' => $type, 'qty' => -2, 'created_by' => $this->superAdmin->id,
    ]);
    $move('ورق', $this->branch->id, 'damage_out');
    $move('حبر', $this->branch->id, 'adjustment_out');
    $move('كوب', $this->otherBranch->id, 'damage_out');

    $this->get(route('inventory.products.index', ['branch' => $this->branch->id, 'stock' => 'damaged']))
        ->assertInertia(fn ($page) => $page->count('items.data', 1)->where('items.data.0.name', 'ورق'));
    expect((new ProductsExport($this->branch->id, ['stock' => 'damaged']))->collection())->toHaveCount(1);
});

it('shows the stagnant value and the top consuming branch, and suggests the transfer to it (task 272)', function () {
    $this->actingAs($this->superAdmin);
    $this->post(route('inventory.products.store'), productPayload(['name' => 'ورق', 'branch_ids' => [$this->branch->id, $this->otherBranch->id]]));
    [$idle, $busy] = [Product::where('branch_id', $this->branch->id)->sole(), Product::where('branch_id', $this->otherBranch->id)->sole()];
    $move = fn (Product $p, string $type, float $qty) => StockMovement::factory()->create([
        'product_id' => $p->id, 'branch_id' => $p->branch_id, 'type' => $type, 'qty' => $qty, 'created_by' => $this->superAdmin->id,
    ]);
    $move($idle, 'opening_stock', 50);
    $move($busy, 'opening_stock', 100);
    $move($busy, 'sale_out', -40);

    $this->get(route('inventory.products.index', ['branch' => $this->branch->id, 'stock' => 'stagnant']))
        ->assertInertia(fn ($page) => $page->where('items.data.0.topConsumer', ['branchId' => $this->otherBranch->id, 'branch' => $this->otherBranch->name, 'qty' => 40]));

    $otherAdmin = User::factory()->create();
    $otherAdmin->addRole(Roles::BRANCH_ADMIN->value);
    $this->otherBranch->update(['owner_id' => $otherAdmin->id]);

    $this->post(route('inventory.products.suggest-transfer', [$idle, $this->otherBranch]))->assertSessionHas('success');
    expect($otherAdmin->notifications()->sole()->data['url'])->toContain('request_master='.$idle->product_master_id);
    $this->post(route('inventory.products.suggest-transfer', [$idle, $this->branch]))->assertStatus(422);
});

it('compares each branch net price and margin over cost (task 274)', function () {
    // The client's example: cost 70 and the sale before VAT 100 / 90 / 95 ⇒ 30% / 22.22% / 26.32%.
    $third = Branch::factory()->create();
    $this->actingAs($this->superAdmin)->post(route('inventory.products.store'), productPayload([
        'branch_ids' => [$this->branch->id, $this->otherBranch->id, $third->id], 'cost_price' => 70,
    ]));
    foreach ([[$this->branch, 115], [$this->otherBranch, 103.5], [$third, 109.25]] as [$branch, $price]) {
        $branch->update(['vat_rate_override' => 15]);
        Product::where('branch_id', $branch->id)->update(['selling_price' => $price]);
    }

    $this->get(route('inventory.products.index', ['master' => ProductMaster::sole()->id]))
        ->assertInertia(fn ($page) => $page->where('masterBranches.branches', fn ($rows) => collect($rows)->sortBy('branchId')
            ->map(fn ($row) => [$row['netPrice'], $row['margin']])->values()->all() == [[100, 30], [90, 22.22], [95, 26.32]]));
});

it('sums the stats cards over the branch filter, net of VAT, with the 269 definitions (task 270)', function () {
    $this->actingAs($this->superAdmin);
    $both = [$this->branch->id, $this->otherBranch->id];
    $this->post(route('inventory.products.store'), productPayload(['name' => 'ورق', 'branch_ids' => $both]));
    $this->post(route('inventory.products.store'), productPayload(['name' => 'حبر', 'branch_ids' => [$this->branch->id], 'min_stock_level' => 30]));
    $this->post(route('inventory.products.store'), productPayload(['name' => 'كوب', 'branch_ids' => $both]));

    $move = fn (string $name, string $type, float $qty, ?Branch $branch = null) => StockMovement::factory()->create([
        'product_id' => Product::where('name', $name)->where('branch_id', ($branch ?? $this->branch)->id)->value('id'),
        'branch_id' => ($branch ?? $this->branch)->id, 'type' => $type, 'qty' => $qty, 'created_by' => $this->superAdmin->id,
    ]);
    $move('ورق', 'opening_stock', 100);
    $move('ورق', 'sale_out', -10);
    $move('ورق', 'opening_stock', 10, $this->otherBranch);
    $this->travelTo(now()->subDays(40), fn () => $move('حبر', 'opening_stock', 20)); // Stagnant and below its minimum

    foreach (['requested', 'in_transit', 'received'] as $i => $status) {
        StockTransfer::create([
            'transfer_number' => 'TR-'.$i, 'from_branch_id' => $this->otherBranch->id, 'to_branch_id' => $this->branch->id,
            'status' => $status, 'requested_by' => $this->superAdmin->id,
        ]);
    }

    // The branch: cost (90 + 20) × 5 = 550; sale (90 + 20) × 15 ÷ 1.15 = 1434.78
    $this->get(route('inventory.products.index', ['branch' => $this->branch->id]))
        ->assertInertia(fn ($page) => $page->where('stats', [
            'products' => 3, 'costValue' => 550, 'saleValue' => 1434.78,
            'outCount' => 1, 'lowCount' => 1, 'stagnantValue' => 100, 'pendingTransfers' => 2,
        ]));

    // All branches: the card is counted once, and the other branch's balance enters the value.
    $this->get(route('inventory.products.index'))
        ->assertInertia(fn ($page) => $page->where('stats.products', 3)->where('stats.costValue', 600)->where('stats.outCount', 2));
});

it('previews then applies bulk edits, links cards to more branches and keeps shared fields to the super admin (task 273)', function () {
    $this->actingAs($this->superAdmin);
    $this->post(route('inventory.products.store'), productPayload(['name' => 'ورق', 'branch_ids' => [$this->branch->id]]));
    $this->post(route('inventory.products.store'), productPayload(['name' => 'حبر', 'branch_ids' => [$this->branch->id], 'selling_price' => 20]));
    $ids = Product::orderBy('id')->pluck('id')->all();
    $bulk = fn (array $data) => $this->post(route('inventory.products.bulk'), ['ids' => $ids, ...$data]);

    // The preview writes nothing.
    $bulk(['action' => 'price', 'field' => 'selling_price', 'mode' => 'percent', 'amount' => 10, 'preview' => true])
        ->assertJsonPath('rows.0.before', '15')->assertJsonPath('rows.0.after', '16.5')->assertJsonPath('rows.1.after', '22');
    expect(Product::pluck('selling_price')->map(fn ($p) => (float) $p)->all())->toBe([15.0, 20.0]);

    $bulk(['action' => 'price', 'field' => 'selling_price', 'mode' => 'fixed', 'amount' => -18])->assertSessionHas('success');
    expect(Product::orderBy('id')->pluck('selling_price')->map(fn ($p) => (float) $p)->all())->toBe([0.0, 2.0]);

    $bulk(['action' => 'min_stock', 'min_stock_level' => 7]);
    $bulk(['action' => 'deactivate']);
    expect(Product::where('min_stock_level', 7)->where('is_active', false)->count())->toBe(2);

    $bulk(['action' => 'branches', 'branch_ids' => [$this->branch->id, $this->otherBranch->id], 'preview' => true])
        ->assertJsonCount(2, 'rows')->assertJsonPath('rows.0.branch', $this->otherBranch->name);
    $bulk(['action' => 'branches', 'branch_ids' => [$this->otherBranch->id]]);
    expect(Product::where('branch_id', $this->otherBranch->id)->count())->toBe(2);

    $category = ProductCategory::factory()->create();
    $bulk(['action' => 'category', 'category_id' => $category->id]);
    expect(ProductMaster::where('category_id', $category->id)->count())->toBe(2);

    expect((new ProductsExport(null, ['ids' => [$ids[0]]]))->collection())->toHaveCount(1);

    // The branch manager: their branch's rows alone, and without the shared fields.
    $this->actingAs($this->admin);
    $bulk(['action' => 'activate'])->assertSessionHas('success');
    $bulk(['action' => 'category', 'category_id' => $this->category->id])->assertForbidden();
    $this->post(route('inventory.products.bulk'), ['ids' => Product::where('branch_id', $this->otherBranch->id)->pluck('id')->all(), 'action' => 'activate'])->assertForbidden();
});

it('prints barcodes of the selected rows and saves label templates (task 273)', function () {
    $this->actingAs($this->superAdmin);
    $this->post(route('inventory.products.store'), productPayload(['name' => 'ورق', 'sku' => 'PAP-1', 'branch_ids' => [$this->branch->id, $this->otherBranch->id]]));
    $mine = Product::where('branch_id', $this->branch->id)->sole();

    $this->actingAs($this->admin)->get(route('inventory.products.barcodes', ['ids' => Product::pluck('id')->all()]))
        ->assertInertia(fn ($page) => $page->component('inventory/products/barcodes')
            ->has('products', 1)->where('products.0.id', $mine->id)->where('products.0.code', 'PAP-1'));

    $template = ['name' => 'رفّ', 'width' => 60, 'height' => 40, 'paper' => 'a4'];
    $this->put(route('inventory.products.barcode-templates'), ['templates' => [$template]])->assertSessionHas('success');
    $this->put(route('inventory.products.barcode-templates'), ['templates' => [[...$template, 'paper' => 'roll']]])->assertSessionHasErrors('templates.0.paper');
    $this->get(route('inventory.products.barcodes'))->assertInertia(fn ($page) => $page->where('templates', [$template]));
});

it('saves each user own column order and hidden columns for the products table (task 275)', function () {
    $prefs = ['order' => ['name', 'sku', 'currentStock'], 'hidden' => ['costPrice']];

    $this->actingAs($this->admin)->post(route('table-columns.save'), ['table' => 'products', ...$prefs])->assertNoContent();
    $this->post(route('table-columns.save'), ['table' => 'users', ...$prefs])->assertSessionHasErrors('table');

    $this->get(route('inventory.products.index'))->assertInertia(fn ($page) => $page->where('columnPrefs', $prefs));
    $this->actingAs($this->superAdmin)->get(route('inventory.products.index'))->assertInertia(fn ($page) => $page->where('columnPrefs', null));
});

it('links many cards to many branches with the source branch prices', function () {
    $third = Branch::factory()->create();
    $target = Branch::factory()->create();
    $link = fn (ProductMaster $m, Branch $b, array $row) => Product::factory()->create(['product_master_id' => $m->id, 'branch_id' => $b->id, ...$row]);
    $card = fn (string $name) => ProductMaster::create(['name' => $name, 'category_id' => $this->category->id, 'unit_id' => $this->unit->id]);

    $both = $card('أقلام');
    $link($both, $this->branch, ['selling_price' => 10, 'cost_price' => 4]);
    $link($both, $this->otherBranch, ['selling_price' => 12, 'cost_price' => 5, 'min_stock_level' => 3]);
    $elsewhere = $card('دفاتر');
    $link($elsewhere, $this->branch, ['selling_price' => 20, 'is_active' => false]);
    $never = $card('اختام');
    $unlinked = $card('ملصقات');
    $link($unlinked, $target, ['selling_price' => 9, 'cost_price' => 2])->delete();

    $payload = [
        'ids' => [$both->id, $elsewhere->id, $never->id, $unlinked->id],
        'branch_ids' => [$this->otherBranch->id, $target->id, $third->id],
        'source_branch_id' => $this->otherBranch->id,
    ];
    $before = Product::count();

    $rows = $this->actingAs($this->superAdmin)
        ->postJson(route('inventory.product-masters.bulk-link'), [...$payload, 'preview' => true])
        ->assertOk()->json('rows');
    expect($rows)->toHaveCount(11)->and(Product::count())->toBe($before);

    $this->post(route('inventory.product-masters.bulk-link'), $payload)->assertSessionHasNoErrors();

    $in = fn (ProductMaster $m, Branch $b) => Product::where('product_master_id', $m->id)->where('branch_id', $b->id)->sole();
    expect(Product::count())->toBe($before + 11)
        ->and($in($both, $target))->selling_price->toEqual(12)->cost_price->toEqual(5)->min_stock_level->toEqual(3)->is_active->toBeTrue()
        // Already linked: untouched.
        ->and($in($both, $this->branch))->selling_price->toEqual(10)
        // Not in the source branch: its first linked branch, stopped there and so stopped here.
        ->and($in($elsewhere, $target))->selling_price->toEqual(20)->is_active->toBeFalse()
        ->and($in($never, $target))->selling_price->toEqual(0)->is_active->toBeFalse()
        // Linked before: the row comes back with the price it had.
        ->and($in($unlinked, $target))->selling_price->toEqual(9)->cost_price->toEqual(2)->is_active->toBeFalse();

    $this->postJson(route('inventory.product-masters.bulk-link'), [...$payload, 'preview' => true])->assertJsonCount(0, 'rows');
});

it('leaves bulk linking and its selection to the super admin', function () {
    $parent = ProductMaster::create(['name' => 'تيشيرت', 'category_id' => $this->category->id, 'unit_id' => $this->unit->id]);
    $variant = ProductMaster::create(['variant_of_id' => $parent->id, 'color' => 'أحمر', 'category_id' => $this->category->id, 'unit_id' => $this->unit->id]);
    ProductMaster::create(['name' => 'كوب', 'category_id' => $this->category->id, 'unit_id' => $this->unit->id]);

    $this->actingAs($this->superAdmin)->get(route('inventory.product-masters.index', ['search' => 'تيشيرت']))
        ->assertInertia(fn ($page) => $page->where('allIds', fn ($ids) => $ids->sort()->values()->all() === [$parent->id, $variant->id]));

    $this->actingAs($this->admin)->get(route('inventory.product-masters.index'))->assertInertia(fn ($page) => $page->where('allIds', []));
    $this->post(route('inventory.product-masters.bulk-link'), ['ids' => [$parent->id], 'branch_ids' => [$this->branch->id]])->assertForbidden();
    expect(Product::count())->toBe(0);
});
