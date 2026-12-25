<?php

use App\Enums\Roles;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\CommissionLedger;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceHelper;
use App\Models\ServiceTemplate;
use App\Models\User;
use App\Models\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * Helpers on an invoice — the client's example: a job of 60 SAR (including VAT), Aref helped with
 * 20. Aref's share is carved out of the invoice owner's base, and Aref takes their own percentage
 * on their share.
 */

function helperService(Branch $branch, array $attrs = []): BranchService
{
    $template = ServiceTemplate::factory()->create();

    BranchService::create([
        'branch_id' => $branch->id,
        'service_template_id' => $template->id,
        'base_commission_pct' => 0,
        'max_discount_pct' => 50,
        'is_active' => true,
        ...$attrs,
    ]);

    // Pivot: create() does not return the id.
    return BranchService::where('branch_id', $branch->id)->where('service_template_id', $template->id)->firstOrFail();
}

function helperRate(User $user, BranchService $service, float $pct): void
{
    UserService::create(['user_id' => $user->id, 'branch_service_id' => $service->id, 'commission_override_pct' => $pct]);
}

beforeEach(function () {
    $this->withoutVite();
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);

    $this->branchAdmin = User::factory()->create();
    $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
    $this->branch->update(['owner_id' => $this->branchAdmin->id]);

    $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
    $this->employee->addRole(Roles::EMPLOYEE->value);

    $this->arif = User::factory()->create(['branch_id' => $this->branch->id, 'name' => 'عارف']);
    $this->arif->addRole(Roles::EMPLOYEE->value);

    $this->service = helperService($this->branch);
    // The helper's service is not on the invoice — it is enough that it is one of the branch's
    // services.
    $this->helpService = helperService($this->branch);

    helperRate($this->employee, $this->service, 10);
    helperRate($this->arif, $this->helpService, 10);

    $this->payload = fn (array $helpers) => [
        'payment_method_id' => paymentMethodId(),
        'status' => 'due',
        'lines' => [['branch_service_id' => $this->service->id, 'qty' => 1, 'unit_price' => 60, 'discount_pct' => 0]],
        'helpers' => $helpers,
    ];
});

it('carves a SAR helper share out of the owner base and pays the helper on it', function () {
    $this->actingAs($this->employee)
        ->post(route('pos.service.store'), ($this->payload)([
            ['user_id' => $this->arif->id, 'branch_service_id' => $this->helpService->id, 'share_type' => 'amount', 'share_value' => 20],
        ]))
        ->assertSessionHasNoErrors();

    $invoice = ServiceInvoice::firstOrFail();
    $helper = ServiceInvoiceHelper::firstOrFail();

    // 60 / 1.15 = 52.17 net. Aref's share 20 / 1.15 = 17.39 → 1.74. The invoice owner on the
    // remaining 34.78 → 3.48.
    expect((float) $helper->share_net)->toBe(17.39)
        ->and((float) $helper->commission_amount)->toBe(1.74)
        ->and((float) $invoice->employee_commission)->toBe(3.48)
        ->and(CommissionLedger::count())->toBe(0); // No commission before approval

    $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));

    expect((float) CommissionLedger::where('user_id', $this->arif->id)->sum('amount'))->toBe(1.74)
        ->and((float) CommissionLedger::where('user_id', $this->employee->id)->sum('amount'))->toBe(3.48);
});

it('reads a percentage share off the invoice total', function () {
    $this->actingAs($this->employee)
        ->post(route('pos.service.store'), ($this->payload)([
            ['user_id' => $this->arif->id, 'branch_service_id' => $this->helpService->id, 'share_type' => 'percentage', 'share_value' => 25],
        ]))
        ->assertSessionHasNoErrors();

    // 25% of 52.17 = 13.04 → Aref 1.30; the remaining 39.13 → the owner 3.91.
    expect((float) ServiceInvoiceHelper::firstOrFail()->share_net)->toBe(13.04)
        ->and((float) ServiceInvoiceHelper::firstOrFail()->commission_amount)->toBe(1.30)
        ->and((float) ServiceInvoice::firstOrFail()->employee_commission)->toBe(3.91);
});

it('shows how each helper share and commission were computed on the invoice page (تاسك 200)', function () {
    $this->actingAs($this->employee)
        ->post(route('pos.service.store'), ($this->payload)([
            ['user_id' => $this->arif->id, 'branch_service_id' => $this->helpService->id, 'share_type' => 'percentage', 'share_value' => 25],
        ]))
        ->assertSessionHasNoErrors();

    $this->actingAs($this->branchAdmin)
        ->get(route('invoices.show', ['type' => 'service', 'id' => ServiceInvoice::firstOrFail()->id]))
        ->assertInertia(fn ($page) => $page
            ->where('invoice.helpers.0.shareType', 'percentage')
            ->where('invoice.helpers.0.shareValue', 25)
            ->where('invoice.helpers.0.shareNet', 13.04)
            ->where('invoice.helpers.0.commissionPct', 10)
            ->where('invoice.helpers.0.commission', 1.3));

    // Notes of 30/10/2026: the accountant sees the share alone, the invoice owner their commission
    // without their helper's, and the helper their commission.
    $accountant = User::factory()->create(['branch_id' => $this->branch->id]);
    $accountant->addRole(Roles::ACCOUNTANT->value);
    $show = fn (User $user) => $this->actingAs($user)
        ->get(route('invoices.show', ['type' => 'service', 'id' => ServiceInvoice::firstOrFail()->id]));

    $show($accountant)->assertInertia(fn ($page) => $page
        ->where('invoice.helpers.0.shareNet', 13.04)
        ->where('invoice.helpers.0.commission', null)
        ->where('invoice.helpers.0.commissionPct', null)
        ->where('invoice.employeeCommission', null));
    $show($this->employee)->assertInertia(fn ($page) => $page
        ->where('invoice.helpers.0.commission', null)
        ->whereNot('invoice.employeeCommission', null));
    $show($this->arif)->assertInertia(fn ($page) => $page
        ->where('invoice.helpers.0.commission', 1.3)
        ->where('invoice.employeeCommission', null));
});

it('records a helper on a zero-commission service and still carves the share out', function () {
    $wire = helperService($this->branch); // "The wire" — Aref has no percentage on it

    $this->actingAs($this->employee)
        ->post(route('pos.service.store'), ($this->payload)([
            ['user_id' => $this->arif->id, 'branch_service_id' => $wire->id, 'share_type' => 'amount', 'share_value' => 20],
        ]))
        ->assertSessionHasNoErrors();

    $invoice = ServiceInvoice::firstOrFail();
    $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));

    expect((float) ServiceInvoiceHelper::firstOrFail()->commission_amount)->toBe(0.00)
        ->and(CommissionLedger::where('user_id', $this->arif->id)->count())->toBe(1)
        ->and((float) $invoice->refresh()->employee_commission)->toBe(3.48);
});

it('caps the helper shares at the net after materials', function () {
    $this->service->update(['has_materials' => true, 'materials_cost' => 10]);

    // 52.17 − 10 materials = 42.17; and 50 / 1.15 = 43.48 exceeds it.
    $this->actingAs($this->employee)
        ->post(route('pos.service.store'), ($this->payload)([
            ['user_id' => $this->arif->id, 'branch_service_id' => $this->helpService->id, 'share_type' => 'amount', 'share_value' => 50],
        ]))
        ->assertSessionHasErrors('helpers');

    expect(ServiceInvoice::count())->toBe(0);
});

// Task 205 — a helper without a chosen service (the UI sends 0) is alerted in Arabic, not with the
// field's name.
it('asks in Arabic for the helper service when none was picked', function () {
    $this->actingAs($this->employee)
        ->post(route('pos.service.store'), ($this->payload)([
            ['user_id' => $this->arif->id, 'branch_service_id' => 0, 'share_type' => 'amount', 'share_value' => 20],
        ]))
        ->assertSessionHasErrors(['helpers.0.branch_service_id' => 'اختر الخدمة التي ساعد فيها المساعد.']);
});

it('lists only the branch employees other than the owner as helpers', function () {
    $accountant = User::factory()->create(['branch_id' => $this->branch->id]);
    $accountant->addRole(Roles::ACCOUNTANT->value);

    $this->actingAs($this->employee)
        ->get(route('pos.service.create'))
        ->assertInertia(fn ($page) => $page
            ->has('helperOptions', 1)
            ->where('helperOptions.0.id', $this->arif->id));
});

it('rejects the owner, another branch and a non-employee as helper', function (string $who) {
    $helper = match ($who) {
        'owner' => $this->employee,
        'other branch' => User::factory()->create(['branch_id' => Branch::factory()->create()->id]),
        'accountant' => tap(User::factory()->create(['branch_id' => $this->branch->id]))->addRole(Roles::ACCOUNTANT->value),
    };

    $this->actingAs($this->employee)
        ->post(route('pos.service.store'), ($this->payload)([
            ['user_id' => $helper->id, 'branch_service_id' => $this->helpService->id, 'share_type' => 'amount', 'share_value' => 10],
        ]))
        ->assertSessionHasErrors('helpers');
})->with(['owner', 'other branch', 'accountant']);

it('reverses the helper commission when the invoice is returned', function () {
    $this->actingAs($this->employee)->post(route('pos.service.store'), ($this->payload)([
        ['user_id' => $this->arif->id, 'branch_service_id' => $this->helpService->id, 'share_type' => 'amount', 'share_value' => 20],
    ]));

    $invoice = ServiceInvoice::firstOrFail();
    $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));

    returnServiceInvoice($invoice->refresh(), ['reason' => 'العميل ألغى الطلب'])->assertSessionHasNoErrors();

    expect((float) CommissionLedger::where('user_id', $this->arif->id)->sum('amount'))->toBe(0.00);
});

it('lists the helper row in the commission report under its own source', function () {
    $this->actingAs($this->employee)->post(route('pos.service.store'), ($this->payload)([
        ['user_id' => $this->arif->id, 'branch_service_id' => $this->helpService->id, 'share_type' => 'amount', 'share_value' => 20],
    ]));
    $invoice = ServiceInvoice::firstOrFail();
    $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));

    $this->actingAs($this->branchAdmin)
        ->get(route('reports.commissions', ['employee' => $this->arif->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('lines', 1)
            ->where('lines.0.invoiceNumber', $invoice->invoice_number)
            ->where('lines.0.serviceName', $this->helpService->serviceTemplate->name)
            ->where('lines.0.sourceLabel', 'عمولة مساعدة')
            ->where('lines.0.amount', 1.74)
        );
});

it('keeps helpers through an edit and rewrites their shares', function () {
    $this->actingAs($this->employee)->post(route('pos.service.store'), ($this->payload)([
        ['user_id' => $this->arif->id, 'branch_service_id' => $this->helpService->id, 'share_type' => 'amount', 'share_value' => 20],
    ]));
    $invoice = ServiceInvoice::firstOrFail();

    $this->actingAs($this->branchAdmin)
        ->put(route('pos.service.update', $invoice), ($this->payload)([
            ['user_id' => $this->arif->id, 'branch_service_id' => $this->helpService->id, 'share_type' => 'amount', 'share_value' => 30],
        ]))
        ->assertSessionHasNoErrors();

    // 30 / 1.15 = 26.09 → 2.61; the remaining 26.08 → 2.61.
    expect(ServiceInvoiceHelper::count())->toBe(1)
        ->and((float) ServiceInvoiceHelper::firstOrFail()->commission_amount)->toBe(2.61)
        ->and((float) $invoice->refresh()->employee_commission)->toBe(2.61);
});
