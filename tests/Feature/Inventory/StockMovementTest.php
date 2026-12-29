<?php

use App\Actions\StockMovement\RecordStockMovementAction;
use App\Enums\Roles;
use App\Enums\StockMovementTypeEnum;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

describe('Stock Movements', function () {
    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->addRole(Roles::BRANCH_ADMIN->value);

        $this->branch = Branch::factory()->create(['owner_id' => $this->admin->id]);
        $this->admin->update(['branch_id' => $this->branch->id]);
        $this->actingAs($this->admin);

        $this->category = ProductCategory::factory()->create();
        $this->unit = ProductUnit::factory()->create();

        $this->product = Product::factory()->create([
            'branch_id' => $this->branch->id,
            'category_id' => $this->category->id,
            'unit_id' => $this->unit->id,
            'current_stock' => 0,
        ]);
    });

    it('recomputes current_stock as the signed sum of the ledger', function () {
        $action = app(RecordStockMovementAction::class);

        $action->handle($this->product, StockMovementTypeEnum::OPENING_STOCK, 100);
        expect($this->product->refresh()->current_stock)->toEqual(100);

        $action->handle($this->product, StockMovementTypeEnum::SALE_OUT, 30);
        expect($this->product->refresh()->current_stock)->toEqual(70);

        $action->handle($this->product, StockMovementTypeEnum::RETURN_IN, 5);
        expect($this->product->refresh()->current_stock)->toEqual(75);
    });

    it('stores outbound quantities as negative and inbound as positive', function () {
        $action = app(RecordStockMovementAction::class);

        $in = $action->handle($this->product, StockMovementTypeEnum::PURCHASE_IN, 40);
        $out = $action->handle($this->product, StockMovementTypeEnum::ADJUSTMENT_OUT, 10);

        expect($in->qty)->toEqual(40)
            ->and($out->qty)->toEqual(-10);
    });

    it('defaults created_by to the authenticated user', function () {
        $movement = app(RecordStockMovementAction::class)
            ->handle($this->product, StockMovementTypeEnum::OPENING_STOCK, 10);

        expect($movement->created_by)->toBe($this->admin->id);
    });

    it('forbids updating a stock movement', function () {
        $movement = StockMovement::factory()->create([
            'product_id' => $this->product->id,
            'branch_id' => $this->branch->id,
            'created_by' => $this->admin->id,
        ]);

        expect(fn () => $movement->update(['qty' => 999]))
            ->toThrow(RuntimeException::class);
    });

    it('forbids deleting a stock movement', function () {
        $movement = StockMovement::factory()->create([
            'product_id' => $this->product->id,
            'branch_id' => $this->branch->id,
            'created_by' => $this->admin->id,
        ]);

        expect(fn () => $movement->delete())
            ->toThrow(RuntimeException::class);
    });

    it('does not maintain an updated_at column', function () {
        $movement = StockMovement::factory()->create([
            'product_id' => $this->product->id,
            'branch_id' => $this->branch->id,
            'created_by' => $this->admin->id,
        ]);

        expect($movement->updated_at)->toBeNull();
    });
});

describe('Stock Movement Controller', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->addRole(Roles::BRANCH_ADMIN->value);

        $this->branch = Branch::factory()->create(['owner_id' => $this->admin->id]);
        $this->admin->update(['branch_id' => $this->branch->id]);
        $this->actingAs($this->admin);

        $this->category = ProductCategory::factory()->create();
        $this->unit = ProductUnit::factory()->create();

        $this->product = Product::factory()->create([
            'branch_id' => $this->branch->id,
            'category_id' => $this->category->id,
            'unit_id' => $this->unit->id,
            'current_stock' => 0,
        ]);
    });

    // ── RECORD ─────────────────────────────────────────────────────

    it('records opening stock and updates current_stock', function () {
        $this->post(route('inventory.stock-movements.store'), [
            'product_id' => $this->product->id,
            'type' => 'opening_stock',
            'qty' => 50,
        ])->assertRedirect(route('inventory.products.index'));

        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $this->product->id,
            'type' => 'opening_stock',
            'qty' => 50,
        ]);

        expect($this->product->fresh()->current_stock)->toEqual(50);
    });

    it('increases stock with adjustment_in', function () {
        StockMovement::factory()->create([
            'product_id' => $this->product->id,
            'branch_id' => $this->branch->id,
            'type' => 'opening_stock',
            'qty' => 10,
        ]);

        $this->post(route('inventory.stock-movements.store'), [
            'product_id' => $this->product->id,
            'type' => 'adjustment_in',
            'qty' => 5,
        ])->assertRedirect();

        expect($this->product->fresh()->current_stock)->toEqual(15);
    });

    it('decreases stock with adjustment_out', function () {
        StockMovement::factory()->create([
            'product_id' => $this->product->id,
            'branch_id' => $this->branch->id,
            'type' => 'opening_stock',
            'qty' => 20,
        ]);

        $this->post(route('inventory.stock-movements.store'), [
            'product_id' => $this->product->id,
            'type' => 'adjustment_out',
            'qty' => 8,
        ])->assertRedirect();

        expect($this->product->fresh()->current_stock)->toEqual(12);
    });

    // ── VALIDATION ─────────────────────────────────────────────────

    it('rejects an adjustment_out exceeding current stock', function () {
        StockMovement::factory()->create([
            'product_id' => $this->product->id,
            'branch_id' => $this->branch->id,
            'type' => 'opening_stock',
            'qty' => 5,
        ]);

        $this->post(route('inventory.stock-movements.store'), [
            'product_id' => $this->product->id,
            'type' => 'adjustment_out',
            'qty' => 1000,
        ])->assertSessionHasErrors(['qty']);

        expect(StockMovement::where('product_id', $this->product->id)->where('type', 'adjustment_out')->count())->toBe(0);
    });

    it('rejects a system-only movement type', function () {
        $this->post(route('inventory.stock-movements.store'), [
            'product_id' => $this->product->id,
            'type' => 'sale_out',
            'qty' => 1,
        ])->assertSessionHasErrors(['type']);
    });

    it('requires product, type and qty', function () {
        $this->post(route('inventory.stock-movements.store'), [])
            ->assertSessionHasErrors(['product_id', 'type', 'qty']);
    });

    // ── LEDGER VIEW ────────────────────────────────────────────────

    it('shows the ledger to branch-admin', function () {
        $this->get(route('inventory.stock-movements.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('inventory/stock-movements/index'));
    });

    it('filters the ledger by product and type', function () {
        $other = Product::factory()->create([
            'branch_id' => $this->branch->id,
            'category_id' => $this->category->id,
            'unit_id' => $this->unit->id,
        ]);

        StockMovement::factory()->create([
            'product_id' => $this->product->id,
            'branch_id' => $this->branch->id,
            'type' => 'opening_stock',
            'qty' => 10,
        ]);
        StockMovement::factory()->create([
            'product_id' => $other->id,
            'branch_id' => $this->branch->id,
            'type' => 'adjustment_in',
            'qty' => 3,
        ]);

        $this->get(route('inventory.stock-movements.index', ['product_id' => $this->product->id]))
            ->assertInertia(fn ($page) => $page->has('items.data', 1));

        $this->get(route('inventory.stock-movements.index', ['type' => 'adjustment_in']))
            ->assertInertia(fn ($page) => $page->has('items.data', 1));
    });

    // ── AUTHORIZATION ──────────────────────────────────────────────

    it('lets accountant view the ledger but not record movements', function () {
        $accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $accountant->addRole(Roles::ACCOUNTANT->value);
        $this->actingAs($accountant);

        $this->get(route('inventory.stock-movements.index'))->assertOk();

        $this->post(route('inventory.stock-movements.store'), [
            'product_id' => $this->product->id,
            'type' => 'adjustment_in',
            'qty' => 1,
        ])->assertForbidden();
    });

    it('prevents employee from viewing or recording', function () {
        $employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $employee->addRole(Roles::EMPLOYEE->value);
        $this->actingAs($employee);

        $this->get(route('inventory.stock-movements.index'))->assertForbidden();

        $this->post(route('inventory.stock-movements.store'), [
            'product_id' => $this->product->id,
            'type' => 'adjustment_in',
            'qty' => 1,
        ])->assertForbidden();
    });

    it('reduces the damaged figure back into the stock, or the figure alone (task 306)', function () {
        $this->withoutVite();
        $post = fn (array $data) => $this->post(route('inventory.stock-movements.store'), ['product_id' => $this->product->id, ...$data]);
        $post(['type' => 'opening_stock', 'qty' => 100]);
        $post(['type' => 'damage_out', 'qty' => 10]);
        $state = fn () => [$this->product->fresh()->current_stock, $this->product->damagedQty()];
        expect($state())->toBe([90.0, 10.0]);

        $post(['type' => 'damage_return', 'qty' => 11])->assertSessionHasErrors('qty');
        $post(['type' => 'damage_return', 'qty' => 4])->assertSessionHasNoErrors();
        expect($state())->toBe([94.0, 6.0]);

        $damagedRows = fn () => $this->get(route('inventory.products.index', ['stock' => 'damaged']))->inertiaProps('items.data');
        expect($damagedRows())->toHaveCount(1);
        $post(['type' => 'damage_return', 'qty' => 6, 'keep_stock' => true])->assertSessionHasNoErrors();
        expect($state())->toBe([94.0, 0.0])->and($damagedRows())->toBeEmpty();
    });

    it('shows each movement with the balance before and after it and its document, unaffected by the type filter (task 271)', function () {
        $this->withoutVite();
        $action = app(RecordStockMovementAction::class);
        $po = PurchaseOrder::factory()->create(['branch_id' => $this->branch->id]);

        $action->handle($this->product, StockMovementTypeEnum::OPENING_STOCK, 100);
        $action->handle($this->product, StockMovementTypeEnum::PURCHASE_IN, 20, ['reference_type' => PurchaseOrder::class, 'reference_id' => $po->id]);
        $action->handle($this->product, StockMovementTypeEnum::DAMAGE_OUT, 5);
        $other = Product::factory()->create(['branch_id' => $this->branch->id, 'category_id' => $this->category->id, 'unit_id' => $this->unit->id, 'current_stock' => 0]);
        $action->handle($other, StockMovementTypeEnum::OPENING_STOCK, 7); // Another product does not enter the first one's balance

        $this->get(route('inventory.stock-movements.index', ['product_id' => $this->product->id]))
            ->assertInertia(fn ($page) => $page->count('items.data', 3)
                ->where('items.data.0.typeLabel', 'تالف / هدر')
                ->where('items.data.0.balanceAfter', 115)
                ->where('items.data.1.balanceAfter', 120)
                ->where('items.data.1.document', ['label' => $po->po_number, 'url' => route('inventory.purchase-orders.show', $po)])
                ->where('items.data.2.document', null));

        $this->get(route('inventory.stock-movements.index', ['type' => 'purchase_in']))
            ->assertInertia(fn ($page) => $page->count('items.data', 1)->where('items.data.0.balanceAfter', 120));
    });
});
