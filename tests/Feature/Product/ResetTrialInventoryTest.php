<?php

use App\Enums\Roles;
use App\Enums\StockMovementTypeEnum;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\User;
use App\Notifications\LowStockNotification;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

/**
 * Question 3: the current stock is a trial one — it is zeroed and nothing is deleted from its
 * ledger.
 */
describe('inventory:reset-trial', function () {
    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->branch = Branch::factory()->create();
        $this->superAdmin = User::factory()->create();
        $this->superAdmin->addRole(Roles::SUPER_ADMIN->value);
    });

    $product = function (float $stock, array $attrs = []): Product {
        $product = Product::factory()->create([
            'branch_id' => test()->branch->id,
            'category_id' => ProductCategory::factory(),
            'unit_id' => ProductUnit::factory(),
            'current_stock' => 0,
            'min_stock_level' => 5,
            ...$attrs,
        ]);

        StockMovement::factory()->create([
            'product_id' => $product->id,
            'branch_id' => test()->branch->id,
            'type' => StockMovementTypeEnum::OPENING_STOCK,
            'qty' => $stock,
            'created_by' => test()->superAdmin->id,
        ]);

        return $product->refresh();
    };

    it('only reports without --force', function () use ($product) {
        $p = $product(10);

        $this->artisan('inventory:reset-trial')->assertSuccessful();

        expect($p->refresh()->current_stock)->toEqual(10)
            ->and(StockMovement::count())->toBe(1);
    });

    it('zeroes every balance with adjustment rows and soft-deletes only unused products', function () use ($product) {
        Notification::fake();

        $unused = $product(10);
        $sold = $product(8);
        $negative = $product(-2.5);
        StockMovement::factory()->create([
            'product_id' => $sold->id,
            'branch_id' => $this->branch->id,
            'type' => StockMovementTypeEnum::SALE_OUT,
            'qty' => -1,
            'created_by' => $this->superAdmin->id,
        ]);
        $ledgerBefore = StockMovement::count();

        $this->artisan('inventory:reset-trial', ['--force' => true])->assertSuccessful();

        expect($sold->refresh()->current_stock)->toEqual(0)
            ->and($sold->trashed())->toBeFalse()
            ->and(Product::withTrashed()->find($unused->id)->current_stock)->toEqual(0)
            ->and(Product::find($unused->id))->toBeNull()
            ->and(Product::withTrashed()->find($negative->id)->current_stock)->toEqual(0)
            // No deletion from the ledger: three adjustments are added on top of what was there.
            ->and(StockMovement::count())->toBe($ledgerBefore + 3)
            ->and(StockMovement::where('notes', 'تصفير مخزون تجريبي')->where('created_by', $this->superAdmin->id)->count())->toBe(3);

        Notification::assertNothingSentTo(User::all(), LowStockNotification::class);
    });

    it('limits the reset to the chosen branch', function () use ($product) {
        $mine = $product(4);
        $otherBranch = Branch::factory()->create();
        $theirs = $product(6, ['branch_id' => $otherBranch->id]);

        $this->artisan('inventory:reset-trial', ['--force' => true, '--branch' => [$this->branch->id]])->assertSuccessful();

        expect(Product::withTrashed()->find($mine->id)->current_stock)->toEqual(0)
            ->and($theirs->refresh()->current_stock)->toEqual(6);
    });
});
