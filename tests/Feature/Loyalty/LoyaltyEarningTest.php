<?php

use App\Enums\CustomerTierEnum;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\LoyaltyConfig;
use App\Models\LoyaltyTransaction;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductInvoice;
use App\Models\ProductUnit;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\post;

uses(RefreshDatabase::class);

/**
 * Drives loyalty earning through the real product POS endpoint so the wiring inside
 * CreateProductInvoiceAction is exercised end-to-end. Default payload: 3 × 10 = 30 total including
 * VAT, and net of VAT 30 ÷ 1.15 = 26.09 — which is the basis of the points and cumulative spend.
 */
function loyaltyPayload(array $overrides = []): array
{
    return array_merge([
        'payment_method_id' => paymentMethodId(),
        'status' => 'paid',
        'lines' => [
            ['product_id' => test()->product->id, 'qty' => 3, 'unit_price' => 10, 'discount_pct' => 0],
        ],
    ], $overrides);
}

function makeIndividual(array $attrs = []): Customer
{
    return Customer::factory()->create(array_merge([
        'branch_id' => test()->branch->id,
        'customer_type' => 'individual',
        'agent_id' => null,
        'points_balance' => 0,
        'cumulative_spend' => 0,
        'tier' => CustomerTierEnum::None,
    ], $attrs));
}

describe('Loyalty earning', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);

        $this->accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->accountant->addRole(Roles::ACCOUNTANT->value);
        $this->actingAs($this->accountant);

        $this->product = Product::factory()->create([
            'branch_id' => $this->branch->id,
            'category_id' => ProductCategory::factory()->create()->id,
            'unit_id' => ProductUnit::factory()->create()->id,
            'selling_price' => 10.00,
            'cost_price' => 6.00,
            'current_stock' => 0,
        ]);

        StockMovement::factory()->create([
            'product_id' => $this->product->id,
            'branch_id' => $this->branch->id,
            'type' => 'opening_stock',
            'qty' => 100,
            'created_by' => $this->accountant->id,
        ]);
    });

    it('credits FLOOR(net × earning_rate) points to an individual on a paid invoice', function () {
        LoyaltyConfig::factory()->create(['branch_id' => $this->branch->id, 'earning_rate' => 0.5]);
        $customer = makeIndividual();

        post(route('pos.product.store'), loyaltyPayload(['customer_id' => $customer->id]));

        // Points from the net: 26.09 × 0.5 = 13.045 → FLOOR = 13. And cumulative spend from the
        // total including VAT: 30.00.
        expect(account($customer)->points_balance)->toBe(13)
            ->and((float) account($customer)->cumulative_spend)->toBe(30.00);

        $invoice = ProductInvoice::firstOrFail();
        $this->assertDatabaseHas('loyalty_transactions', [
            'customer_id' => $customer->id,
            'invoice_id' => $invoice->id,
            'invoice_type' => ProductInvoice::class,
            'type' => 'earn',
            'points' => 13,
            'balance_after' => 13,
        ]);
    });

    // The two measures differ on purpose: points from the net, and the spend the tier thresholds
    // are measured by from the total as the customer pays it on the invoice.
    it('earns points net of VAT but accrues spend gross of it', function () {
        LoyaltyConfig::factory()->create(['branch_id' => $this->branch->id, 'earning_rate' => 1]);
        $customer = makeIndividual();

        // 10 × 11.50 = 115 including VAT, and its net is exactly 100
        post(route('pos.product.store'), loyaltyPayload([
            'customer_id' => $customer->id,
            'lines' => [['product_id' => $this->product->id, 'qty' => 10, 'unit_price' => 11.5, 'discount_pct' => 0]],
        ]));

        $invoice = ProductInvoice::firstOrFail();

        expect((float) $invoice->total_amount)->toBe(115.00)
            ->and((float) $invoice->vat_amount)->toBe(15.00)
            ->and(account($customer)->points_balance)->toBe(100)
            ->and((float) account($customer)->cumulative_spend)->toBe(115.00);
    });

    it('accumulates points and balance_after across invoices', function () {
        LoyaltyConfig::factory()->create(['branch_id' => $this->branch->id, 'earning_rate' => 1]);
        $customer = makeIndividual(['points_balance' => 100, 'cumulative_spend' => 100]);

        post(route('pos.product.store'), loyaltyPayload(['customer_id' => $customer->id]));

        // 100 + FLOOR(26.09) = 126
        expect(account($customer)->points_balance)->toBe(126);
        $this->assertDatabaseHas('loyalty_transactions', [
            'customer_id' => $customer->id,
            'points' => 26,
            'balance_after' => 126,
        ]);
    });

    it('promotes the tier once cumulative spend crosses a threshold', function () {
        LoyaltyConfig::factory()->create([
            'branch_id' => $this->branch->id,
            'earning_rate' => 1,
            'bronze_threshold' => 26,
            'silver_threshold' => 2000,
            'gold_threshold' => 5000,
        ]);
        $customer = makeIndividual();

        post(route('pos.product.store'), loyaltyPayload(['customer_id' => $customer->id]));

        // cumulative 26.09 ≥ bronze_threshold 26 → bronze
        expect(account($customer)->tier)->toBe(CustomerTierEnum::Bronze);
    });

    // The tier is derived from cumulative spend on every earning, so a manual downgrade that leaves
    // the spend above the threshold is overturned on the first invoice — which is why the downgrade
    // accepts a correction of the spend with it.
    it('re-promotes after a manual downgrade that left the spend untouched', function () {
        LoyaltyConfig::factory()->create([
            'branch_id' => $this->branch->id,
            'earning_rate' => 1,
            'bronze_threshold' => 26,
            'silver_threshold' => 2000,
        ]);
        $customer = makeIndividual(['tier' => CustomerTierEnum::None, 'cumulative_spend' => 2000]);

        post(route('pos.product.store'), loyaltyPayload(['customer_id' => $customer->id]));

        expect(account($customer)->tier)->toBe(CustomerTierEnum::Silver);
    });

    it('keeps a manual downgrade that corrected the spend as well', function () {
        LoyaltyConfig::factory()->create([
            'branch_id' => $this->branch->id,
            'earning_rate' => 1,
            'bronze_threshold' => 500,
            'silver_threshold' => 2000,
        ]);
        $customer = makeIndividual(['tier' => CustomerTierEnum::None, 'cumulative_spend' => 0]);

        post(route('pos.product.store'), loyaltyPayload(['customer_id' => $customer->id]));

        expect(account($customer)->tier)->toBe(CustomerTierEnum::None);
    });

    // The old rule was "the tier never downgrades", so customers stayed stuck in a tier their spend
    // does not reach. Today the tier follows the spend in both directions.
    it('drops a tier the spend no longer supports', function () {
        LoyaltyConfig::factory()->create([
            'branch_id' => $this->branch->id,
            'earning_rate' => 1,
            'bronze_threshold' => 20,
            'silver_threshold' => 2000,
            'gold_threshold' => 5000,
        ]);
        // A gold customer without spend: a small invoice brings them down to what their spend
        // actually reaches.
        $customer = makeIndividual(['tier' => CustomerTierEnum::Gold, 'cumulative_spend' => 0]);

        post(route('pos.product.store'), loyaltyPayload(['customer_id' => $customer->id]));

        // 30.00 minus the gold tier's 8% discount = 27.60 including VAT: it reaches the bronze
        // threshold (20) and not the silver one, so they go down from gold to bronze.
        expect(account($customer)->tier)->toBe(CustomerTierEnum::Bronze)
            ->and((float) account($customer)->cumulative_spend)->toBe(27.60);
    });

    // Reaching the threshold is enough, exceeding it is not required.
    it('grants the tier when the spend exactly meets the threshold', function () {
        LoyaltyConfig::factory()->create([
            'branch_id' => $this->branch->id,
            'earning_rate' => 1,
            'bronze_threshold' => 30,
        ]);
        $customer = makeIndividual(['tier' => CustomerTierEnum::None, 'cumulative_spend' => 0]);

        post(route('pos.product.store'), loyaltyPayload(['customer_id' => $customer->id]));

        expect(account($customer)->tier)->toBe(CustomerTierEnum::Bronze);
    });

    it('earns no points for a corporate customer', function () {
        LoyaltyConfig::factory()->create(['branch_id' => $this->branch->id]);
        $customer = makeIndividual(['customer_type' => 'corporate', 'company_name' => 'شركة']);

        post(route('pos.product.store'), loyaltyPayload(['customer_id' => $customer->id]));

        expect(account($customer)->points_balance)->toBe(0);
        expect(LoyaltyTransaction::count())->toBe(0);
    });

    it('earns no points for an agent-linked customer', function () {
        LoyaltyConfig::factory()->create(['branch_id' => $this->branch->id]);
        $agentUser = User::factory()->create(['branch_id' => $this->branch->id]);
        $customer = makeIndividual(['agent_id' => $agentUser->id]);

        post(route('pos.product.store'), loyaltyPayload(['customer_id' => $customer->id]));

        expect(account($customer)->points_balance)->toBe(0);
        expect(LoyaltyTransaction::count())->toBe(0);
    });

    it('earns no points on a due invoice', function () {
        LoyaltyConfig::factory()->create(['branch_id' => $this->branch->id]);
        $customer = makeIndividual();

        post(route('pos.product.store'), loyaltyPayload(['customer_id' => $customer->id, 'status' => 'due']));

        expect(account($customer)->points_balance)->toBe(0);
        expect(LoyaltyTransaction::count())->toBe(0);
    });

    it('earns no points when the loyalty program is inactive', function () {
        LoyaltyConfig::factory()->inactive()->create(['branch_id' => $this->branch->id]);
        $customer = makeIndividual();

        post(route('pos.product.store'), loyaltyPayload(['customer_id' => $customer->id]));

        expect(account($customer)->points_balance)->toBe(0);
        expect(LoyaltyTransaction::count())->toBe(0);
    });

    it('earns nothing for a cash sale with no customer', function () {
        LoyaltyConfig::factory()->create(['branch_id' => $this->branch->id]);

        post(route('pos.product.store'), loyaltyPayload());

        expect(LoyaltyTransaction::count())->toBe(0);
    });
});
