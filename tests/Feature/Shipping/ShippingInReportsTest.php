<?php

use App\Enums\InvoiceStatusEnum;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\DeliveryProvider;
use App\Models\ProductInvoice;
use App\Models\ServiceInvoice;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** A settled service invoice: services of 100 + a delivery of 20 = 120. */
function shippedSale(Branch $branch, User $user, float $shipping = 20): ServiceInvoice
{
    $provider = DeliveryProvider::factory()->create(['branch_id' => $branch->id]);

    $invoice = ServiceInvoice::create([
        'invoice_number' => 'SINV-001-'.fake()->unique()->numerify('#####'),
        'branch_id' => $branch->id,
        'user_id' => $user->id,
        'subtotal' => 100,
        'shipping_fee' => $shipping,
        'vat_pct' => 15,
        'vat_amount' => 15.65,
        'total_amount' => round(100 + $shipping, 2),
        'employee_commission' => 0,
        'status' => InvoiceStatusEnum::PAID,
        'paid_at' => now(),
    ]);
    $invoice->shipments()->create(['provider_id' => $provider->id, 'fee' => $shipping]);

    return $invoice->fresh();
}

describe('Shipping stands apart in the reports', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch = Branch::factory()->create(['owner_id' => $this->admin->id, 'vat_rate_override' => 15]);
        $this->admin->update(['branch_id' => $this->branch->id]);

        $this->actingAs($this->admin);
    });

    // ── The sales report ────────────────────────────────────────────

    it('reports the shipping apart from the revenue', function () {
        shippedSale($this->branch, $this->admin);

        $this->get(route('reports.sales'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                // The total is what the customer paid, and the shipping in it is shown separately.
                ->where('totals.total', 120)
                ->where('totals.shipping', 20));
    });

    it('keeps the union intact when a product invoice joins in', function () {
        shippedSale($this->branch, $this->admin);

        // ⚠️ The report is a union of the two invoice tables, and the products table has no
        // shipping column: without an explicit `0` on its branch the union breaks with an SQL
        // error, not with a wrong figure.
        ProductInvoice::create([
            'invoice_number' => 'INV-001-00001',
            'branch_id' => $this->branch->id,
            'user_id' => $this->admin->id,
            'subtotal' => 50,
            'vat_pct' => 15,
            'vat_amount' => 6.52,
            'total_amount' => 50,
            'status' => InvoiceStatusEnum::PAID,
            'paid_at' => now(),
        ]);

        $this->get(route('reports.sales'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('totals.total', 170)
                ->where('totals.shipping', 20)
                // And the products row reads zero shipping, not an error.
                ->where('byType.0.shipping', 0)
                ->where('byType.1.shipping', 20));
    });

    it('reports no shipping when nothing was delivered', function () {
        shippedSale($this->branch, $this->admin, 0);

        $this->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page->where('totals.shipping', 0));
    });

    it('drops the shipping the accountant chose to return', function () {
        $invoice = shippedSale($this->branch, $this->admin);

        $this->post(route('refunds.store'), [
            'source_type' => 'service',
            'invoice_id' => $invoice->id,
            'payment_method_id' => $invoice->payment_method_id ?? paymentMethodId($invoice->branch_id),
            'amount' => 120,
            'reason' => 'الطلب لم يُشحن',
            'refund_shipping' => true,
        ])->assertRedirect();

        // The shipping was refunded in full so its sum dropped; had it not been refunded, 20 would
        // have remained (the next test).
        $this->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page->where('totals.shipping', 0));
    });

    it('keeps the shipping the accountant chose not to return', function () {
        $invoice = shippedSale($this->branch, $this->admin);

        $this->post(route('refunds.store'), [
            'source_type' => 'service',
            'invoice_id' => $invoice->id,
            'payment_method_id' => $invoice->payment_method_id ?? paymentMethodId($invoice->branch_id),
            'amount' => 40,
            'reason' => 'مرتجع بضاعة — السائق ذهب فعلاً',
        ])->assertRedirect();

        // A partial refund on purpose: a full refund turns the invoice into "returned", so it drops
        // out of the report altogether. The refund does not reduce the shipping sum unless the
        // accountant decides to refund it — the decision is written on the refund row, so it is not
        // inferred proportionally from the amount.
        $this->get(route('reports.sales'))
            ->assertInertia(fn ($page) => $page->where('totals.shipping', 20));
    });

    // ── The daily report ────────────────────────────────────────────

    it('keeps the shipping out of the daily services column', function () {
        shippedSale($this->branch, $this->admin);

        $this->get(route('reports.daily'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                // Services are 100, not 120, shipping is in its column, and the total adds them up
                // — so it stays matching what the customer paid and the "collected" column.
                ->where('totals.services', 100)
                ->where('totals.shipping', 20)
                ->where('totals.total', 120));
    });
});
