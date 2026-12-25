<?php

use App\Enums\Roles;
use App\Enums\StockMovementTypeEnum;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductInvoice;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\StockReconciliation;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** A branch product with a decimal opening balance, by the piece or by the square meter. */
function sqmTestProduct(float $openingStock, array $attrs = []): Product
{
    $product = Product::factory()->create(array_merge([
        'branch_id' => test()->branch->id,
        'category_id' => test()->category->id,
        'unit_id' => test()->unit->id,
        'cost_price' => 6.00,
        'selling_price' => 10.00,
        'min_stock_level' => 0,
        'current_stock' => 0,
        'pricing_type' => 'unit',
    ], $attrs));

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'branch_id' => test()->branch->id,
        'type' => StockMovementTypeEnum::OPENING_STOCK,
        'qty' => $openingStock,
        'created_by' => test()->accountant->id,
    ]);

    return $product->refresh();
}

describe('Products priced by the square metre (تاسك 51)', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);

        $this->accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->accountant->addRole(Roles::ACCOUNTANT->value);

        // Stock (manual movements, the count, product definitions, refunding an approved invoice)
        // is the branch manager's permission; and the POS is the accountant's.
        $this->branchAdmin = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch->update(['owner_id' => $this->branchAdmin->id]);

        $this->actingAs($this->accountant);

        $this->category = ProductCategory::factory()->create();
        $this->unit = ProductUnit::factory()->create();
    });

    // ---- Stock became decimal ------------------------------------------------

    it('keeps a fractional quantity through the whole ledger', function () {
        $product = sqmTestProduct(10.5);

        expect($product->current_stock)->toEqual(10.5);

        StockMovement::factory()->create([
            'product_id' => $product->id,
            'branch_id' => $this->branch->id,
            'type' => StockMovementTypeEnum::SALE_OUT,
            'qty' => -0.25,
            'created_by' => $this->accountant->id,
        ]);

        expect($product->refresh()->current_stock)->toEqual(10.25);
    });

    it('accepts a fractional manual adjustment from the stock screen', function () {
        $product = sqmTestProduct(10);

        $this->actingAs($this->branchAdmin)
            ->post(route('inventory.stock-movements.store'), [
                'product_id' => $product->id,
                'type' => StockMovementTypeEnum::ADJUSTMENT_OUT->value,
                'qty' => 0.75,
            ])->assertRedirect();

        expect($product->refresh()->current_stock)->toEqual(9.25);
    });

    // ---- Selling by the square meter ----------------------------------------------

    it('derives a sqm line quantity from its dimensions and piece count', function () {
        // 120×80 cm = 0.96 m² per piece × two pieces = 1.92 m², and the meter price is 50
        $product = sqmTestProduct(20, ['pricing_type' => 'sqm', 'selling_price' => 50]);

        $this->post(route('pos.product.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'paid',
            'lines' => [[
                'product_id' => $product->id,
                'qty' => 1.92,
                'width_cm' => 120,
                'height_cm' => 80,
                'pieces' => 2,
                'unit_price' => 50,
                'discount_pct' => 0,
            ]],
        ])->assertRedirect();

        $line = ProductInvoice::firstOrFail()->lines()->firstOrFail();

        expect($line->qty)->toEqual(1.92)
            ->and((float) $line->width_cm)->toEqual(120.0)
            ->and((float) $line->height_cm)->toEqual(80.0)
            ->and($line->pieces)->toBe(2)
            // 1.92 m² × 50 = 96
            ->and((float) $line->subtotal)->toEqual(96.00);
    });

    it('deducts the sold area from stock, not the piece count', function () {
        $product = sqmTestProduct(20, ['pricing_type' => 'sqm', 'selling_price' => 50]);

        $this->post(route('pos.product.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'paid',
            'lines' => [[
                'product_id' => $product->id,
                'qty' => 0.5,
                'width_cm' => 100,
                'height_cm' => 50,
                'pieces' => 1,
                'unit_price' => 50,
                'discount_pct' => 0,
            ]],
        ])->assertRedirect();

        expect($product->refresh()->current_stock)->toEqual(19.5);

        $movement = StockMovement::where('type', StockMovementTypeEnum::SALE_OUT)->firstOrFail();

        expect((float) $movement->qty)->toEqual(-0.5);
    });

    it('recomputes the sqm quantity server-side and ignores a tampered one', function () {
        $product = sqmTestProduct(20, ['pricing_type' => 'sqm', 'selling_price' => 50]);

        $this->post(route('pos.product.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'paid',
            'lines' => [[
                'product_id' => $product->id,
                // A made-up quantity far smaller than the real area
                'qty' => 0.01,
                'width_cm' => 100,
                'height_cm' => 100,
                'pieces' => 3,
                'unit_price' => 50,
                'discount_pct' => 0,
            ]],
        ])->assertRedirect();

        // 1 m² × 3 = 3 m² — what counts is the server's derivation
        expect(ProductInvoice::firstOrFail()->lines()->firstOrFail()->qty)->toEqual(3.0)
            ->and($product->refresh()->current_stock)->toEqual(17.0);
    });

    it('refuses a sqm product sold without its dimensions', function () {
        $product = sqmTestProduct(20, ['pricing_type' => 'sqm', 'selling_price' => 50]);

        $this->post(route('pos.product.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'paid',
            'lines' => [[
                'product_id' => $product->id,
                'qty' => 1,
                'unit_price' => 50,
                'discount_pct' => 0,
            ]],
        ])->assertSessionHasErrors('lines');

        expect(ProductInvoice::count())->toBe(0)
            ->and($product->refresh()->current_stock)->toEqual(20.0);
    });

    it('refuses a sqm sale whose area exceeds the stock on hand', function () {
        $product = sqmTestProduct(1, ['pricing_type' => 'sqm', 'selling_price' => 50]);

        $this->post(route('pos.product.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'paid',
            'lines' => [[
                'product_id' => $product->id,
                'qty' => 2,
                'width_cm' => 200,
                'height_cm' => 100,
                'pieces' => 1,
                'unit_price' => 50,
                'discount_pct' => 0,
            ]],
        ])->assertSessionHasErrors('lines');

        expect(ProductInvoice::count())->toBe(0)
            ->and($product->refresh()->current_stock)->toEqual(1.0);
    });

    // ---- A piece product did not change --------------------------------------------

    it('leaves a piece-priced product on whole quantities and ignores stray dimensions', function () {
        $product = sqmTestProduct(20, ['selling_price' => 10]);

        $this->post(route('pos.product.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'paid',
            'lines' => [[
                'product_id' => $product->id,
                'qty' => 3,
                // A size that is meaningless for a piece product — it is ignored and not stored
                'width_cm' => 100,
                'height_cm' => 100,
                'unit_price' => 10,
                'discount_pct' => 0,
            ]],
        ])->assertRedirect();

        $line = ProductInvoice::firstOrFail()->lines()->firstOrFail();

        expect($line->qty)->toEqual(3.0)
            ->and($line->width_cm)->toBeNull()
            ->and($line->height_cm)->toBeNull()
            ->and($line->pieces)->toBeNull()
            ->and($product->refresh()->current_stock)->toEqual(17.0);
    });

    // ---- The refund gives back the same area ---------------------------------------

    it('returns the sold area to stock on a refund', function () {
        $product = sqmTestProduct(20, ['pricing_type' => 'sqm', 'selling_price' => 50]);

        $this->post(route('pos.product.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'paid',
            'lines' => [[
                'product_id' => $product->id,
                'qty' => 1.5,
                'width_cm' => 150,
                'height_cm' => 100,
                'pieces' => 1,
                'unit_price' => 50,
                'discount_pct' => 0,
            ]],
        ])->assertRedirect();

        $invoice = ProductInvoice::firstOrFail();

        expect($product->refresh()->current_stock)->toEqual(18.5);

        // The accountant is barred from refunding an approved invoice (Task 40) — the manager is
        // who refunds it.
        $this->actingAs($this->branchAdmin)
            ->post(route('refunds.store'), [
                'source_type' => 'product',
                'invoice_id' => $invoice->id,
                'payment_method_id' => $invoice->payment_method_id ?? paymentMethodId($invoice->branch_id),
                'amount' => (float) $invoice->total_amount,
                'reason' => 'العميل ألغى الطلب',
                'reverse_stock' => true,
            ])->assertRedirect();

        expect($product->refresh()->current_stock)->toEqual(20.0);
    });

    // ---- The count balances decimals ------------------------------------------------

    it('reconciles a fractional variance', function () {
        $product = sqmTestProduct(10, ['pricing_type' => 'sqm']);

        $this->actingAs($this->branchAdmin);

        $this->post(route('inventory.stock-reconciliations.store'))->assertRedirect();

        $reconciliation = StockReconciliation::latest('id')->firstOrFail();
        $line = $reconciliation->lines()->where('product_id', $product->id)->firstOrFail();

        $this->put(route('inventory.stock-reconciliations.counts', $reconciliation), [
            'counts' => [['line_id' => $line->id, 'physical_qty' => 9.25]],
        ])->assertRedirect();

        expect($line->refresh()->variance)->toEqual(-0.75);

        $this->post(route('inventory.stock-reconciliations.complete', $reconciliation))->assertRedirect();

        expect($product->refresh()->current_stock)->toEqual(9.25);
    });

    // ---- The product definition ------------------------------------------------------

    it('stores the sqm flag and a fractional minimum stock level', function () {
        $this->actingAs($this->branchAdmin)->post(route('inventory.products.store'), [
            'name' => 'فينيل لاصق',
            'category_id' => $this->category->id,
            'unit_id' => $this->unit->id,
            'pricing_type' => 'sqm',
            'cost_price' => 20,
            'selling_price' => 35,
            'min_stock_level' => 2.5,
        ])->assertRedirect();

        $product = Product::where('name', 'فينيل لاصق')->firstOrFail();

        expect($product->is_sqm)->toBeTrue()
            ->and($product->min_stock_level)->toEqual(2.5);
    });
});
