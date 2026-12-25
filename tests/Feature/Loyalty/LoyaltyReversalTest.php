<?php

use App\Enums\CustomerTierEnum;
use App\Enums\Roles;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\Customer;
use App\Models\LoyaltyConfig;
use App\Models\LoyaltyTransaction;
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

/**
 * Covers undoing the loyalty effect: withholding points from intermediaries' invoices, and
 * reversing the points and cumulative spend when part or all of the invoice is refunded.
 *
 * The default invoice: 10 × 11.50 = 115 including VAT, and its net is exactly 100 — with an earning
 * rate of 1 that equals 100 points, so the refund percentages read directly as points.
 */
function reversalProductPayload(array $overrides = []): array
{
    return array_merge([
        'payment_method_id' => paymentMethodId(),
        'status' => 'paid',
        'lines' => [
            ['product_id' => test()->product->id, 'qty' => 10, 'unit_price' => 11.5, 'discount_pct' => 0],
        ],
    ], $overrides);
}

function reversalCustomer(array $attrs = []): Customer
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

/**
 * Records a refund on the invoice as the branch manager — the accountant is barred from refunding
 * an approved invoice.
 */
function refundInvoice(ProductInvoice|ServiceInvoice $invoice, float $amount): void
{
    test()->actingAs(test()->branchAdmin)
        ->post(route('refunds.store'), [
            'source_type' => $invoice instanceof ProductInvoice ? 'product' : 'service',
            'invoice_id' => $invoice->id,
            'payment_method_id' => $invoice->payment_method_id ?? paymentMethodId($invoice->branch_id),
            'amount' => $amount,
            'reason' => 'اختبار',
        ])->assertRedirect();
}

/**
 * A due service invoice the employee creates and the branch manager then approves, so its points
 * are counted.
 */
function serviceInvoiceFor(?int $customerId, array $overrides = []): ServiceInvoice
{
    test()->actingAs(test()->employee)
        ->post(route('pos.service.store'), array_merge([
            'status' => 'due',
            'payment_method_id' => paymentMethodId(),
            'customer_id' => $customerId,
            'lines' => [
                ['branch_service_id' => test()->service->id, 'qty' => 10, 'unit_price' => 11.5, 'discount_pct' => 0],
            ],
        ], $overrides))->assertRedirect();

    return ServiceInvoice::latest('id')->firstOrFail();
}

function approveServiceInvoice(ServiceInvoice $invoice): void
{
    test()->actingAs(test()->branchAdmin)
        ->patch(route('invoices.service.pay', payable($invoice)))
        ->assertRedirect();
}

describe('Loyalty reversal', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);
        LoyaltyConfig::factory()->create(['branch_id' => $this->branch->id, 'earning_rate' => 1]);

        $this->accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->accountant->addRole(Roles::ACCOUNTANT->value);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);

        // The branch manager is linked through branches.owner_id, not through users.branch_id.
        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch->update(['owner_id' => $this->branchAdmin->id]);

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
            'qty' => 500,
            'created_by' => $this->accountant->id,
        ]);

        $template = ServiceTemplate::factory()->create();
        BranchService::create([
            'branch_id' => $this->branch->id,
            'service_template_id' => $template->id,
            'base_commission_pct' => 10,
            'max_discount_pct' => 20,
            'is_active' => true,
        ]);
        $this->service = BranchService::where('branch_id', $this->branch->id)
            ->where('service_template_id', $template->id)
            ->firstOrFail();

        UserService::create([
            'user_id' => $this->employee->id,
            'branch_service_id' => $this->service->id,
            'commission_override_pct' => 10,
        ]);

        $this->actingAs($this->accountant);
    });

    describe('agent invoices earn no points', function () {
        // The agent_id column was dropped from service_invoices in favour of the
        // service_invoice_agent table, so reading it always returned null and the guard failed
        // silently.
        it('does not credit points on a service invoice that carries an agent', function () {
            $customer = reversalCustomer();
            $agent = Agent::factory()->create(['branch_id' => $this->branch->id]);
            setAgentBranchTerms($agent, $this->branch->id, ['discount_mode' => 'rebate', 'rate' => 10]);

            approveServiceInvoice(serviceInvoiceFor($customer->id, ['agent_ids' => [$agent->id]]));

            expect(account($customer)->points_balance)->toBe(0)
                ->and((float) account($customer)->cumulative_spend)->toBe(0.00);

            $this->assertDatabaseCount('loyalty_transactions', 0);
        });

        it('does not credit points on a product invoice that carries an agent', function () {
            $customer = reversalCustomer();
            $agent = Agent::factory()->create(['branch_id' => $this->branch->id]);
            setAgentBranchTerms($agent, $this->branch->id, ['discount_mode' => 'rebate', 'rate' => 10]);

            $this->post(route('pos.product.store'), reversalProductPayload([
                'customer_id' => $customer->id,
                'agent_id' => $agent->id,
            ]));

            expect(account($customer)->points_balance)->toBe(0);
            $this->assertDatabaseCount('loyalty_transactions', 0);
        });

        it('still credits points on a service invoice with no agent', function () {
            $customer = reversalCustomer();

            approveServiceInvoice(serviceInvoiceFor($customer->id));

            // Points from the net (100), and spend from the total including VAT (115).
            expect(account($customer)->points_balance)->toBe(100)
                ->and((float) account($customer)->cumulative_spend)->toBe(115.00);
        });
    });

    describe('refunds unwind the loyalty effect', function () {
        it('claws back every earned point and rolls back the spend on a full refund', function () {
            $customer = reversalCustomer();
            $this->post(route('pos.product.store'), reversalProductPayload(['customer_id' => $customer->id]));
            $invoice = ProductInvoice::firstOrFail();

            expect(account($customer)->points_balance)->toBe(100);

            refundInvoice($invoice, 115.00);

            expect(account($customer)->points_balance)->toBe(0)
                ->and((float) account($customer)->cumulative_spend)->toBe(0.00);

            $this->assertDatabaseHas('loyalty_transactions', [
                'customer_id' => $customer->id,
                'invoice_id' => $invoice->id,
                'invoice_type' => ProductInvoice::class,
                'type' => 'manual_adjust',
                'points' => -100,
                'balance_after' => 0,
            ]);
        });

        it('claws back only the refunded fraction on a partial refund', function () {
            $customer = reversalCustomer();
            $this->post(route('pos.product.store'), reversalProductPayload(['customer_id' => $customer->id]));
            $invoice = ProductInvoice::firstOrFail();

            refundInvoice($invoice, 46.00);

            // 46 out of 115 = 40%, so 40% of 100 points is withdrawn. The refunded amount is
            // deducted from the spend as is, including VAT: 115 − 46 = 69.
            expect(account($customer)->points_balance)->toBe(60)
                ->and((float) account($customer)->cumulative_spend)->toBe(69.00);
        });

        it('reaches exactly the full clawback across successive partial refunds', function () {
            $customer = reversalCustomer();
            $this->post(route('pos.product.store'), reversalProductPayload(['customer_id' => $customer->id]));
            $invoice = ProductInvoice::firstOrFail();

            refundInvoice($invoice, 38.33);
            expect(account($customer)->points_balance)->toBe(67); // FLOOR(100 × 0.3333) = 33

            refundInvoice($invoice, 38.33);
            expect(account($customer)->points_balance)->toBe(34); // FLOOR(100 × 0.6666) = 66

            refundInvoice($invoice, 38.34);

            // No double withdrawal: the total ends at exactly 100 points, no more
            expect(account($customer)->points_balance)->toBe(0)
                ->and((float) account($customer)->cumulative_spend)->toBe(0.00)
                ->and((int) LoyaltyTransaction::where('type', 'manual_adjust')->sum('points'))->toBe(-100);
        });

        it('claws back points earned on a service invoice too', function () {
            $customer = reversalCustomer();
            $invoice = serviceInvoiceFor($customer->id);
            approveServiceInvoice($invoice);

            expect(account($customer)->points_balance)->toBe(100);

            refundInvoice($invoice, 115.00);

            expect(account($customer)->points_balance)->toBe(0)
                ->and((float) account($customer)->cumulative_spend)->toBe(0.00);
        });

        it('returns the points the customer redeemed on the refunded invoice', function () {
            // 500 points ÷ 100 = a 5 SAR discount, so the total is 110 and its net 95.65 → 95
            // points
            $customer = reversalCustomer(['points_balance' => 500]);

            $this->post(route('pos.product.store'), reversalProductPayload([
                'customer_id' => $customer->id,
                'redeem_points' => 500,
            ]));

            $invoice = ProductInvoice::firstOrFail();
            expect((float) $invoice->total_amount)->toBe(110.00)
                ->and(account($customer)->points_balance)->toBe(95);

            refundInvoice($invoice, 110.00);

            // The 95 earned are withdrawn and the 500 redeemed are given back
            expect(account($customer)->points_balance)->toBe(500);

            $this->assertDatabaseHas('loyalty_transactions', [
                'invoice_id' => $invoice->id,
                'type' => 'manual_adjust',
                'points' => 500,
                'balance_after' => 500,
            ]);
        });

        it('never drives the points balance below zero', function () {
            $customer = reversalCustomer();
            $this->post(route('pos.product.store'), reversalProductPayload(['customer_id' => $customer->id]));
            $invoice = ProductInvoice::firstOrFail();

            // The customer spent their points elsewhere before the refund was recorded
            account($customer)->update(['points_balance' => 30]);

            refundInvoice($invoice, 115.00);

            expect(account($customer)->points_balance)->toBe(0);
        });

        it('keeps the tier when the rolled-back spend still meets the threshold', function () {
            $customer = reversalCustomer(['tier' => CustomerTierEnum::Gold, 'cumulative_spend' => 5000]);
            $this->post(route('pos.product.store'), reversalProductPayload(['customer_id' => $customer->id]));
            $invoice = ProductInvoice::firstOrFail();

            // Gold discount 8%: the total is 92 and the points earned are 92
            refundInvoice($invoice, (float) $invoice->fresh()->total_amount);

            // The spend went back to 5000, which is exactly the gold threshold, and reaching the
            // threshold is enough.
            expect(account($customer)->tier)->toBe(CustomerTierEnum::Gold)
                ->and((float) account($customer)->cumulative_spend)->toBe(5000.00)
                ->and(account($customer)->points_balance)->toBe(0);
        });

        // The old rule used to keep the tier hanging above a spend that no longer reaches it.
        it('drops the tier when the refund takes the spend below the threshold', function () {
            $customer = reversalCustomer(['tier' => CustomerTierEnum::Gold, 'cumulative_spend' => 4950]);
            $this->post(route('pos.product.store'), reversalProductPayload(['customer_id' => $customer->id]));
            $invoice = ProductInvoice::firstOrFail();

            // 4950 + 92 = 5042 so they stay gold, then the refund brings them back to 4950, below
            // the threshold.
            refundInvoice($invoice, (float) $invoice->fresh()->total_amount);

            expect(account($customer)->tier)->toBe(CustomerTierEnum::Silver)
                ->and((float) account($customer)->cumulative_spend)->toBe(4950.00);
        });

        it('leaves the cumulative spend alone for an invoice that never earned', function () {
            // A due invoice that was not approved: no earning and no addition to cumulative spend,
            // so nothing is deducted from it on a refund.
            $customer = reversalCustomer(['cumulative_spend' => 750, 'points_balance' => 40]);
            $invoice = serviceInvoiceFor($customer->id);

            refundInvoice($invoice, 115.00);

            expect((float) account($customer)->cumulative_spend)->toBe(750.00)
                ->and(account($customer)->points_balance)->toBe(40);
        });

        it('is a no-op for an invoice with no customer', function () {
            $this->post(route('pos.product.store'), reversalProductPayload());
            $invoice = ProductInvoice::firstOrFail();

            refundInvoice($invoice, 115.00);

            $this->assertDatabaseCount('loyalty_transactions', 0);
        });
    });
});
