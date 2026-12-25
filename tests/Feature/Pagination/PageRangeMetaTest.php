<?php

use App\Enums\Roles;
use App\Models\Branch;
use App\Models\City;
use App\Models\Customer;
use App\Models\LoyaltyTransaction;
use App\Models\ServiceTemplate;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Task 78: "showing 11‑16 of 16" on a page carrying a single row. The rows were not lost — the UI
 * was recomputing the range with an assumed page size (10) while the controllers paginate by 8, 12,
 * 15 and 20. So the range now arrives from the server in every meta.
 */
describe('page range meta', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->addRole(Roles::SUPER_ADMIN->value);
    });

    it('sends the real range for a screen paginated by 15', function () {
        ServiceTemplate::factory()->count(16)->create();

        $this->actingAs($this->superAdmin)
            ->get(route('service-templates.index', ['page' => 2]))
            ->assertInertia(fn ($page) => $page
                ->component('service-templates/index')
                ->where('templates.meta.from', 16)
                ->where('templates.meta.to', 16)
                ->where('templates.meta.total', 16)
                ->has('templates.data', 1));
    });

    it('sends the real range for a screen paginated by 8', function () {
        City::factory()->count(9)->create();

        $this->actingAs($this->superAdmin)
            ->get(route('cities.index', ['page' => 2]))
            ->assertInertia(fn ($page) => $page
                ->where('cities.meta.from', 9)
                ->where('cities.meta.to', 9)
                ->has('cities.data', 1));
    });

    it('sends a null range for a page with no results', function () {
        $this->actingAs($this->superAdmin)
            ->get(route('service-templates.index'))
            ->assertInertia(fn ($page) => $page
                ->where('templates.meta.total', 0)
                ->where('templates.meta.from', null)
                ->where('templates.meta.to', null));
    });

    it('sends the range on a meta built by BuildsPagedProps too', function () {
        $city = City::factory()->create();
        $branchAdmin = User::factory()->create();
        $branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $branch = Branch::factory()->create(['city_id' => $city->id, 'owner_id' => $branchAdmin->id]);
        $branchAdmin->update(['branch_id' => $branch->id]);

        $customer = Customer::factory()->create(['branch_id' => $branch->id]);

        // The customer's points log is paginated by ten through pagedProp — a meta the system
        // builds itself, not Laravel's paginator, and it had no range.
        LoyaltyTransaction::factory()->count(11)->create(['customer_id' => $customer->id]);

        $this->actingAs($branchAdmin)
            ->get(route('customers.show', [$customer, 'loyaltyPage' => 2]))
            ->assertInertia(fn ($page) => $page
                ->where('loyaltyHistory.meta.from', 11)
                ->where('loyaltyHistory.meta.to', 11)
                ->where('loyaltyHistory.meta.total', 11));
    });
});
