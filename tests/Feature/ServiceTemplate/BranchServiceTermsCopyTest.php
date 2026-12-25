<?php

use App\Enums\Roles;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\ServiceTemplate;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Task 79: copying the linking terms from a linked branch. The copying itself is the UI's work, so
 * what is tested here is its condition: that **all** the terms arrive with each link in
 * `template.branches` — what does not arrive is not copied, and the price floor had been missing
 * from the pivot columns.
 */
describe('Copying branch-service terms', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->addRole(Roles::SUPER_ADMIN->value);
        $this->actingAs($this->superAdmin);
    });

    it('hands the manage modal every term it copies', function () {
        $template = ServiceTemplate::factory()->create(['name' => 'طباعة يوفي UV']);
        $branch = Branch::factory()->create();

        BranchService::create([
            'branch_id' => $branch->id,
            'service_template_id' => $template->id,
            'base_commission_pct' => 12.5,
            'max_discount_pct' => 5,
            'max_selling_price' => 300,
            'min_selling_price' => 180,
            'pricing_type' => 'sqm',
            'price_per_sqm' => 215,
            'agent_commission_per_sqm' => 7,
            'note_examples' => ['لامع', 'مطفي'],
            'has_materials' => true,
            'materials_cost' => 45,
            'is_active' => true,
        ]);

        $this->get(route('service-templates.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                // Whole numbers arrive without a fraction through Inertia, so they are compared as
                // such.
                ->where('templates.data.0.branches.0.branchId', $branch->id)
                ->where('templates.data.0.branches.0.baseCommissionPct', 12.5)
                ->where('templates.data.0.branches.0.maxDiscountPct', 5)
                ->where('templates.data.0.branches.0.maxSellingPrice', 300)
                // The price floor: it was missing from withPivot, so it always arrived as null.
                ->where('templates.data.0.branches.0.minSellingPrice', 180)
                ->where('templates.data.0.branches.0.pricingType', 'sqm')
                ->where('templates.data.0.branches.0.pricePerSqm', 215)
                ->where('templates.data.0.branches.0.agentCommissionPerSqm', 7)
                ->where('templates.data.0.branches.0.noteExamples', ['لامع', 'مطفي'])
                ->where('templates.data.0.branches.0.hasMaterials', true)
                ->where('templates.data.0.branches.0.materialsCost', 45));
    });

    it('attaches a second branch on the copied terms without touching the first', function () {
        $template = ServiceTemplate::factory()->create();
        $first = Branch::factory()->create();
        $second = Branch::factory()->create();

        BranchService::create([
            'branch_id' => $first->id,
            'service_template_id' => $template->id,
            'base_commission_pct' => 12.5,
            'max_discount_pct' => 5,
            'min_selling_price' => 180,
            'pricing_type' => 'sqm',
            'price_per_sqm' => 215,
            'has_materials' => true,
            'materials_cost' => 45,
            'is_active' => true,
        ]);

        // What the UI sends after copying, with the user having changed the meter price before
        // saving.
        $this->post(route('branch-services.store'), [
            'service_template_id' => $template->id,
            'branch_id' => $second->id,
            'base_commission_pct' => 12.5,
            'max_discount_pct' => 5,
            'min_selling_price' => 180,
            'pricing_type' => 'sqm',
            'price_per_sqm' => 230,
            'has_materials' => true,
            'materials_cost' => 45,
            'is_active' => true,
        ])->assertRedirect();

        $this->assertDatabaseHas('branch_services', [
            'branch_id' => $second->id,
            'service_template_id' => $template->id,
            'price_per_sqm' => 230,
            'materials_cost' => 45,
        ]);

        // Editing a field before saving does not touch the first branch.
        $this->assertDatabaseHas('branch_services', [
            'branch_id' => $first->id,
            'service_template_id' => $template->id,
            'price_per_sqm' => 215,
        ]);
    });
});
