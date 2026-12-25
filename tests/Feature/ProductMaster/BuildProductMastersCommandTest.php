<?php

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductMaster;
use Illuminate\Support\Facades\DB;

/**
 * "Pre-card" rows: written directly without a card, as they are in the production database before
 * the command.
 */
function legacyProduct(Branch $branch, string $sku, string $name): Product
{
    $template = Product::factory()->make(['branch_id' => $branch->id]);
    $id = DB::table('products')->insertGetId([
        ...collect($template->getAttributes())->except(['current_stock'])->all(),
        'sku' => $sku,
        'name' => $name,
        'pricing_type' => 'unit',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return Product::find($id);
}

beforeEach(function () {
    $this->a = Branch::factory()->create();
    $this->b = Branch::factory()->create();
    $this->c = Branch::factory()->create();
});

it('groups branch copies by SKU then by normalised name, and reports only without --force', function () {
    $paper = legacyProduct($this->a, 'PAPER', 'ورق A4');
    legacyProduct($this->b, 'PAPER', 'ورق A4 أبيض');          // The same SKU
    legacyProduct($this->c, 'SKU-3-0000009', 'ورق  a4');       // The same name after normalization
    legacyProduct($this->a, 'CUP', 'كوب');

    $this->artisan('inventory:build-masters')->assertSuccessful();
    expect(ProductMaster::count())->toBe(0);

    $this->artisan('inventory:build-masters --force')->assertSuccessful();

    expect(ProductMaster::count())->toBe(2)
        ->and(Product::whereNull('product_master_id')->count())->toBe(0);

    $master = $paper->fresh()->master;
    expect($master->products()->count())->toBe(3)
        ->and($master->products()->pluck('sku')->unique()->all())->toBe(['PAPER'])
        ->and($master->products()->pluck('name')->unique()->all())->toBe(['ورق A4']);
});

it('keeps two same-name copies of one branch apart', function () {
    legacyProduct($this->a, 'R1', 'رول أب');
    legacyProduct($this->a, 'R2', 'رول أب');
    legacyProduct($this->b, 'R1', 'رول أب');

    $this->artisan('inventory:build-masters --force')->assertSuccessful();

    expect(ProductMaster::orderBy('sku')->pluck('sku')->all())->toBe(['R1', 'R2'])
        ->and(ProductMaster::where('sku', 'R1')->sole()->products()->count())->toBe(2);
});
