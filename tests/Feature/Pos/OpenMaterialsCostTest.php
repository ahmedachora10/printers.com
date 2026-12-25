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

/** A branch service with the given materials terms, on which the employee has a 50% rate. */
function openMaterialsService(array $attrs = []): BranchService
{
    $template = ServiceTemplate::factory()->create();

    BranchService::create(array_merge([
        'branch_id' => test()->branch->id,
        'service_template_id' => $template->id,
        'base_commission_pct' => 50,
        'max_discount_pct' => 50,
        'has_materials' => false,
        'materials_cost' => 0,
        'is_active' => true,
    ], $attrs));

    $service = BranchService::where('branch_id', test()->branch->id)
        ->where('service_template_id', $template->id)
        ->firstOrFail();

    UserService::create([
        'user_id' => test()->employee->id,
        'branch_service_id' => $service->id,
        'commission_override_pct' => 50,
    ]);

    return $service;
}

/** A pending invoice of a single line on the given service. */
function openMaterialsPayload(BranchService $service, array $lineAttrs = []): array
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

/**
 * Task 77: a service that "has materials" with a zero cost = the cost is set at sale time, so the
 * employee types it on the invoice. The figure is optional: it used to be required to be positive
 * and saving was refused without it, and zero became acceptable at the client's request — a service
 * going out without material is a fact of life — and the screen warns about it without blocking.
 * Other than that, the Task 54 block stays exactly as it was.
 */
describe('Employee-authored materials cost', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);
        $this->actingAs($this->employee);
    });

    it('keeps what the employee typed on a zero-cost service', function () {
        $service = openMaterialsService(['has_materials' => true, 'materials_cost' => 0]);

        $this->post(route('pos.service.store'), openMaterialsPayload($service, [
            'unit_price' => 200,
            'materials_cost' => 45,
        ]))->assertRedirect();

        $line = ServiceInvoice::firstOrFail()->lines()->firstOrFail();

        // 200 ÷ 1.15 = 173.91 → − 45 materials = 128.91 → × 50% = 64.46
        expect((float) $line->materials_cost)->toEqual(45.00)
            ->and((float) $line->materials_total)->toEqual(45.00)
            ->and((float) $line->commission_amount)->toEqual(64.46);
    });

    it('still ignores what the employee sends when the service prices its own materials', function () {
        $service = openMaterialsService(['has_materials' => true, 'materials_cost' => 20]);

        $this->post(route('pos.service.store'), openMaterialsPayload($service, [
            'unit_price' => 200,
            'materials_cost' => 45,
        ]))->assertRedirect();

        // Task 54 did not break: the figure is from the service definition and what was sent is
        // ignored.
        expect((float) ServiceInvoice::firstOrFail()->lines()->firstOrFail()->materials_cost)->toEqual(20.00);
    });

    it('keeps a service with no materials at zero however much is sent', function () {
        $service = openMaterialsService(['has_materials' => false, 'materials_cost' => 0]);

        $this->post(route('pos.service.store'), openMaterialsPayload($service, [
            'materials_cost' => 45,
        ]))->assertRedirect();

        expect((float) ServiceInvoice::firstOrFail()->lines()->firstOrFail()->materials_cost)->toEqual(0.00);
    });

    it('accepts a zero cost from the employee', function () {
        $service = openMaterialsService(['has_materials' => true, 'materials_cost' => 0]);

        // Zero is accepted: a service that went out without material on this invoice. Its effect is
        // known and intended — no deduction from the commission base: 200 ÷ 1.15 = 173.91 × 50% =
        // 86.96.
        $this->post(route('pos.service.store'), openMaterialsPayload($service, ['unit_price' => 200]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $line = ServiceInvoice::firstOrFail()->lines()->firstOrFail();

        expect((float) $line->materials_cost)->toEqual(0.00)
            ->and((float) $line->materials_total)->toEqual(0.00)
            ->and((float) $line->commission_amount)->toEqual(86.96);
    });

    it('drops the materials floor with the cost left at zero', function () {
        $service = openMaterialsService(['has_materials' => true, 'materials_cost' => 0]);

        // With a cost of 100 the floor was 115.00, so a price of 110 is refused (the next test);
        // with an explicitly typed zero there is no floor from materials, so the same price passes.
        $this->post(route('pos.service.store'), openMaterialsPayload($service, [
            'unit_price' => 110,
            'materials_cost' => 0,
        ]))->assertSessionHasNoErrors();

        expect(ServiceInvoice::count())->toBe(1);
    });

    it('lets the price floor follow the typed figure', function () {
        $service = openMaterialsService(['has_materials' => true, 'materials_cost' => 0]);

        // Price floor = the material cost including VAT: 100 × 1.15 = 115.00, so selling at 110 is
        // refused by the very figure the employee typed.
        $this->post(route('pos.service.store'), openMaterialsPayload($service, [
            'unit_price' => 110,
            'materials_cost' => 100,
        ]))->assertSessionHasErrors('lines');

        // With a cost of 50 the floor drops to 57.50, so the same price passes.
        $this->post(route('pos.service.store'), openMaterialsPayload($service, [
            'unit_price' => 110,
            'materials_cost' => 50,
        ]))->assertRedirect();

        expect((float) ServiceInvoice::firstOrFail()->lines()->firstOrFail()->materials_cost)->toEqual(50.00);
    });

    it('tells the POS which services are open', function () {
        $open = openMaterialsService(['has_materials' => true, 'materials_cost' => 0]);
        openMaterialsService(['has_materials' => true, 'materials_cost' => 20]);

        $this->get(route('pos.service.create'))
            ->assertOk()
            ->assertInertia(function ($page) use ($open) {
                $services = collect($page->toArray()['props']['services']);

                expect($services->firstWhere('id', $open->id)['materialsCostIsOpen'])->toBeTrue()
                    ->and($services->where('materialsCostIsOpen', false))->toHaveCount(1);
            });
    });

    it('records in the activity log who authored the figure', function () {
        $service = openMaterialsService(['has_materials' => true, 'materials_cost' => 0]);

        $this->post(route('pos.service.store'), openMaterialsPayload($service, [
            'unit_price' => 200,
            'materials_cost' => 45,
        ]))->assertRedirect();

        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'invoices',
            'causer_id' => $this->employee->id,
            'subject_type' => ServiceInvoice::class,
        ]);
    });

    it('leaves a manager free to price the line at zero', function () {
        $service = openMaterialsService(['has_materials' => true, 'materials_cost' => 0]);

        $branchAdmin = User::factory()->create();
        $branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch->update(['owner_id' => $branchAdmin->id]);

        // Whoever may edit materials is not under the block at all, so they need no positive
        // figure.
        $this->actingAs($branchAdmin)
            ->post(route('pos.service.store'), openMaterialsPayload($service, ['has_materials' => false]))
            ->assertRedirect();

        expect((float) ServiceInvoice::firstOrFail()->lines()->firstOrFail()->materials_cost)->toEqual(0.00);
    });
});
