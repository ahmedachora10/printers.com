<?php

use App\Enums\Roles;
use App\Enums\ServicePricingTypeEnum;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\ServiceInvoice;
use App\Models\ServiceTemplate;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A service priced by the square meter: the line price is a square meter's price, and its total =
 * quantity × piece area (width × length) × that price — computed by the server.
 */
function makeSqmService(array $attrs = []): BranchService
{
    $template = ServiceTemplate::factory()->create();

    BranchService::create(array_merge([
        'branch_id' => test()->branch->id,
        'service_template_id' => $template->id,
        'base_commission_pct' => 10,
        'max_discount_pct' => 20,
        'pricing_type' => 'sqm',
        'price_per_sqm' => 100,
        'agent_commission_per_sqm' => 5,
        'is_active' => true,
    ], $attrs));

    // BranchService is a Pivot (non-incrementing) — re-fetch for the id.
    return BranchService::where('branch_id', test()->branch->id)
        ->where('service_template_id', $template->id)
        ->firstOrFail();
}

describe('Square-meter priced services', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);
        $this->actingAs($this->employee);

        $this->sqmService = makeSqmService();
    });

    it('falls back to the service meter price when none is typed', function () {
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $this->sqmService->id,
                'qty' => 2,
                // The cashier typed no price, so it falls back to the size × the meter price.
                'unit_price' => 0,
                'discount_pct' => 0,
                'width_cm' => 100,
                'height_cm' => 70,
            ]],
        ])->assertRedirect(route('pos.service.create'));

        $invoice = ServiceInvoice::firstOrFail();
        $line = $invoice->lines->firstOrFail();

        // 1.00m × 0.70m = 0.7 m² per piece, and two pieces = 1.4 m² × 100 per meter = 140.00
        expect((float) $line->unit_price)->toBe(100.00)
            ->and($line->unit_price_basis)->toBe(ServicePricingTypeEnum::Sqm)
            ->and((float) $line->width_cm)->toBe(100.00)
            ->and((float) $line->height_cm)->toBe(70.00)
            ->and((float) $line->subtotal)->toBe(140.00)
            // The price includes VAT: 140 the customer pays, its net 121.74 and its VAT 18.26
            ->and((float) $invoice->subtotal)->toBe(140.00)
            ->and((float) $invoice->vat_amount)->toBe(18.26)
            ->and((float) $invoice->total_amount)->toBe(140.00);
    });

    it('keeps two lines of one service in two sizes, on saving and on editing (task 286)', function () {
        $payload = fn (int $secondWidth) => [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => array_map(fn (int $width) => [
                'branch_service_id' => $this->sqmService->id,
                'qty' => 1, 'unit_price' => 100, 'discount_pct' => 0, 'width_cm' => $width, 'height_cm' => 100,
            ], [100, $secondWidth]),
        ];

        $this->post(route('pos.service.store'), $payload(50))->assertSessionHasNoErrors();
        $invoice = ServiceInvoice::firstOrFail();
        expect($invoice->lines->map(fn ($l) => (float) $l->subtotal)->all())->toBe([100.0, 50.0]);

        $this->put(route('pos.service.update', $invoice), $payload(200))->assertSessionHasNoErrors();
        expect($invoice->fresh()->lines->map(fn ($l) => (float) $l->subtotal)->all())->toBe([100.0, 200.0]);
    });

    it('keeps a meter price typed over the service default', function () {
        // Task 44: the cashier agrees with the customer on a meter price other than the service's,
        // so they type it and it is saved as is — and the dimensions multiply it to give the line
        // total.
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $this->sqmService->id,
                'qty' => 2,
                'unit_price' => 90,
                'discount_pct' => 0,
                'width_cm' => 100,
                'height_cm' => 70,
            ]],
        ])->assertRedirect(route('pos.service.create'));

        $line = ServiceInvoice::firstOrFail()->lines->firstOrFail();

        // 2 pieces × 0.7 m² = 1.4 m² × 90 per meter = 126.00
        expect((float) $line->unit_price)->toBe(90.00)
            ->and((float) $line->width_cm)->toBe(100.00)
            ->and((float) $line->height_cm)->toBe(70.00)
            ->and((float) $line->subtotal)->toBe(126.00);
    });

    it('still requires the dimensions even when a price is typed', function () {
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $this->sqmService->id,
                'qty' => 1,
                'unit_price' => 90,
                'discount_pct' => 0,
            ]],
        ])->assertSessionHasErrors('lines');

        expect(ServiceInvoice::count())->toBe(0);
    });

    it('rejects a sqm line without dimensions', function () {
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $this->sqmService->id,
                'qty' => 1,
                'unit_price' => 0,
                'discount_pct' => 0,
            ]],
        ])->assertSessionHasErrors('lines');

        expect(ServiceInvoice::count())->toBe(0);
    });

    it('applies the line discount to the area total', function () {
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $this->sqmService->id,
                'qty' => 1,
                'unit_price' => 0,
                'discount_pct' => 20,
                'width_cm' => 50,
                'height_cm' => 50,
            ]],
        ]);

        // 0.5 × 0.5 = 0.25 m² × 100 per meter = 25.00, and a 20% discount → 20.00
        $invoice = ServiceInvoice::firstOrFail();
        expect((float) $invoice->lines->first()->unit_price)->toBe(100.00)
            ->and((float) $invoice->subtotal)->toBe(20.00);
    });

    it('still enforces the max discount ceiling on a sqm line', function () {
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $this->sqmService->id,
                'qty' => 1,
                'unit_price' => 0,
                'discount_pct' => 50,
                'width_cm' => 100,
                'height_cm' => 100,
            ]],
        ])->assertSessionHasErrors('lines');

        expect(ServiceInvoice::count())->toBe(0);
    });

    it('ignores dimensions sent for a unit-priced service', function () {
        $unitTemplate = ServiceTemplate::factory()->create();
        BranchService::create([
            'branch_id' => $this->branch->id,
            'service_template_id' => $unitTemplate->id,
            'base_commission_pct' => 10,
            'max_discount_pct' => 0,
            'is_active' => true,
        ]);
        $unitService = BranchService::where('service_template_id', $unitTemplate->id)->firstOrFail();

        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $unitService->id,
                'qty' => 1,
                'unit_price' => 40,
                'discount_pct' => 0,
                'width_cm' => 100,
                'height_cm' => 70,
            ]],
        ]);

        $line = ServiceInvoice::firstOrFail()->lines->firstOrFail();
        // The client price stands and no dimensions are stored on a unit line.
        expect((float) $line->unit_price)->toBe(40.00)
            ->and($line->unit_price_basis)->toBe(ServicePricingTypeEnum::Unit)
            ->and($line->width_cm)->toBeNull()
            ->and($line->height_cm)->toBeNull();
    });

    it('bills the area, not the piece: 0.5 م² at 60 للمتر is 30', function () {
        // The client's own example: 100×50 cm at a meter price of 60 = 30.00 including VAT.
        $service = makeSqmService(['price_per_sqm' => 50, 'max_discount_pct' => 0]);

        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $service->id,
                'qty' => 1,
                'unit_price' => 60,
                'discount_pct' => 0,
                'width_cm' => 100,
                'height_cm' => 50,
            ]],
        ])->assertSessionHasNoErrors();

        $invoice = ServiceInvoice::firstOrFail();

        expect((float) $invoice->lines->firstOrFail()->subtotal)->toBe(30.00)
            ->and((float) $invoice->total_amount)->toBe(30.00)
            // 30 including 15% → its net 26.09 and its VAT 3.91
            ->and((float) $invoice->vat_amount)->toBe(3.91);
    });

    it('reads a legacy line — a piece price with no basis — back as a meter price', function () {
        // Lines saved before the change carry the piece price with no column to tell them apart, so
        // they are divided by their area when the invoice is opened for editing, so its total does
        // not multiply.
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $this->sqmService->id,
                'qty' => 1,
                'unit_price' => 100,
                'discount_pct' => 0,
                'width_cm' => 100,
                'height_cm' => 50,
            ]],
        ])->assertSessionHasNoErrors();

        $invoice = ServiceInvoice::firstOrFail();
        // Take the line back to its old shape: 50.00 per piece (0.5 m² × 100) without a basis.
        $invoice->lines()->update(['unit_price' => 50, 'unit_price_basis' => null]);

        // Inertia sends 100.0 as an integer in JSON, so the comparison is against 100, not 100.0.
        $this->get(route('pos.service.edit', $invoice->id))
            ->assertInertia(fn ($page) => $page->where('invoice.lines.0.unitPrice', 100));
    });
});
