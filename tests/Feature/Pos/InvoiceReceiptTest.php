<?php

use App\Enums\Roles;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\PaymentMethod;
use App\Models\ServiceInvoice;
use App\Models\ServiceTemplate;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function receiptBranchService(int $branchId): BranchService
{
    $template = ServiceTemplate::factory()->create();

    BranchService::create([
        'branch_id' => $branchId,
        'service_template_id' => $template->id,
        'base_commission_pct' => 10,
        'max_discount_pct' => 20,
        'is_active' => true,
    ]);

    return BranchService::where('branch_id', $branchId)
        ->where('service_template_id', $template->id)
        ->firstOrFail();
}

function receiptPayload(int $serviceId, array $overrides = []): array
{
    return array_merge([
        'payment_method_id' => paymentMethodId(),
        'status' => 'due',
        'lines' => [
            ['branch_service_id' => $serviceId, 'qty' => 1, 'unit_price' => 100, 'discount_pct' => 0],
        ],
    ], $overrides);
}

describe('Invoice payment receipt', function () {
    beforeEach(function () {
        Storage::fake('local');
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);
        $this->actingAs($this->employee);

        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch->update(['owner_id' => $this->branchAdmin->id]);

        $this->service = receiptBranchService($this->branch->id);

        $this->transferMethod = PaymentMethod::factory()->requiresAttachment()->create();
        $this->cashMethod = PaymentMethod::factory()->create(['requires_attachment' => false]);
    });

    it('requires a receipt when the method mandates an attachment', function () {
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->transferMethod->id,
        ]))->assertSessionHasErrors('receipts');

        expect(ServiceInvoice::count())->toBe(0);
    });

    it('stores the receipt as media when a transfer method is used', function () {
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->transferMethod->id,
            'receipts' => [UploadedFile::fake()->image('transfer.jpg')],
        ]))->assertRedirect(route('pos.service.create'));

        $invoice = ServiceInvoice::firstOrFail();
        expect($invoice->hasReceipt())->toBeTrue()
            ->and($invoice->getFirstMedia('receipt')->disk)->toBe('local');
    });

    it('does not require a receipt for a non-attachment method', function () {
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->cashMethod->id,
        ]))->assertSessionDoesntHaveErrors('receipts');

        expect(ServiceInvoice::firstOrFail()->hasReceipt())->toBeFalse();
    });

    it('rejects a receipt with a disallowed mime type', function () {
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->transferMethod->id,
            'receipts' => [UploadedFile::fake()->create('virus.exe', 10, 'application/octet-stream')],
        ]))->assertSessionHasErrors('receipts.0');

        expect(ServiceInvoice::count())->toBe(0);
    });

    it('serves the stored receipt to the owning employee', function () {
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->transferMethod->id,
            'receipts' => [UploadedFile::fake()->image('transfer.jpg')],
        ]));

        $invoice = ServiceInvoice::firstOrFail();

        $this->get(route('invoices.receipt', ['type' => 'service', 'id' => $invoice->id]))
            ->assertOk();
    });

    it('forbids an employee from another branch from viewing the receipt', function () {
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->transferMethod->id,
            'receipts' => [UploadedFile::fake()->image('transfer.jpg')],
        ]));

        $invoice = ServiceInvoice::firstOrFail();

        $otherBranch = Branch::factory()->create();
        $intruder = User::factory()->create(['branch_id' => $otherBranch->id]);
        $intruder->addRole(Roles::EMPLOYEE->value);
        $this->actingAs($intruder);

        $this->get(route('invoices.receipt', ['type' => 'service', 'id' => $invoice->id]))
            ->assertForbidden();
    });

    it('lets a reviewer attach a receipt during review', function () {
        // Employee raises a DUE invoice with a cash method (no receipt yet).
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->cashMethod->id,
        ]));

        $invoice = ServiceInvoice::firstOrFail();
        expect($invoice->hasReceipt())->toBeFalse();

        $this->actingAs($this->branchAdmin)
            ->post(route('invoices.service.receipt', $invoice), [
                'receipts' => [UploadedFile::fake()->image('transfer.png')],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        expect($invoice->refresh()->hasReceipt())->toBeTrue();
    });

    /**
     * Switching the payment method was a way around the receipt rule: "bank transfer" is chosen
     * from the review screen without an attachment, then the invoice is approved. The request now
     * enforces it, and approval stays a safety net for earlier invoices.
     */
    it('refuses to switch to an attachment method without a receipt', function () {
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->cashMethod->id,
        ]));

        $invoice = ServiceInvoice::firstOrFail();

        $this->actingAs($this->branchAdmin)
            ->patch(route('invoices.update-payment-method', ['type' => 'service', 'id' => $invoice->id]), [
                'payment_method_id' => $this->transferMethod->id,
            ])
            ->assertSessionHasErrors('receipts');

        expect($invoice->refresh()->payment_method_id)->toBe($this->cashMethod->id);
    });

    it('switches the method and stores the receipt in one request', function () {
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->cashMethod->id,
        ]));

        $invoice = ServiceInvoice::firstOrFail();

        $this->actingAs($this->branchAdmin)
            ->patch(route('invoices.update-payment-method', ['type' => 'service', 'id' => $invoice->id]), [
                'payment_method_id' => $this->transferMethod->id,
                'receipts' => [UploadedFile::fake()->image('transfer.jpg')],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $invoice->refresh();

        expect($invoice->payment_method_id)->toBe($this->transferMethod->id)
            ->and($invoice->hasReceipt())->toBeTrue();
    });

    /**
     * The UI's own format: uploading a file through PATCH does not work in multipart, so the dialog
     * sends POST with `_method`. The test guards this wiring, not the logic alone.
     */
    it('accepts the browser method-spoofed multipart request', function () {
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->cashMethod->id,
        ]));

        $invoice = ServiceInvoice::firstOrFail();

        $this->actingAs($this->branchAdmin)
            ->post(route('invoices.update-payment-method', ['type' => 'service', 'id' => $invoice->id]), [
                '_method' => 'patch',
                'payment_method_id' => $this->transferMethod->id,
                'receipts' => [UploadedFile::fake()->image('transfer.jpg')],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $invoice->refresh();

        expect($invoice->payment_method_id)->toBe($this->transferMethod->id)
            ->and($invoice->hasReceipt())->toBeTrue();
    });

    it('does not ask again for a receipt the invoice already carries', function () {
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->transferMethod->id,
            'receipts' => [UploadedFile::fake()->image('transfer.jpg')],
        ]));

        $invoice = ServiceInvoice::firstOrFail();
        $other = PaymentMethod::factory()->requiresAttachment()->create();

        $this->actingAs($this->branchAdmin)
            ->patch(route('invoices.update-payment-method', ['type' => 'service', 'id' => $invoice->id]), [
                'payment_method_id' => $other->id,
            ])
            ->assertSessionHasNoErrors();

        expect($invoice->refresh()->payment_method_id)->toBe($other->id);
    });

    it('blocks approval of a transfer invoice that carries no receipt', function () {
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->cashMethod->id,
        ]));

        // An invoice from before the flag was turned on: its method now requires an attachment
        // retroactively.
        $invoice = ServiceInvoice::firstOrFail();
        $this->cashMethod->update(['requires_attachment' => true]);

        $this->actingAs($this->branchAdmin)
            ->patch(route('invoices.service.pay', $invoice))
            ->assertSessionHasErrors('receipts');

        expect($invoice->refresh()->status->value)->toBe('due');
    });

    it('approves once the receipt is attached', function () {
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->transferMethod->id,
            'receipts' => [UploadedFile::fake()->image('transfer.jpg')],
        ]));

        $invoice = ServiceInvoice::firstOrFail();

        $this->actingAs($this->branchAdmin)
            ->patch(route('invoices.service.pay', $invoice))
            ->assertSessionHasNoErrors();

        expect($invoice->refresh()->status->value)->toBe('paid');
    });

    // ── Task 229: up to 5 receipts, a new one is added, and deleting is for the manager alone ────

    it('stores several receipts, serves each by its id and adds new ones on top', function () {
        $files = fn (int $n) => array_map(fn ($i) => UploadedFile::fake()->image("transfer-{$i}.jpg"), range(1, $n));

        // Six ⇒ refused.
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->transferMethod->id,
            'receipts' => $files(6),
        ]))->assertSessionHasErrors('receipts');

        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->transferMethod->id,
            'receipts' => $files(2),
        ]))->assertSessionHasNoErrors();

        $invoice = ServiceInvoice::sole();
        $urls = $invoice->receiptUrls();
        expect($urls)->toHaveCount(2);
        $this->get($urls[0]['url'])->assertOk();
        $this->get($urls[1]['url'])->assertOk();

        // The id of a receipt from another invoice is not served from this one.
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->transferMethod->id,
            'receipts' => $files(1),
        ]));
        $other = ServiceInvoice::latest('id')->firstOrFail();
        $this->get(route('invoices.receipt', ['type' => 'service', 'id' => $other->id, 'media' => $urls[0]['id']]))
            ->assertNotFound();

        // Uploading during review adds and does not replace, and the total does not exceed five.
        $this->actingAs($this->branchAdmin)
            ->post(route('invoices.service.receipt', $invoice), ['receipts' => $files(3)])
            ->assertSessionHasNoErrors();
        expect($invoice->refresh()->getMedia('receipt'))->toHaveCount(5);

        $this->post(route('invoices.service.receipt', $invoice), ['receipts' => $files(1)])
            ->assertSessionHasErrors('receipts');
        expect($invoice->refresh()->getMedia('receipt'))->toHaveCount(5);
    });

    it('lets only a branch admin of the invoice branch delete one receipt', function () {
        $this->post(route('pos.service.store'), receiptPayload($this->service->id, [
            'payment_method_id' => $this->transferMethod->id,
            'receipts' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')],
        ]));
        $invoice = ServiceInvoice::sole();
        [$first, $second] = $invoice->getMedia('receipt')->all();

        // The employee owning the invoice does not delete.
        $this->delete(route('invoices.receipts.destroy', $first))->assertForbidden();

        // Another branch's manager does not see the invoice, so they do not delete from it.
        $stranger = User::factory()->create();
        $stranger->addRole(Roles::BRANCH_ADMIN->value);
        $strangerBranch = Branch::factory()->create(['owner_id' => $stranger->id]);
        $stranger->update(['branch_id' => $strangerBranch->id]);
        $this->actingAs($stranger)->delete(route('invoices.receipts.destroy', $first))->assertForbidden();

        $this->actingAs($this->branchAdmin)
            ->delete(route('invoices.receipts.destroy', $first))
            ->assertSessionHas('success');

        expect($invoice->refresh()->getMedia('receipt')->pluck('id')->all())->toBe([$second->id]);
        $this->assertDatabaseHas('activity_log', ['description' => 'receipt deleted', 'subject_id' => $invoice->id]);
    });
});
