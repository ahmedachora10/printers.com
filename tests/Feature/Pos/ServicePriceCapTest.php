<?php

use App\Enums\Roles;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\ServiceInvoice;
use App\Models\ServiceTemplate;
use App\Models\User;
use App\Models\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * The selling price cap (highest selling price): an optional field on the branch service that bars
 * the employee from selling above it, and leaves the price open when left empty.
 */
function cappedService(array $attrs = []): BranchService
{
    $template = ServiceTemplate::factory()->create();

    BranchService::create(array_merge([
        'branch_id' => test()->branch->id,
        'service_template_id' => $template->id,
        'base_commission_pct' => 10,
        'max_discount_pct' => 20,
        'max_selling_price' => 150,
        'is_active' => true,
    ], $attrs));

    // BranchService is a Pivot (non-incrementing) — re-fetch for the id.
    return BranchService::where('branch_id', test()->branch->id)
        ->where('service_template_id', $template->id)
        ->firstOrFail();
}

/** A single-line DUE payload over the given service. */
function capPayload(BranchService $service, array $lineAttrs = []): array
{
    return [
        'payment_method_id' => paymentMethodId(),
        'status' => 'due',
        'lines' => [array_merge([
            'branch_service_id' => $service->id,
            'qty' => 1,
            'unit_price' => 100,
            'discount_pct' => 0,
        ], $lineAttrs)],
    ];
}

describe('Max selling price cap', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);

        // Branch admins are linked through branches.owner_id, not users.branch_id.
        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch->update(['owner_id' => $this->branchAdmin->id]);

        $this->actingAs($this->employee);
    });

    // ── Services priced by the unit ────────────────────────────────────

    it('blocks an employee selling above the cap', function () {
        $service = cappedService();

        $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 151]))
            ->assertSessionHasErrors('lines');

        expect(ServiceInvoice::count())->toBe(0);
    });

    it('allows an employee selling exactly at the cap', function () {
        $service = cappedService();

        $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 150]))
            ->assertSessionHasNoErrors();

        expect((float) ServiceInvoice::firstOrFail()->lines->firstOrFail()->unit_price)->toBe(150.00);
    });

    it('leaves the price open when no cap is set', function () {
        $service = cappedService(['max_selling_price' => null]);

        $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 9999]))
            ->assertSessionHasNoErrors();

        expect((float) ServiceInvoice::firstOrFail()->lines->firstOrFail()->unit_price)->toBe(9999.00);
    });

    it('reads a zero cap as open, not as a demand for free work', function () {
        $service = cappedService(['max_selling_price' => 0]);

        $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 500]))
            ->assertSessionHasNoErrors();

        expect(ServiceInvoice::count())->toBe(1);
    });

    it('does not bind a branch admin', function () {
        $service = cappedService();

        $this->actingAs($this->branchAdmin)
            ->post(route('pos.service.store'), capPayload($service, ['unit_price' => 400]))
            ->assertSessionHasNoErrors();

        expect((float) ServiceInvoice::firstOrFail()->lines->firstOrFail()->unit_price)->toBe(400.00);
    });

    it('caps the line before any discount, so a discount cannot buy headroom', function () {
        $service = cappedService();

        // 200 discounted by 20% drops to 160, but the typed price is what is measured against the
        // cap.
        $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 200, 'discount_pct' => 20]))
            ->assertSessionHasErrors('lines');
    });

    // ── Services priced by the square meter ──────────────────────────────

    it('caps the meter price, not the total of the line', function () {
        $service = cappedService([
            'pricing_type' => 'sqm',
            'price_per_sqm' => 100,
            'max_selling_price' => 150,
        ]);

        // 2m × 1m = 2 m² at a meter price of 150 — exactly at the cap so it passes, even though the
        // line total (300.00) is twice the cap: the cap is on the meter, not on the sum.
        $this->post(route('pos.service.store'), capPayload($service, [
            'payment_method_id' => paymentMethodId(),
            'unit_price' => 150,
            'width_cm' => 200,
            'height_cm' => 100,
        ]))->assertSessionHasNoErrors();

        $line = ServiceInvoice::firstOrFail()->lines->firstOrFail();

        expect((float) $line->unit_price)->toBe(150.00)
            ->and((float) $line->subtotal)->toBe(300.00);
    });

    it('blocks a sqm line whose per-meter price exceeds the cap', function () {
        $service = cappedService([
            'pricing_type' => 'sqm',
            'price_per_sqm' => 100,
            'max_selling_price' => 150,
        ]);

        // 160 per meter > 150.
        $this->post(route('pos.service.store'), capPayload($service, [
            'payment_method_id' => paymentMethodId(),
            'unit_price' => 160,
            'width_cm' => 200,
            'height_cm' => 100,
        ]))->assertSessionHasErrors('lines');

        expect(ServiceInvoice::count())->toBe(0);
    });

    // ── The service definition ────────────────────────────────────────────────

    it('persists the cap from the branch service form and clears it when emptied', function () {
        $template = ServiceTemplate::factory()->create(['branch_id' => $this->branch->id]);

        $this->actingAs($this->branchAdmin)
            ->post(route('branch-services.store'), [
                'service_template_id' => $template->id,
                'branch_id' => $this->branch->id,
                'base_commission_pct' => 10,
                'max_discount_pct' => 5,
                'max_selling_price' => 250.50,
            ])->assertSessionHasNoErrors();

        $service = BranchService::where('service_template_id', $template->id)->firstOrFail();
        expect((float) $service->max_selling_price)->toBe(250.50);

        $this->actingAs($this->branchAdmin)
            ->put(route('branch-services.update', $service->id), [
                'base_commission_pct' => 10,
                'max_discount_pct' => 5,
                'max_selling_price' => '',
            ])->assertSessionHasNoErrors();

        expect($service->fresh()->max_selling_price)->toBeNull();
    });

    it('rejects a negative cap', function () {
        $template = ServiceTemplate::factory()->create(['branch_id' => $this->branch->id]);

        $this->actingAs($this->branchAdmin)
            ->post(route('branch-services.store'), [
                'service_template_id' => $template->id,
                'branch_id' => $this->branch->id,
                'base_commission_pct' => 10,
                'max_discount_pct' => 5,
                'max_selling_price' => -1,
            ])->assertSessionHasErrors('max_selling_price');
    });

    // ── Task 64: the price floor on the service definition ───────────────────────
    // Enforcing it at the POS belongs to Task 65; here it is the field and its validation alone.

    it('persists the floor from the branch service form and clears it when emptied', function () {
        $template = ServiceTemplate::factory()->create(['branch_id' => $this->branch->id]);

        $this->actingAs($this->branchAdmin)
            ->post(route('branch-services.store'), [
                'service_template_id' => $template->id,
                'branch_id' => $this->branch->id,
                'base_commission_pct' => 10,
                'max_discount_pct' => 5,
                'min_selling_price' => 50.25,
            ])->assertSessionHasNoErrors();

        $service = BranchService::where('service_template_id', $template->id)->firstOrFail();
        expect((float) $service->min_selling_price)->toBe(50.25);

        $this->actingAs($this->branchAdmin)
            ->put(route('branch-services.update', $service->id), [
                'base_commission_pct' => 10,
                'max_discount_pct' => 5,
                'min_selling_price' => '',
            ])->assertSessionHasNoErrors();

        expect($service->fresh()->min_selling_price)->toBeNull();
    });

    it('rejects a floor above the cap — the service would be unsellable', function () {
        $template = ServiceTemplate::factory()->create(['branch_id' => $this->branch->id]);

        $this->actingAs($this->branchAdmin)
            ->post(route('branch-services.store'), [
                'service_template_id' => $template->id,
                'branch_id' => $this->branch->id,
                'base_commission_pct' => 10,
                'max_discount_pct' => 5,
                'max_selling_price' => 100,
                'min_selling_price' => 150,
            ])->assertSessionHasErrors('min_selling_price');

        expect(BranchService::where('service_template_id', $template->id)->exists())->toBeFalse();
    });

    it('accepts a floor equal to the cap — one price exactly', function () {
        $template = ServiceTemplate::factory()->create(['branch_id' => $this->branch->id]);

        $this->actingAs($this->branchAdmin)
            ->post(route('branch-services.store'), [
                'service_template_id' => $template->id,
                'branch_id' => $this->branch->id,
                'base_commission_pct' => 10,
                'max_discount_pct' => 5,
                'max_selling_price' => 100,
                'min_selling_price' => 100,
            ])->assertSessionHasNoErrors();
    });

    it('measures the floor against nothing when the cap is left open', function () {
        $template = ServiceTemplate::factory()->create(['branch_id' => $this->branch->id]);

        // Without a cap there is no point in comparing the floor to it — and its emptiness is not
        // read as zero.
        $this->actingAs($this->branchAdmin)
            ->post(route('branch-services.store'), [
                'service_template_id' => $template->id,
                'branch_id' => $this->branch->id,
                'base_commission_pct' => 10,
                'max_discount_pct' => 5,
                'max_selling_price' => '',
                'min_selling_price' => 900,
            ])->assertSessionHasNoErrors();

        expect((float) BranchService::where('service_template_id', $template->id)->firstOrFail()->min_selling_price)->toBe(900.00);
    });

    it('rejects a negative floor', function () {
        $template = ServiceTemplate::factory()->create(['branch_id' => $this->branch->id]);

        $this->actingAs($this->branchAdmin)
            ->post(route('branch-services.store'), [
                'service_template_id' => $template->id,
                'branch_id' => $this->branch->id,
                'base_commission_pct' => 10,
                'max_discount_pct' => 5,
                'min_selling_price' => -1,
            ])->assertSessionHasErrors('min_selling_price');
    });

    it('ships the floor to the POS beside the cap', function () {
        $service = cappedService(['min_selling_price' => 40]);

        $this->get(route('pos.service.create'))->assertInertia(
            fn ($page) => $page->where(
                'services',
                fn ($services) => collect($services)->firstWhere('id', $service->id)['minSellingPrice'] === 40,
            ),
        );
    });
});

/**
 * Task 65: the price floor — the higher of the two limits, the lowest price defined on the service
 * and the line's materials cost. It is measured on what is received: after the line discount, **and
 * including VAT** (15% in this branch) because the typed price includes it. So `min_selling_price`
 * is a price compared as is, and the material cost is a net amount raised by VAT before the
 * comparison alone.
 */
describe('Minimum selling price floor', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);

        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch->update(['owner_id' => $this->branchAdmin->id]);

        $this->actingAs($this->employee);
    });

    // ── The lowest price floor (Task 64) ─────────────────────────────────────

    it('blocks an employee selling below the configured floor', function () {
        $service = cappedService(['max_selling_price' => null, 'min_selling_price' => 50]);

        $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 49.99]))
            ->assertSessionHasErrors('lines');

        expect(ServiceInvoice::count())->toBe(0);
    });

    it('reads the configured floor as a VAT-inclusive price, like every other price', function () {
        $service = cappedService(['max_selling_price' => null, 'min_selling_price' => 50]);

        // A lowest price of 50 means "type 50" — not 57.50. The figure is a price the manager
        // types, and prices include VAT since Task 37, so it is not applied to them twice.
        $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 50]))
            ->assertSessionHasNoErrors();

        expect(ServiceInvoice::count())->toBe(1);
    });

    it('leaves the price open downwards when no floor is set', function () {
        $service = cappedService(['max_selling_price' => null, 'min_selling_price' => null]);

        $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 1]))
            ->assertSessionHasNoErrors();

        expect(ServiceInvoice::count())->toBe(1);
    });

    it('does not bind a branch admin', function () {
        $service = cappedService(['max_selling_price' => null, 'min_selling_price' => 50]);

        $this->actingAs($this->branchAdmin)
            ->post(route('pos.service.store'), capPayload($service, ['unit_price' => 10]))
            ->assertSessionHasNoErrors();

        expect(ServiceInvoice::count())->toBe(1);
    });

    // ── The material cost floor (the client's text) ─────────────────────────────

    it('blocks a sale below the line materials cost', function () {
        $service = cappedService([
            'max_selling_price' => null,
            'has_materials' => true,
            'materials_cost' => 60,
        ]);

        // A material of 60 net = a floor of 69.00 inclusive, and 57.50 is below it — selling at a
        // loss.
        $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 57.50]))
            ->assertSessionHasErrors('lines');

        expect(ServiceInvoice::count())->toBe(0);
    });

    it('rejects a price that only covers the cost before VAT is added', function () {
        $service = cappedService([
            'max_selling_price' => null,
            'has_materials' => true,
            'materials_cost' => 50,
        ]);

        // 50 including VAT looks equal to the cost, while what is received is 43.48 — a loss of
        // 6.52.
        $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 50]))
            ->assertSessionHasErrors('lines');
    });

    it('names the materials floor with its VAT-inclusive figure and its net origin', function () {
        // The client's own case: a material of 20 net, so the floor is 23.00 inclusive and 22 is
        // below it.
        $service = cappedService([
            'max_selling_price' => null,
            'has_materials' => true,
            'materials_cost' => 20,
        ]);

        $response = $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 22]));

        $response->assertSessionHasErrors('lines');
        // The message carries the figure they type and its origin, which they see on the service
        // screen.
        expect(session('errors')->first('lines'))
            ->toContain('23.00')
            ->toContain('20.00');

        // And exactly 23.00 passes — it is "type this or more".
        $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 23]))
            ->assertSessionHasNoErrors();

        expect(ServiceInvoice::count())->toBe(1);
    });

    it('leaves the commission base untouched — the gross-up is the floor check alone', function () {
        $service = cappedService([
            'max_selling_price' => null,
            'has_materials' => true,
            'materials_cost' => 20,
        ]);

        // The employee's percentage comes from user_services alone (the default is zero).
        UserService::create([
            'user_id' => $this->employee->id,
            'branch_service_id' => $service->id,
            'commission_override_pct' => 10,
        ]);

        $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 115]))
            ->assertSessionHasNoErrors();

        // 115 inclusive = 100 net, minus the net cost 20 = 80 × 10% = 8.00. Had the cost been
        // divided by VAT it would have become 8.17 — and commissions do not move with this task.
        expect((float) ServiceInvoice::firstOrFail()->employee_commission)->toBe(8.00);
    });

    it('measures the floor after the line discount, unlike the cap', function () {
        $service = cappedService([
            'max_selling_price' => null,
            'max_discount_pct' => 60,
            'has_materials' => true,
            'materials_cost' => 50,
        ]);

        // A typed 115 is comfortably above the material floor (57.50 inclusive), and a 50% discount
        // brings it down to 57.50 — exactly at the floor, so it passes.
        $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 115, 'discount_pct' => 50]))
            ->assertSessionHasNoErrors();

        // A slightly larger discount brings it below the cost, so it is refused.
        ServiceInvoice::query()->forceDelete();
        $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 115, 'discount_pct' => 60]))
            ->assertSessionHasErrors('lines');
    });

    it('compares metre against metre on a per-sqm service', function () {
        $service = cappedService([
            'max_selling_price' => null,
            'pricing_type' => 'sqm',
            'price_per_sqm' => 100,
            'has_materials' => true,
            'materials_cost' => 10,
        ]);

        // A meter material of 10 net = a floor of 11.50 inclusive per meter — it passes exactly at
        // it however large the size: both sides are "per meter" after Task 63.
        $this->post(route('pos.service.store'), capPayload($service, [
            'payment_method_id' => paymentMethodId(),
            'unit_price' => 11.50,
            'width_cm' => 300,
            'height_cm' => 200,
        ]))->assertSessionHasNoErrors();

        ServiceInvoice::query()->forceDelete();
        $this->post(route('pos.service.store'), capPayload($service, [
            'payment_method_id' => paymentMethodId(),
            'unit_price' => 11,
            'width_cm' => 300,
            'height_cm' => 200,
        ]))->assertSessionHasErrors('lines');
    });

    it('ignores the materials cost when the service carries none', function () {
        $service = cappedService(['max_selling_price' => null, 'has_materials' => false, 'materials_cost' => 500]);

        $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 5]))
            ->assertSessionHasNoErrors();

        expect(ServiceInvoice::count())->toBe(1);
    });

    // ── Both limits together ────────────────────────────────────────────────

    it('takes the higher of the two floors and names it', function () {
        $service = cappedService([
            'max_selling_price' => null,
            'min_selling_price' => 20,
            'has_materials' => true,
            'materials_cost' => 80,
        ]);

        // Above the lowest price (20) but below the material floor (80 net = 92.00 inclusive) — it
        // is refused, and the message names it.
        $response = $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 57.50]));

        $response->assertSessionHasErrors('lines');
        expect(session('errors')->first('lines'))->toContain('تكلفة الخامات');
    });

    it('names the configured floor when it is the higher of the two', function () {
        $service = cappedService([
            'max_selling_price' => null,
            'min_selling_price' => 80,
            'has_materials' => true,
            'materials_cost' => 20,
        ]);

        $response = $this->post(route('pos.service.store'), capPayload($service, ['unit_price' => 57.50]));

        $response->assertSessionHasErrors('lines');
        expect(session('errors')->first('lines'))->toContain('أقل سعر للبيع');
    });
});
