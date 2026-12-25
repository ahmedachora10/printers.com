<?php

use App\Enums\AgentDiscountModeEnum;
use App\Enums\AgentDiscountTypeEnum;
use App\Enums\CustomerTierEnum;
use App\Enums\CustomerTypeEnum;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DeliveryProvider;
use App\Models\DeliveryZone;
use App\Models\LoyaltyConfig;
use App\Models\ServiceInvoice;
use App\Models\ServiceTemplate;
use App\Models\User;
use App\Models\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * The payload of a due invoice with a single line of 100 SAR, with whatever delivery is added to
 * it.
 */
function shippingPayload(array $overrides = []): array
{
    return array_merge([
        'payment_method_id' => paymentMethodId(),
        'status' => 'due',
        'lines' => [[
            'branch_service_id' => test()->service->id,
            'qty' => 1,
            'unit_price' => 100,
            'discount_pct' => 0,
        ]],
    ], $overrides);
}

describe('Shipping fee on the service invoice', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);

        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch->update(['owner_id' => $this->branchAdmin->id]);

        $template = ServiceTemplate::factory()->create();
        BranchService::create([
            'branch_id' => $this->branch->id,
            'service_template_id' => $template->id,
            'base_commission_pct' => 50,
            'max_discount_pct' => 50,
            'is_active' => true,
        ]);
        $this->service = BranchService::where('branch_id', $this->branch->id)->firstOrFail();

        foreach ([$this->employee, $this->branchAdmin] as $raiser) {
            UserService::create([
                'user_id' => $raiser->id,
                'branch_service_id' => $this->service->id,
                'commission_override_pct' => 50,
            ]);
        }

        $this->provider = DeliveryProvider::factory()->create(['branch_id' => $this->branch->id]);
        $this->zone = DeliveryZone::factory()->create([
            'branch_id' => $this->branch->id,
            'name' => 'حي النرجس',
            'price' => 20,
        ]);

        $this->actingAs($this->employee);
    });

    // ── The heart of the item: the commission after subtracting the delivery fee
    // ──────────────────

    it('adds the fee to the total the customer pays', function () {
        $this->post(route('pos.service.store'), shippingPayload([
            'shipments' => [['provider_id' => $this->provider->id, 'zone_id' => $this->zone->id]],
        ]))->assertRedirect();

        $invoice = ServiceInvoice::firstOrFail();

        // Services of 100 + a delivery of 20 = 120 the customer pays. The VAT is extracted from
        // inside the whole total: 120 ÷ 1.15 = 104.35, so the VAT is 15.65.
        expect((float) $invoice->shipping_fee)->toEqual(20.00)
            ->and((float) $invoice->subtotal)->toEqual(100.00)
            ->and((float) $invoice->total_amount)->toEqual(120.00)
            ->and((float) $invoice->vat_amount)->toEqual(15.65);
    });

    it('leaves every commission figure untouched when the fee is raised', function () {
        // The same invoice twice: without a delivery, then with a delivery of 20.
        $this->post(route('pos.service.store'), shippingPayload())->assertRedirect();
        $without = ServiceInvoice::latest('id')->firstOrFail();

        $this->post(route('pos.service.store'), shippingPayload([
            'shipments' => [['provider_id' => $this->provider->id, 'zone_id' => $this->zone->id]],
        ]))->assertRedirect();
        $with = ServiceInvoice::latest('id')->firstOrFail();

        // This is the client's text in red: "computing commissions after subtracting the delivery
        // fee". 100 ÷ 1.15 = 86.96 × 50% = 43.48 — the same in both cases.
        expect((float) $with->employee_commission)->toEqual(43.48)
            ->and((float) $with->employee_commission)->toEqual((float) $without->employee_commission)
            ->and((float) $with->lines()->firstOrFail()->commission_amount)
            ->toEqual((float) $without->lines()->firstOrFail()->commission_amount);

        // And the total alone rises by exactly twenty.
        expect((float) $with->total_amount - (float) $without->total_amount)->toEqual(20.00);
    });

    it('keeps the agent rebate off the shipping money', function () {
        $agentUser = User::factory()->create(['branch_id' => $this->branch->id]);
        $agentUser->addRole(Roles::AGENT->value);
        $agentUser->agentProfile()->create([
            'agent_type' => 'individual',
            'discount_mode' => AgentDiscountModeEnum::Rebate,
            'discount_type' => AgentDiscountTypeEnum::Percentage,
            'rate' => 10,
            'is_active' => true,
        ]);
        $agentUser->refresh();
        setAgentBranchTerms($agentUser, $this->branch->id, ['rate' => 10]);

        $this->post(route('pos.service.store'), shippingPayload([
            'agent_ids' => [$agentUser->id],
            'shipments' => [['provider_id' => $this->provider->id, 'zone_id' => $this->zone->id]],
        ]))->assertRedirect();

        $invoice = ServiceInvoice::firstOrFail();

        // The rebate is 10% of the services' net (86.96) = 8.70 — not of 104.35. A rebate on the
        // driver's wage is not an agent's commission.
        expect((float) $invoice->invoiceAgents()->firstOrFail()->rebate_amount)->toEqual(8.70);
    });

    it('earns loyalty points on the services alone', function () {
        LoyaltyConfig::updateOrCreate(
            ['branch_id' => $this->branch->id],
            ['earning_rate' => 1, 'is_active' => true, 'bronze_threshold' => 100000],
        );

        $customer = Customer::factory()->create([
            'branch_id' => $this->branch->id,
            'customer_type' => CustomerTypeEnum::Individual,
            'agent_id' => null,
            'points_balance' => 0,
            'cumulative_spend' => 0,
            'tier' => CustomerTierEnum::None,
        ]);

        // The employee creates only due invoices, and points are earned only on a paid one — so the
        // reviewer raises it directly as settled.
        $this->actingAs($this->branchAdmin)
            ->post(route('pos.service.store'), shippingPayload([
                'status' => 'paid',
                'customer_id' => $customer->id,
                'shipments' => [['provider_id' => $this->provider->id, 'zone_id' => $this->zone->id]],
            ]))->assertRedirect();

        $customer->refresh();

        // Points on the services' net: floor(86.96) = 86, not floor(104.35) = 104. And cumulative
        // spend on the services including their VAT: 100, not 120.
        expect(account($customer)->points_balance)->toBe(86)
            ->and((float) account($customer)->cumulative_spend)->toEqual(100.00);
    });

    // ── Who may change the fee ──────────────────────────────────────

    it('ignores a fee an employee types and uses the zone price', function () {
        $this->post(route('pos.service.store'), shippingPayload([
            'shipments' => [['provider_id' => $this->provider->id, 'zone_id' => $this->zone->id, 'fee' => 5]],
        ]))->assertRedirect();

        // The zone's price governs: the employee gives the customer no reduction.
        expect((float) ServiceInvoice::firstOrFail()->shipping_fee)->toEqual(20.00);
    });

    it('honours a fee a reviewer types', function () {
        $this->actingAs($this->branchAdmin)
            ->post(route('pos.service.store'), shippingPayload([
                'shipments' => [['provider_id' => $this->provider->id, 'zone_id' => $this->zone->id, 'fee' => 35]],
            ]))->assertRedirect();

        expect((float) ServiceInvoice::firstOrFail()->shipping_fee)->toEqual(35.00);
    });

    // ── The free delivery ──────────────────────────────────────────

    it('records a free delivery with the driver still named', function () {
        $free = DeliveryZone::factory()->create([
            'branch_id' => $this->branch->id,
            'name' => 'توصيل مجاني',
            'price' => 0,
        ]);

        $this->post(route('pos.service.store'), shippingPayload([
            'shipments' => [['provider_id' => $this->provider->id, 'zone_id' => $free->id]],
        ]))->assertRedirect();

        $invoice = ServiceInvoice::firstOrFail();

        expect((float) $invoice->shipping_fee)->toEqual(0.00)
            ->and($invoice->shipments->first()->provider_id)->toBe($this->provider->id)
            ->and((float) $invoice->total_amount)->toEqual(100.00);
    });

    it('writes no shipping at all when neither provider nor zone is sent', function () {
        $this->post(route('pos.service.store'), shippingPayload())->assertRedirect();

        $invoice = ServiceInvoice::firstOrFail();

        expect((float) $invoice->shipping_fee)->toEqual(0.00)
            ->and($invoice->shipments)->toBeEmpty()
            ->and((float) $invoice->total_amount)->toEqual(100.00);
    });

    // ── The branch boundaries ────────────────────────────────────────────────

    it('refuses a provider from another branch', function () {
        $foreign = DeliveryProvider::factory()->create();

        $this->post(route('pos.service.store'), shippingPayload([
            'shipments' => [['provider_id' => $foreign->id, 'zone_id' => $this->zone->id]],
        ]))->assertSessionHasErrors('shipments.0.provider_id');
    });

    it('refuses an inactive zone', function () {
        $this->zone->update(['is_active' => false]);

        $this->post(route('pos.service.store'), shippingPayload([
            'shipments' => [['provider_id' => $this->provider->id, 'zone_id' => $this->zone->id]],
        ]))->assertSessionHasErrors('shipments.0.zone_id');
    });

    // ── The address book ─────────────────────────────────────────────

    it('adds a new address to the customer book without wiping the old one', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);
        $home = CustomerAddress::create([
            'customer_id' => $customer->id,
            'branch_id' => $this->branch->id,
            'label' => 'المنزل',
            'address' => 'حي الياسمين، شارع 5',
            'is_default' => true,
        ]);

        $this->post(route('pos.service.store'), shippingPayload([
            'customer_id' => $customer->id,
            'shipments' => [['provider_id' => $this->provider->id, 'zone_id' => $this->zone->id, 'address' => 'حي النرجس، مكتب 12', 'save_address' => true, 'address_label' => 'المكتب']],
        ]))->assertRedirect();

        $customer->refresh();

        // Two addresses, not one, and the default did not change.
        expect($customer->addresses)->toHaveCount(2)
            ->and($home->refresh()->is_default)->toBeTrue()
            ->and($customer->addresses->firstWhere('label', 'المكتب')->is_default)->toBeFalse();
    });

    it('does not duplicate an address already in the book', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);
        CustomerAddress::create([
            'customer_id' => $customer->id,
            'branch_id' => $this->branch->id,
            'address' => 'حي النرجس، مكتب 12',
            'is_default' => true,
        ]);

        $this->post(route('pos.service.store'), shippingPayload([
            'customer_id' => $customer->id,
            'shipments' => [['provider_id' => $this->provider->id, 'zone_id' => $this->zone->id, 'address' => 'حي النرجس، مكتب 12', 'save_address' => true]],
        ]))->assertRedirect();

        expect($customer->refresh()->addresses)->toHaveCount(1);
    });

    it('keeps the printed address as a snapshot when the book is edited later', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);
        $address = CustomerAddress::create([
            'customer_id' => $customer->id,
            'branch_id' => $this->branch->id,
            'address' => 'حي النرجس، مكتب 12',
            'delivery_zone_id' => $this->zone->id,
            'is_default' => true,
        ]);

        $this->post(route('pos.service.store'), shippingPayload([
            'customer_id' => $customer->id,
            'shipments' => [['customer_address_id' => $address->id, 'provider_id' => $this->provider->id, 'zone_id' => $this->zone->id]],
        ]))->assertRedirect();

        $address->update(['address' => 'عنوان آخر تماماً']);

        expect(ServiceInvoice::firstOrFail()->shipments->first()->address)->toBe('حي النرجس، مكتب 12');
    });

    it('refuses an address belonging to another customer', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);
        $other = Customer::factory()->create(['branch_id' => $this->branch->id]);
        $foreign = CustomerAddress::create([
            'customer_id' => $other->id,
            'address' => 'عنوان غريب',
        ]);

        $this->post(route('pos.service.store'), shippingPayload([
            'customer_id' => $customer->id,
            'shipments' => [['customer_address_id' => $foreign->id, 'provider_id' => $this->provider->id, 'zone_id' => $this->zone->id]],
        ]))->assertSessionHasErrors('shipments.0.customer_address_id');
    });

    it('refuses a saved address when the invoice has no customer', function () {
        $someone = Customer::factory()->create(['branch_id' => $this->branch->id]);
        $address = CustomerAddress::create(['customer_id' => $someone->id, 'address' => 'عنوان غريب']);

        $this->post(route('pos.service.store'), shippingPayload([
            'shipments' => [['customer_address_id' => $address->id, 'provider_id' => $this->provider->id, 'zone_id' => $this->zone->id]],
        ]))->assertSessionHasErrors('shipments.0.customer_address_id');
    });
});
