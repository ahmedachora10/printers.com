<?php

use App\Enums\InvoiceStatusEnum;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\InvoicePayment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnit;
use App\Models\ServiceInvoice;
use App\Models\ServiceTemplate;
use App\Models\User;
use App\Models\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * The payment method is mandatory for whoever closes the invoice themselves — the accountant and
 * the branch manager — in both creating and editing, and optional for the employee: their invoice
 * is saved pending and the accountant is who sets how it was collected on approval. Approval itself
 * does not pass without a method, so no paid invoice closes without one. Whatever the role, only a
 * method the branch sees is accepted.
 */
describe('Payment method: optional for the employee, required of whoever settles', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);

        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch->update(['owner_id' => $this->branchAdmin->id]);

        $this->accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->accountant->addRole(Roles::ACCOUNTANT->value);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);

        $this->cash = PaymentMethod::factory()->create(['name' => 'نقد']);

        $this->product = Product::factory()->create([
            'branch_id' => $this->branch->id,
            'category_id' => ProductCategory::factory()->create()->id,
            'unit_id' => ProductUnit::factory()->create()->id,
            'selling_price' => 10.00,
            'cost_price' => 6.00,
            'current_stock' => 0,
        ]);

        $template = ServiceTemplate::factory()->create();
        BranchService::create([
            'branch_id' => $this->branch->id,
            'service_template_id' => $template->id,
            'base_commission_pct' => 10,
            'max_discount_pct' => 20,
            'is_active' => true,
        ]);
        $this->service = BranchService::where('branch_id', $this->branch->id)
            ->where('service_template_id', $template->id)
            ->firstOrFail();

        UserService::create([
            'user_id' => $this->employee->id,
            'branch_service_id' => $this->service->id,
            'commission_override_pct' => 10,
        ]);

        // A pending service invoice as the employee sends it — the payment method is passed or left
        // out.
        $this->serviceLines = [
            ['branch_service_id' => $this->service->id, 'qty' => 1, 'unit_price' => 10, 'discount_pct' => 0],
        ];
    });

    // ── The product invoice: the accountant, so the rule did not change ────────────────

    it('refuses a product invoice with no payment method', function () {
        $this->actingAs($this->accountant)
            ->post(route('pos.product.store'), [
                'status' => 'paid',
                'lines' => [
                    ['product_id' => $this->product->id, 'qty' => 1, 'unit_price' => 10, 'discount_pct' => 0],
                ],
            ])->assertSessionHasErrors('payment_method_id');

        $this->assertDatabaseCount('product_invoices', 0);
    });

    it('rejects a payment method that belongs to another branch', function () {
        $foreign = PaymentMethod::factory()->forBranches(Branch::factory()->create()->id)->create(['name' => 'طريقة فرع آخر']);

        $this->actingAs($this->accountant)
            ->post(route('pos.product.store'), [
                'status' => 'paid',
                'payment_method_id' => $foreign->id,
                'lines' => [
                    ['product_id' => $this->product->id, 'qty' => 1, 'unit_price' => 10, 'discount_pct' => 0],
                ],
            ])->assertSessionHasErrors('payment_method_id');

        $this->assertDatabaseCount('product_invoices', 0);
    });

    // ── Creating a service invoice ──────────────────────────────────────────

    it('lets an employee raise a due invoice with no payment method', function () {
        $this->actingAs($this->employee)
            ->post(route('pos.service.store'), [
                'status' => 'due',
                'lines' => $this->serviceLines,
            ])->assertRedirect(route('pos.service.create'));

        $invoice = ServiceInvoice::firstOrFail();

        expect($invoice->payment_method_id)->toBeNull()
            ->and($invoice->status)->toBe(InvoiceStatusEnum::DUE);
    });

    it('still binds the employee to a method his own branch can see', function () {
        // Being exempt from the requirement does not mean any id is accepted: another branch's
        // method is refused for them as it is for the accountant.
        $foreign = PaymentMethod::factory()->forBranches(Branch::factory()->create()->id)->create(['name' => 'طريقة فرع آخر']);

        $this->actingAs($this->employee)
            ->post(route('pos.service.store'), [
                'status' => 'due',
                'payment_method_id' => $foreign->id,
                'lines' => $this->serviceLines,
            ])->assertSessionHasErrors('payment_method_id');

        expect(ServiceInvoice::count())->toBe(0);
    });

    it('still demands one from a branch admin raising a due invoice', function () {
        // The branch manager can close the invoice themselves, so they are not exempt even if they
        // save it pending.
        $this->actingAs($this->branchAdmin)
            ->post(route('pos.service.store'), [
                'status' => 'due',
                'lines' => $this->serviceLines,
            ])->assertSessionHasErrors('payment_method_id');

        expect(ServiceInvoice::count())->toBe(0);
    });

    // ── Editing a pending service invoice ───────────────────────────────────

    it('lets the owning employee re-edit his invoice without one', function () {
        $invoice = employeeDueInvoice();

        $this->actingAs($this->employee)
            ->put(route('pos.service.update', $invoice), [
                'lines' => [
                    ['branch_service_id' => $this->service->id, 'qty' => 2, 'unit_price' => 10, 'discount_pct' => 0],
                ],
            ])->assertRedirect();

        expect($invoice->refresh()->payment_method_id)->toBeNull()
            ->and($invoice->lines()->first()->qty)->toBe(2);
    });

    it('refuses a reviewer edit that leaves the method unset', function () {
        // The rule follows whoever is editing now: the branch manager reviews in preparation for
        // approval, so it is required of them even if the invoice was saved without a method. (The
        // accountant does not open this screen at all — AccountantInvoiceScopeTest.)
        $invoice = employeeDueInvoice();

        $this->actingAs($this->branchAdmin)
            ->put(route('pos.service.update', $invoice), ['lines' => $this->serviceLines])
            ->assertSessionHasErrors('payment_method_id');

        $this->actingAs($this->branchAdmin)
            ->put(route('pos.service.update', $invoice), [
                'payment_method_id' => $this->cash->id,
                'lines' => $this->serviceLines,
            ])->assertRedirect();

        expect($invoice->refresh()->payment_method_id)->toBe($this->cash->id);
    });

    it('still accepts a method that was disabled after the invoice was raised', function () {
        $card = PaymentMethod::factory()->create(['name' => 'بطاقة']);
        $invoice = employeeDueInvoice(['payment_method_id' => $card->id]);

        $card->update(['is_active' => false]);

        // The edit does not stumble on a method disabled after the invoice was issued — it stays
        // accepted for that invoice alone.
        $this->actingAs($this->branchAdmin)
            ->put(route('pos.service.update', $invoice), [
                'payment_method_id' => $card->id,
                'lines' => [
                    ['branch_service_id' => $this->service->id, 'qty' => 2, 'unit_price' => 10, 'discount_pct' => 0],
                ],
            ])->assertRedirect();

        expect($invoice->refresh()->payment_method_id)->toBe($card->id)
            ->and($invoice->lines()->first()->qty)->toBe(2);
    });

    // ── Task 249: the method is kept from the deposit ───────────────────────

    it('opens the edit screen on the deposit method when the invoice carries none', function () {
        $card = PaymentMethod::factory()->create(['name' => 'بطاقة']);
        $invoice = employeeDueInvoice();
        $invoice->payments()->create(['branch_id' => $this->branch->id, 'payment_method_id' => $card->id, 'amount' => 5, 'paid_at' => now(), 'recorded_by' => $this->employee->id]);

        // Disabled after the deposit: it stays a button on the screen and accepted on save.
        $card->update(['is_active' => false]);

        $this->actingAs($this->branchAdmin)
            ->get(route('pos.service.edit', $invoice))
            ->assertInertia(fn ($page) => $page
                ->where('invoice.paymentMethodId', $card->id)
                ->where('paymentMethods', fn ($methods) => collect($methods)->contains('id', $card->id)));

        $this->actingAs($this->branchAdmin)
            ->put(route('pos.service.update', $invoice), [
                'payment_method_id' => $card->id,
                'lines' => $this->serviceLines,
            ])->assertRedirect()->assertSessionHasNoErrors();

        expect($invoice->refresh()->payment_method_id)->toBe($card->id);
    });

    it('does not ask again for the transfer receipt already on the deposit', function () {
        Storage::fake('local');
        $transfer = PaymentMethod::factory()->create(['name' => 'تحويل', 'requires_attachment' => true]);
        $invoice = employeeDueInvoice();
        $invoice->payments()
            ->create(['branch_id' => $this->branch->id, 'payment_method_id' => $transfer->id, 'amount' => 5, 'paid_at' => now(), 'recorded_by' => $this->employee->id])
            ->addMedia(UploadedFile::fake()->image('receipt.jpg'))->toMediaCollection(InvoicePayment::RECEIPT_COLLECTION);

        $this->actingAs($this->branchAdmin)
            ->get(route('pos.service.edit', $invoice))
            ->assertInertia(fn ($page) => $page->where('invoice.paymentMethodId', $transfer->id)->where('invoice.hasReceipt', true));

        $this->actingAs($this->branchAdmin)
            ->put(route('pos.service.update', $invoice), [
                'payment_method_id' => $transfer->id,
                'lines' => $this->serviceLines,
            ])->assertRedirect()->assertSessionHasNoErrors();
    });

    // ── The safety net: approval ──────────────────────────────────

    it('holds the accountant at approval until he names the method', function () {
        // This is what makes exempting the employee safe: the invoice does not close as paid
        // without a method.
        $invoice = employeeDueInvoice();

        $this->actingAs($this->accountant)
            ->patch(route('invoices.service.pay', $invoice))
            ->assertSessionHasErrors('payment_method_id');

        expect($invoice->refresh()->status)->toBe(InvoiceStatusEnum::DUE);

        $this->actingAs($this->accountant)
            ->patch(route('invoices.update-payment-method', ['type' => 'service', 'id' => $invoice->id]), [
                'payment_method_id' => $this->cash->id,
            ])->assertRedirect();

        $this->actingAs($this->accountant)
            ->patch(route('invoices.service.pay', $invoice))
            ->assertRedirect();

        expect($invoice->refresh()->status)->toBe(InvoiceStatusEnum::PAID)
            ->and($invoice->payment_method_id)->toBe($this->cash->id);
    });
});

/**
 * A pending service invoice the employee creates from the POS — without a payment method unless one
 * is passed.
 */
function employeeDueInvoice(array $overrides = []): ServiceInvoice
{
    test()->actingAs(test()->employee)
        ->post(route('pos.service.store'), array_merge([
            'status' => 'due',
            'lines' => test()->serviceLines,
        ], $overrides))->assertRedirect();

    return ServiceInvoice::latest('id')->firstOrFail();
}
