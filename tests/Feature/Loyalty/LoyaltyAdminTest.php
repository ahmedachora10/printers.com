<?php

use App\Enums\LoyaltyTransactionTypeEnum;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\LoyaltyConfig;
use App\Models\LoyaltyTransaction;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\put;

uses(RefreshDatabase::class);

function loyaltyConfigPayload(array $overrides = []): array
{
    return array_merge([
        'is_active' => true,
        'earning_rate' => 2,
        'redemption_rate' => 50,
        'min_redemption_points' => 300,
        'bronze_threshold' => 400,
        'silver_threshold' => 1500,
        'gold_threshold' => 4000,
        'bronze_discount_pct' => 3,
        'silver_discount_pct' => 6,
        'gold_discount_pct' => 10,
    ], $overrides);
}

describe('Loyalty config (app-settings)', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch = Branch::factory()->create(['owner_id' => $this->admin->id]);
        $this->admin->update(['branch_id' => $this->branch->id]);
        actingAs($this->admin);
    });

    it('exposes the loyalty config on the settings page', function () {
        LoyaltyConfig::factory()->create(['branch_id' => $this->branch->id, 'earning_rate' => 1]);

        get(route('app-settings.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('app-settings/index')
                ->where('canConfigureLoyalty', true)
                ->where('loyaltyConfig.earningRate', 1));
    });

    it('updates the branch loyalty config', function () {
        put(route('app-settings.update-loyalty'), loyaltyConfigPayload())
            ->assertRedirect()
            ->assertSessionHas('success');

        $config = LoyaltyConfig::where('branch_id', $this->branch->id)->firstOrFail();
        expect((float) $config->earning_rate)->toBe(2.0)
            ->and((int) $config->min_redemption_points)->toBe(300)
            ->and((float) $config->gold_discount_pct)->toBe(10.0)
            ->and((bool) $config->is_active)->toBeTrue();
    });

    it('can deactivate the program', function () {
        put(route('app-settings.update-loyalty'), loyaltyConfigPayload(['is_active' => false]));

        expect((bool) LoyaltyConfig::where('branch_id', $this->branch->id)->first()->is_active)->toBeFalse();
    });

    it('stores an expiry window', function () {
        put(route('app-settings.update-loyalty'), loyaltyConfigPayload(['expiry_months' => 18]))
            ->assertRedirect();

        expect(LoyaltyConfig::where('branch_id', $this->branch->id)->first()->expiry_months)->toBe(18);
    });

    // The field arrives from the form as an empty string, and it means "no expiry", not zero.
    it('reads a blank expiry window as no expiry at all', function () {
        put(route('app-settings.update-loyalty'), loyaltyConfigPayload(['expiry_months' => 18]));
        put(route('app-settings.update-loyalty'), loyaltyConfigPayload(['expiry_months' => '']))
            ->assertRedirect();

        expect(LoyaltyConfig::where('branch_id', $this->branch->id)->first()->expiry_months)->toBeNull();
    });

    it('rejects an expiry window below a month', function () {
        put(route('app-settings.update-loyalty'), loyaltyConfigPayload(['expiry_months' => 0]))
            ->assertSessionHasErrors('expiry_months');
    });

    it('rejects a zero redemption rate', function () {
        put(route('app-settings.update-loyalty'), loyaltyConfigPayload(['redemption_rate' => 0]))
            ->assertSessionHasErrors('redemption_rate');
    });

    it('rejects tier thresholds that are out of order', function () {
        put(route('app-settings.update-loyalty'), loyaltyConfigPayload([
            'silver_threshold' => 100,
            'bronze_threshold' => 500,
        ]))->assertSessionHasErrors('silver_threshold');
    });

    // Task 52: the picker is for the super admin alone — `branch_id` from a branch manager is
    // ignored and does not touch a branch that is not theirs.
    it('ignores a branch_id sent by a branch admin', function () {
        $other = Branch::factory()->create();

        put(route('app-settings.update-loyalty'), loyaltyConfigPayload([
            'branch_id' => $other->id,
            'earning_rate' => 7,
        ]))->assertRedirect();

        expect((float) LoyaltyConfig::where('branch_id', $this->branch->id)->firstOrFail()->earning_rate)->toBe(7.0)
            ->and(LoyaltyConfig::where('branch_id', $other->id)->exists())->toBeFalse();
    });

    it('sees no branch picker', function () {
        get(route('app-settings.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('loyaltyBranches', 0)
                ->where('loyaltyBranchId', $this->branch->id));
    });

    it('forbids an employee from updating the loyalty config', function () {
        $employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $employee->addRole(Roles::EMPLOYEE->value);
        actingAs($employee);

        put(route('app-settings.update-loyalty'), loyaltyConfigPayload())->assertForbidden();
    });
});

/**
 * Task 52: "how is the loyalty program activated?" — the answer was hidden from the super admin:
 * they have no branch, so no settings reached them. They now have a branch picker that reads its
 * settings and saves to it.
 */
describe('Loyalty config for the super admin', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->superAdmin = User::factory()->create(['branch_id' => null]);
        $this->superAdmin->addRole(Roles::SUPER_ADMIN->value);
        actingAs($this->superAdmin);

        $this->first = Branch::factory()->create(['name' => 'الفرع الأول']);
        $this->second = Branch::factory()->create(['name' => 'الفرع الثاني']);
    });

    it('lands on a branch instead of an empty screen', function () {
        get(route('app-settings.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('isSuperAdmin', true)
                ->has('loyaltyBranches', 2)
                ->where('loyaltyBranchId', $this->first->id)
                ->has('loyaltyConfig'));
    });

    it('loads the picked branch config', function () {
        LoyaltyConfig::factory()->create(['branch_id' => $this->second->id, 'earning_rate' => 3]);

        get(route('app-settings.index', ['loyaltyBranch' => $this->second->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('loyaltyBranchId', $this->second->id)
                ->where('loyaltyConfig.earningRate', 3));
    });

    // A branch that does not exist in the list is not shown, and the picker falls back to an
    // existing branch.
    it('falls back to the first branch for an unknown pick', function () {
        get(route('app-settings.index', ['loyaltyBranch' => 99999]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('loyaltyBranchId', $this->first->id));
    });

    it('hides inactive branches from the picker', function () {
        Branch::factory()->create(['name' => 'فرع موقوف', 'is_active' => false]);

        get(route('app-settings.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('loyaltyBranches', 2));
    });

    it('saves the config onto the picked branch', function () {
        put(route('app-settings.update-loyalty'), loyaltyConfigPayload([
            'branch_id' => $this->second->id,
            'earning_rate' => 4,
        ]))->assertRedirect()->assertSessionHas('success');

        expect((float) LoyaltyConfig::where('branch_id', $this->second->id)->firstOrFail()->earning_rate)->toBe(4.0)
            ->and(LoyaltyConfig::where('branch_id', $this->first->id)->exists())->toBeFalse();
    });

    it('can deactivate the program for one branch alone', function () {
        put(route('app-settings.update-loyalty'), loyaltyConfigPayload([
            'branch_id' => $this->first->id,
            'is_active' => false,
        ]))->assertRedirect();

        put(route('app-settings.update-loyalty'), loyaltyConfigPayload([
            'branch_id' => $this->second->id,
        ]))->assertRedirect();

        expect(LoyaltyConfig::where('branch_id', $this->first->id)->first()->is_active)->toBeFalse()
            ->and(LoyaltyConfig::where('branch_id', $this->second->id)->first()->is_active)->toBeTrue();
    });

    it('rejects a branch that does not exist', function () {
        put(route('app-settings.update-loyalty'), loyaltyConfigPayload(['branch_id' => 99999]))
            ->assertSessionHasErrors('branch_id');
    });

    it('requires the super admin to name a branch', function () {
        put(route('app-settings.update-loyalty'), loyaltyConfigPayload())
            ->assertSessionHasErrors('branch_id');
    });
});

describe('Loyalty overview', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch = Branch::factory()->create(['owner_id' => $this->admin->id]);
        $this->admin->update(['branch_id' => $this->branch->id]);
        actingAs($this->admin);
    });

    it('shows tier distribution and the transaction log', function () {
        LoyaltyConfig::factory()->create(['branch_id' => $this->branch->id]);
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id, 'points_balance' => 120]);
        LoyaltyTransaction::factory()->create([
            'customer_id' => $customer->id,
            'type' => LoyaltyTransactionTypeEnum::Earn,
            'points' => 120,
            'balance_after' => 120,
        ]);

        get(route('loyalty.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('loyalty/index')
                ->where('outstandingPoints', 120)
                ->has('tierDistribution', 4)
                ->has('transactions.data', 1));
    });

    it('forbids an employee from viewing the overview', function () {
        $employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $employee->addRole(Roles::EMPLOYEE->value);
        actingAs($employee);

        get(route('loyalty.index'))->assertForbidden();
    });

    it('serves the branch admin their own config', function () {
        LoyaltyConfig::factory()->create(['branch_id' => $this->branch->id, 'earning_rate' => 2]);

        get(route('loyalty.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('isSuperAdmin', false)
                ->where('config.earningRate', 2)
                ->has('branches', 0)
                ->has('branchConfigs.data', 0));
    });
});

/**
 * The settings are per branch, so no single rate card suits the network: the super admin sees the
 * totals and a comparison table, and picks a branch to see its full screen.
 */
describe('Loyalty overview for the super admin', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->addRole(Roles::SUPER_ADMIN->value);
        actingAs($this->superAdmin);

        $this->first = Branch::factory()->create(['name' => 'الفرع الأول']);
        $this->second = Branch::factory()->create(['name' => 'الفرع الثاني']);

        LoyaltyConfig::factory()->create(['branch_id' => $this->first->id, 'earning_rate' => 1, 'expiry_months' => 12]);
        LoyaltyConfig::factory()->inactive()->create(['branch_id' => $this->second->id, 'earning_rate' => 3]);

        Customer::factory()->create(['branch_id' => $this->first->id, 'points_balance' => 100]);
        Customer::factory()->create(['branch_id' => $this->second->id, 'points_balance' => 250]);
    });

    it('aggregates every branch when none is picked', function () {
        get(route('loyalty.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('isSuperAdmin', true)
                ->where('outstandingPoints', 350)
                ->where('customerCount', 2)
                // No single set of settings to show at the network level
                ->where('config', null)
                ->has('branchConfigs.data', 2)
                ->has('branches', 2));
    });

    it('describes each branch in the comparison table', function () {
        get(route('loyalty.index'))
            ->assertOk()
            ->assertInertia(function ($page) {
                $rows = collect($page->toArray()['props']['branchConfigs']['data'])->keyBy('branchName');

                expect($rows['الفرع الأول']['active'])->toBeTrue()
                    ->and($rows['الفرع الأول']['expiryMonths'])->toBe(12)
                    ->and($rows['الفرع الأول']['outstandingPoints'])->toBe(100)
                    ->and($rows['الفرع الثاني']['active'])->toBeFalse()
                    ->and($rows['الفرع الثاني']['earningRate'])->toEqual(3)
                    ->and($rows['الفرع الثاني']['expiryMonths'])->toBeNull();
            });
    });

    it('narrows to a single branch and shows its config', function () {
        get(route('loyalty.index', ['branch' => $this->second->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('outstandingPoints', 250)
                ->where('config.active', false)
                ->where('config.earningRate', 3)
                ->where('filters.branch', (string) $this->second->id)
                // The comparison table drops out when a particular branch is chosen
                ->has('branchConfigs.data', 0));
    });

    it('scopes the transaction log to the picked branch', function () {
        $mine = Customer::factory()->create(['branch_id' => $this->first->id, 'points_balance' => 10]);
        $theirs = Customer::factory()->create(['branch_id' => $this->second->id, 'points_balance' => 10]);

        foreach ([$mine, $theirs] as $customer) {
            LoyaltyTransaction::factory()->create([
                'customer_id' => $customer->id,
                'type' => LoyaltyTransactionTypeEnum::Earn,
                'points' => 10,
                'balance_after' => 10,
            ]);
        }

        get(route('loyalty.index'))
            ->assertInertia(fn ($page) => $page->has('transactions.data', 2));

        get(route('loyalty.index', ['branch' => $this->first->id]))
            ->assertInertia(fn ($page) => $page->has('transactions.data', 1));
    });

    it('falls back to defaults for a branch with no config row yet', function () {
        $fresh = Branch::factory()->create(['name' => 'فرع بلا إعدادات']);

        get(route('loyalty.index'))
            ->assertOk()
            ->assertInertia(function ($page) {
                $row = collect($page->toArray()['props']['branchConfigs']['data'])
                    ->firstWhere('branchName', 'فرع بلا إعدادات');

                // No misleading zeros: the default values the branch will work with are shown
                expect($row['active'])->toBeTrue()
                    ->and($row['earningRate'])->toEqual(1)
                    ->and($row['redemptionRate'])->toEqual(100);
            });
    });

    it('counts active branches across the network, not just the visible page', function () {
        // 12 additional branches, so the table exceeds its first page (10 per page)
        Branch::factory()->count(12)->create();

        get(route('loyalty.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('branchConfigs.data', 10)
                ->where('branchConfigs.meta.total', 14)
                ->where('branchConfigs.meta.last_page', 2)
                // 14 branches, in one of which the loyalty program was explicitly stopped
                ->where('branchSummary.total', 14)
                ->where('branchSummary.active', 13));
    });

    it('pages the branch table on its own key', function () {
        Branch::factory()->count(12)->create();

        get(route('loyalty.index', ['branchPage' => 2]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('branchConfigs.data', 4)
                ->where('branchConfigs.meta.current_page', 2));
    });

    it('clamps a branch page beyond the last one', function () {
        get(route('loyalty.index', ['branchPage' => 99]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('branchConfigs.meta.current_page', 1));
    });

    it('reads the branch list once per request', function () {
        Branch::factory()->count(12)->create();

        $branchQueries = 0;
        DB::listen(function ($query) use (&$branchQueries) {
            if (str_contains($query->sql, 'from "branches"')) {
                $branchQueries++;
            }
        });

        get(route('loyalty.index'))->assertOk();

        // The list serves both the select box and the comparison table from a single read.
        expect($branchQueries)->toBe(1);
    });
});

describe('Loyalty transaction log paging', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch = Branch::factory()->create(['owner_id' => $this->admin->id]);
        $this->admin->update(['branch_id' => $this->branch->id]);
        actingAs($this->admin);

        $customer = Customer::factory()->create(['branch_id' => $this->branch->id, 'points_balance' => 0]);

        LoyaltyTransaction::factory()->count(18)->create([
            'customer_id' => $customer->id,
            'type' => LoyaltyTransactionTypeEnum::Earn,
            'points' => 1,
            'balance_after' => 1,
        ]);
    });

    it('serves the first page with its meta', function () {
        get(route('loyalty.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('transactions.data', 15)
                ->where('transactions.meta.current_page', 1)
                ->where('transactions.meta.last_page', 2)
                ->where('transactions.meta.total', 18)
                ->where('transactions.meta.per_page', 15));
    });

    it('serves the remainder on the second page', function () {
        get(route('loyalty.index', ['page' => 2]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('transactions.data', 3)
                ->where('transactions.meta.current_page', 2));
    });

    // The filter is carried with the page number, so the branch does not drop when moving between
    // pages.
    it('keeps the branch filter alongside the page number', function () {
        $superAdmin = User::factory()->create();
        $superAdmin->addRole(Roles::SUPER_ADMIN->value);
        actingAs($superAdmin);

        get(route('loyalty.index', ['branch' => $this->branch->id, 'page' => 2]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.branch', (string) $this->branch->id)
                ->where('transactions.meta.current_page', 2)
                ->has('transactions.data', 3));
    });
});
