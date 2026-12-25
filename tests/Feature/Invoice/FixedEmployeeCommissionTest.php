<?php

use App\Enums\Roles;
use App\Enums\ServicePricingTypeEnum;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\CommissionLedger;
use App\Models\PaymentMethod;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use App\Models\ServiceInvoice;
use App\Models\ServiceTemplate;
use App\Models\User;
use App\Models\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Client answers (question 5): the employee's commission is a fixed amount per unit — 5 × 3 = 15
 * without deducting materials, and it is written in proportion to what was collected, exactly like
 * the percentage.
 */
beforeEach(function () {
    $this->withoutVite();
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->branchAdmin = User::factory()->create();
    $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
    $this->branch = Branch::factory()->create(['owner_id' => $this->branchAdmin->id, 'vat_rate_override' => 15]);
    $this->branchAdmin->update(['branch_id' => $this->branch->id]);

    $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
    $this->employee->addRole(Roles::EMPLOYEE->value);

    $this->accountant = User::factory()->create(['branch_id' => $this->branch->id]);
    $this->accountant->addRole(Roles::ACCOUNTANT->value);

    $this->cash = PaymentMethod::factory()->create(['is_active' => true, 'requires_attachment' => false]);

    $template = ServiceTemplate::factory()->create(['branch_id' => $this->branch->id]);
    BranchService::create([
        'branch_id' => $this->branch->id,
        'service_template_id' => $template->id,
        'base_commission_pct' => 0,
        'max_discount_pct' => 0,
        'pricing_type' => ServicePricingTypeEnum::Unit,
        'price_per_sqm' => 100,
        'has_materials' => true,
        'materials_cost' => 10,
        'is_active' => true,
    ]);
    $this->service = BranchService::where('service_template_id', $template->id)->firstOrFail();
});

it('saves a fixed amount from the employees editor and pays amount × qty in step with collection', function () {
    $this->actingAs($this->branchAdmin)
        ->put(route('branch-services.employee-commissions.update', $this->service), [
            'commissions' => [['user_id' => $this->employee->id, 'commission_pct' => null, 'commission_amount' => 5]],
        ])->assertSessionHasNoErrors();

    expect(UserService::where('user_id', $this->employee->id)->value('commission_amount'))->toEqual(5);

    $this->actingAs($this->employee)->post(route('pos.service.store'), [
        'payment_method_id' => $this->cash->id,
        'status' => 'due',
        'lines' => [['branch_service_id' => $this->service->id, 'qty' => 3, 'unit_price' => 100, 'discount_pct' => 0]],
    ])->assertSessionHasNoErrors();

    $invoice = ServiceInvoice::firstOrFail();
    $line = $invoice->lines()->firstOrFail();

    // 300 inclusive, materials 30: the percentage would have been computed on 230.87 — the fixed
    // amount does not see that.
    expect((float) $line->commission_amount)->toBe(15.0)
        ->and((float) $line->commission_fixed)->toBe(5.0)
        ->and((float) $invoice->employee_commission)->toBe(15.0);

    $pay = fn (float $amount) => $this->actingAs($this->accountant)->post(
        route('invoices.payments.store', ['type' => 'service', 'id' => $invoice->id]),
        ['amount' => $amount, 'payment_method_id' => $this->cash->id],
    )->assertSessionHasNoErrors();

    $pay(150);
    expect(round((float) CommissionLedger::sum('amount'), 2))->toBe(7.5);

    $pay(150);
    expect(round((float) CommissionLedger::sum('amount'), 2))->toBe(15.0);
});

it('turns a fixed amount back into a rate from the same editor', function () {
    UserService::create(['user_id' => $this->employee->id, 'branch_service_id' => $this->service->id, 'commission_override_pct' => 0, 'commission_amount' => 5]);

    $this->actingAs($this->branchAdmin)
        ->put(route('branch-services.employee-commissions.update', $this->service), [
            'commissions' => [['user_id' => $this->employee->id, 'commission_pct' => 10, 'commission_amount' => null]],
        ])->assertSessionHasNoErrors();

    $row = UserService::where('user_id', $this->employee->id)->firstOrFail();

    expect($row->commission_amount)->toBeNull()
        ->and((float) $row->commission_override_pct)->toBe(10.0);
});

it('splits the commission report into products and services that add up to the total', function () {
    $category = ProductCategory::factory()->create();
    $unit = ProductUnit::factory()->create();

    // The second service stays a service, and the first becomes a product with a balance.
    $plainTemplate = ServiceTemplate::factory()->create(['branch_id' => $this->branch->id]);
    BranchService::create([
        'branch_id' => $this->branch->id, 'service_template_id' => $plainTemplate->id, 'base_commission_pct' => 0,
        'max_discount_pct' => 0, 'pricing_type' => ServicePricingTypeEnum::Unit, 'price_per_sqm' => 100, 'is_active' => true,
    ]);
    $plain = BranchService::where('service_template_id', $plainTemplate->id)->firstOrFail();

    $this->actingAs($this->branchAdmin)->post(route('branch-services.convert-to-products'), ['rows' => [[
        'branch_service_id' => $this->service->id, 'category_id' => $category->id, 'unit_id' => $unit->id,
        'selling_price' => 100, 'cost_price' => 10, 'opening_stock' => 10,
    ]]])->assertSessionHasNoErrors();

    UserService::create(['user_id' => $this->employee->id, 'branch_service_id' => $this->service->id, 'commission_override_pct' => 0, 'commission_amount' => 5]);
    UserService::create(['user_id' => $this->employee->id, 'branch_service_id' => $plain->id, 'commission_override_pct' => 10]);

    $this->actingAs($this->employee)->post(route('pos.service.store'), [
        'payment_method_id' => $this->cash->id,
        'status' => 'due',
        'lines' => [
            ['branch_service_id' => $this->service->id, 'qty' => 2, 'unit_price' => 100, 'discount_pct' => 0],
            ['branch_service_id' => $plain->id, 'qty' => 1, 'unit_price' => 115, 'discount_pct' => 0],
        ],
    ])->assertSessionHasNoErrors();

    $invoice = ServiceInvoice::firstOrFail();
    $this->actingAs($this->accountant)->post(
        route('invoices.payments.store', ['type' => 'service', 'id' => $invoice->id]),
        ['amount' => (float) $invoice->total_amount, 'payment_method_id' => $this->cash->id],
    )->assertSessionHasNoErrors();

    $this->actingAs($this->branchAdmin)->get(route('reports.commissions'))
        ->assertInertia(fn ($page) => $page
            // A product: 5 × 2 = 10. A service: 10% of 115 net of VAT (100) = 10.
            ->where('totals.productEarned', 10)
            ->where('totals.serviceEarned', 10)
            ->where('totals.earned', 20)
            ->where('lines', fn ($lines) => collect($lines)->where('isProduct', true)->sum('amount') == 10));
});
