<?php

use App\Models\Branch;
use App\Models\BranchService;
use App\Models\City;
use App\Models\ServiceTemplate;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->admin = User::factory()->create();
    $this->admin->addRole('branch-admin');
    $this->branch = Branch::factory()->create(['city_id' => City::factory()->create()->id, 'owner_id' => $this->admin->id]);
    $this->admin->update(['branch_id' => $this->branch->id]);
    $this->actingAs($this->admin);
});

function bulkService(array $attributes = [], ?Branch $branch = null): BranchService
{
    // A Pivot does not carry its id after create(), so the row is read back.
    BranchService::create([
        'branch_id' => ($branch ?? test()->branch)->id,
        'service_template_id' => ServiceTemplate::factory()->create()->id,
        'base_commission_pct' => 0,
        'max_discount_pct' => 0,
        'is_active' => true,
        ...$attributes,
    ]);

    return BranchService::query()->latest('id')->firstOrFail();
}

function bulkEdit(array $services, array $data)
{
    return test()->postJson(route('branch-services.bulk'), ['ids' => array_map(fn ($s) => $s->id, $services), ...$data]);
}

it('toggles the status both ways', function () {
    $service = bulkService();

    $this->patch(route('branch-services.toggle-status', $service))->assertSessionHasNoErrors()->assertRedirect();
    expect($service->fresh()->is_active)->toBeFalse();

    $this->patch(route('branch-services.toggle-status', $service))->assertSessionHasNoErrors();
    expect($service->fresh()->is_active)->toBeTrue();
});

it('does not activate a service whose template the super admin disabled', function () {
    $service = bulkService(['is_active' => false]);
    $service->serviceTemplate->update(['is_active' => false]);

    $this->patch(route('branch-services.toggle-status', $service))->assertSessionHasErrors('action');
    bulkEdit([$service], ['action' => 'activate'])->assertJsonValidationErrors('action');
    expect($service->fresh()->is_active)->toBeFalse();
});

it('is closed to another branch\'s services', function () {
    $own = bulkService();
    $other = bulkService([], Branch::factory()->create(['city_id' => $this->branch->city_id]));

    $this->patch(route('branch-services.toggle-status', $other))->assertForbidden();
    bulkEdit([$own, $other], ['action' => 'deactivate'])->assertForbidden();
    expect($own->fresh()->is_active)->toBeTrue()->and($other->fresh()->is_active)->toBeTrue();
});

it('previews without writing, and leaves unchanged rows out', function () {
    $active = bulkService();
    $stopped = bulkService(['is_active' => false]);

    bulkEdit([$active, $stopped], ['action' => 'deactivate', 'preview' => true])
        ->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.name', $active->serviceTemplate->name);
    expect($active->fresh()->is_active)->toBeTrue();

    bulkEdit([$active, $stopped], ['action' => 'deactivate'])->assertRedirect();
    expect($active->fresh()->is_active)->toBeFalse();
});

it('sets the percentages', function () {
    $services = [bulkService(), bulkService()];

    bulkEdit($services, ['action' => 'commission', 'amount' => 12.5])->assertRedirect();
    bulkEdit($services, ['action' => 'discount', 'amount' => 10])->assertRedirect();
    bulkEdit($services, ['action' => 'discount', 'amount' => 101])->assertJsonValidationErrors('amount');
    bulkEdit($services, ['action' => 'discount'])->assertJsonValidationErrors('amount');

    foreach ($services as $service) {
        expect($service->fresh()->base_commission_pct)->toBe('12.50')->and($service->fresh()->max_discount_pct)->toBe('10.00');
    }
});

it('raises only the limits that are set, and opens one with zero', function () {
    $priced = bulkService(['min_selling_price' => 50]);
    $open = bulkService();
    $price = ['action' => 'price', 'field' => 'min_selling_price'];

    bulkEdit([$priced, $open], [...$price, 'mode' => 'percent', 'amount' => 10])->assertRedirect();
    expect($priced->fresh()->min_selling_price)->toBe('55.00')->and($open->fresh()->min_selling_price)->toBeNull();

    bulkEdit([$priced], [...$price, 'mode' => 'fixed', 'amount' => -55])->assertJsonValidationErrors('amount');

    bulkEdit([$priced, $open], [...$price, 'mode' => 'set', 'amount' => 0])->assertRedirect();
    expect($priced->fresh()->min_selling_price)->toBeNull();
});

it('rejects the whole batch when a floor passes its cap or a tier falls outside the limits', function () {
    $fine = bulkService();
    $capped = bulkService(['max_selling_price' => 70]);
    $tiered = bulkService(['price_tiers' => [['to' => null, 'price' => 60, 'min_price' => null, 'max_price' => null]]]);
    $price = ['action' => 'price', 'field' => 'min_selling_price', 'mode' => 'set'];

    bulkEdit([$fine, $capped], [...$price, 'amount' => 80])->assertJsonValidationErrors('amount');
    bulkEdit([$fine, $tiered], [...$price, 'amount' => 65])->assertJsonValidationErrors('amount');
    expect($fine->fresh()->min_selling_price)->toBeNull();
});

it('changes the meter price of measured services alone', function () {
    $sqm = bulkService(['pricing_type' => 'sqm', 'price_per_sqm' => 40]);
    $unit = bulkService(['pricing_type' => 'unit', 'price_per_sqm' => 0]);

    bulkEdit([$sqm, $unit], ['action' => 'price', 'field' => 'price_per_sqm', 'mode' => 'set', 'amount' => 45])->assertRedirect();
    expect($sqm->fresh()->price_per_sqm)->toBe('45.00')->and((float) $unit->fresh()->price_per_sqm)->toBe(0.0);
});
