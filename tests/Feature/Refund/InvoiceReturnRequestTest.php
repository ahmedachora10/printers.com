<?php

use App\Enums\InvoiceStatusEnum;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\CommissionLedger;
use App\Models\InvoiceReturnRequest;
use App\Models\PaymentMethod;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceLine;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/** A paid service invoice (1150 inclusive) of the employee, with an unpaid commission of 100. */
function paidInvoiceForReturnRequest(Branch $branch, User $employee): ServiceInvoice
{
    $invoice = ServiceInvoice::create([
        'invoice_number' => 'SINV-RR-00001',
        'branch_id' => $branch->id,
        'user_id' => $employee->id,
        'subtotal' => 1000,
        'vat_pct' => 15,
        'vat_amount' => 150,
        'total_amount' => 1150,
        'employee_commission' => 100,
        'status' => InvoiceStatusEnum::PAID,
        'paid_at' => now(),
    ]);

    $line = $invoice->lines()->create([
        'branch_service_id' => null,
        'service_name' => 'طباعة',
        'qty' => 1,
        'unit_price' => 1000,
        'discount_pct' => 0,
        'subtotal' => 1000,
        'commission_pct' => 10,
        'commission_amount' => 100,
    ]);

    CommissionLedger::create([
        'user_id' => $employee->id,
        'branch_id' => $branch->id,
        'invoice_line_id' => $line->id,
        'invoice_line_type' => ServiceInvoiceLine::class,
        'amount' => 100,
        'earned_at' => now(),
    ]);

    return $invoice->fresh();
}

describe('طلبات الاسترجاع (تاسك 135)', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch = Branch::factory()->create(['owner_id' => $this->admin->id]);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);

        $this->accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->accountant->addRole(Roles::ACCOUNTANT->value);

        $this->invoice = paidInvoiceForReturnRequest($this->branch, $this->employee);
        $this->method = paymentMethodId($this->branch->id);
    });

    function raiseReturnRequest(): InvoiceReturnRequest
    {
        test()->actingAs(test()->employee)
            ->post(route('pos.service.return', test()->invoice), ['reason' => 'العميل غيّر رأيه'])
            ->assertSessionHasNoErrors();

        return InvoiceReturnRequest::sole();
    }

    it('raises a request instead of returning, and notifies the approvers', function () {
        $request = raiseReturnRequest();

        expect($request->status->value)->toBe('pending')
            ->and($request->reason)->toBe('العميل غيّر رأيه')
            ->and($this->invoice->refresh()->status)->toBe(InvoiceStatusEnum::PAID)
            ->and(Refund::count())->toBe(0)
            ->and((float) CommissionLedger::sum('amount'))->toBe(100.00)
            ->and($this->admin->notifications()->count())->toBe(1)
            ->and($this->accountant->notifications()->count())->toBe(1);
    });

    it('refuses a second open request on the same invoice', function () {
        raiseReturnRequest();

        $this->post(route('pos.service.return', $this->invoice))->assertForbidden();

        expect(InvoiceReturnRequest::count())->toBe(1);
    });

    it('lets the accountant approve with a refund method, returning the invoice once', function () {
        $request = raiseReturnRequest();

        $this->actingAs($this->accountant)
            ->post(route('refunds.requests.approve', $request), ['payment_method_id' => $this->method])
            ->assertSessionHasNoErrors();

        $request->refresh();
        $refund = Refund::sole();

        expect($this->invoice->refresh()->status)->toBe(InvoiceStatusEnum::RETURNED)
            ->and($request->status->value)->toBe('completed')
            ->and($request->decided_by)->toBe($this->accountant->id)
            ->and($request->refund_id)->toBe($refund->id)
            ->and((float) $refund->amount)->toBe(1150.00)
            ->and($refund->payment_method_id)->toBe($this->method)
            ->and($refund->reason)->toBe('العميل غيّر رأيه')
            ->and((float) CommissionLedger::sum('amount'))->toBe(0.00)
            ->and($this->employee->notifications()->count())->toBe(1);

        // No second approval for a completed request.
        $this->post(route('refunds.requests.approve', $request), ['payment_method_id' => $this->method])
            ->assertSessionHasErrors('status');
        expect(Refund::count())->toBe(1);
    });

    it('lets the accountant approve a partial amount, keeping the invoice paid and closing the request', function () {
        $request = raiseReturnRequest();

        $this->actingAs($this->accountant)
            ->post(route('refunds.requests.approve', $request), ['payment_method_id' => $this->method, 'amount' => 575])
            ->assertSessionHasNoErrors();

        $refund = Refund::sole();

        expect($this->invoice->refresh()->status)->toBe(InvoiceStatusEnum::PAID)
            ->and($request->refresh()->status->value)->toBe('completed')
            ->and($request->refund_id)->toBe($refund->id)
            ->and((float) $refund->amount)->toBe(575.00)
            ->and($refund->user_id)->toBe($this->accountant->id)
            ->and((float) CommissionLedger::sum('amount'))->toBe(50.00);
    });

    it('refuses a partial amount above what was collected', function () {
        $request = raiseReturnRequest();

        $this->actingAs($this->accountant)
            ->post(route('refunds.requests.approve', $request), ['payment_method_id' => $this->method, 'amount' => 1150.01])
            ->assertSessionHasErrors('amount');

        expect($request->refresh()->status->value)->toBe('pending')
            ->and(Refund::count())->toBe(0);
    });

    it('requires the refund method on approval', function () {
        $request = raiseReturnRequest();

        $this->actingAs($this->admin)
            ->post(route('refunds.requests.approve', $request))
            ->assertSessionHasErrors('payment_method_id');

        expect($request->refresh()->status->value)->toBe('pending')
            ->and($this->invoice->refresh()->status)->toBe(InvoiceStatusEnum::PAID);
    });

    it('rejects with a reason that reaches the employee and leaves the invoice untouched', function () {
        $request = raiseReturnRequest();

        $this->actingAs($this->admin)
            ->post(route('refunds.requests.reject', $request), ['rejection_reason' => 'العمل سُلِّم'])
            ->assertSessionHasNoErrors();

        expect($request->refresh()->status->value)->toBe('rejected')
            ->and($request->rejection_reason)->toBe('العمل سُلِّم')
            ->and($this->invoice->refresh()->status)->toBe(InvoiceStatusEnum::PAID)
            ->and(Refund::count())->toBe(0)
            ->and($this->employee->notifications()->sole()->data['body'])->toContain('العمل سُلِّم');

        // After a rejection the employee can raise a new request.
        $this->actingAs($this->employee)->post(route('pos.service.return', $this->invoice))->assertSessionHasNoErrors();
        expect(InvoiceReturnRequest::count())->toBe(2);
    });

    it('keeps the employee, the auditor and other branches from deciding', function () {
        $request = raiseReturnRequest();

        $this->actingAs($this->employee)
            ->post(route('refunds.requests.approve', $request), ['payment_method_id' => $this->method])
            ->assertForbidden();

        $auditor = User::factory()->create(['branch_id' => $this->branch->id]);
        $auditor->addRole(Roles::AUDITOR->value);
        $this->actingAs($auditor)->get(route('refunds.requests.index'))->assertOk();
        $this->actingAs($auditor)
            ->post(route('refunds.requests.reject', $request), ['rejection_reason' => 'x'])
            ->assertForbidden();

        $otherAccountant = User::factory()->create(['branch_id' => Branch::factory()->create()->id]);
        $otherAccountant->addRole(Roles::ACCOUNTANT->value);
        $this->actingAs($otherAccountant)
            ->post(route('refunds.requests.approve', $request), ['payment_method_id' => $this->method])
            ->assertForbidden();

        expect($request->refresh()->status->value)->toBe('pending');
    });

    it('lists the branch requests with the approve action for the accountant', function () {
        raiseReturnRequest();

        $this->actingAs($this->accountant)
            ->get(route('refunds.requests.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('refunds/requests')
                ->where('items.data.0.invoiceNumber', 'SINV-RR-00001')
                ->where('items.data.0.amount', 1150)
                ->where('items.data.0.canDecide', true));
    });

    it('lets the accountant decide the request from the invoice page itself (task 185)', function () {
        $request = raiseReturnRequest();
        $invoiceUrl = route('invoices.show', ['type' => 'service', 'id' => $this->invoice->id]);

        $this->actingAs($this->employee)
            ->get($invoiceUrl)
            ->assertInertia(fn ($page) => $page->where('invoice.returnRequest.canDecide', false));

        $this->actingAs($this->accountant)
            ->get($invoiceUrl)
            ->assertInertia(fn ($page) => $page
                ->where('invoice.returnRequest.id', $request->id)
                ->where('invoice.returnRequest.amount', 1150)
                ->where('invoice.returnRequest.canDecide', true));

        $this->from($invoiceUrl)
            ->post(route('refunds.requests.approve', $request), ['payment_method_id' => $this->method])
            ->assertRedirect($invoiceUrl);

        expect($request->refresh()->status->value)->toBe('completed');
    });

    it('still returns an uncollected due invoice straight away', function () {
        $this->invoice->update(['status' => InvoiceStatusEnum::DUE, 'paid_at' => null]);

        $this->actingAs($this->employee)
            ->post(route('pos.service.return', $this->invoice))
            ->assertRedirect(route('invoices.index'));

        expect($this->invoice->refresh()->status)->toBe(InvoiceStatusEnum::RETURNED)
            ->and(InvoiceReturnRequest::count())->toBe(0);
    });
});

describe('إيصال تحويل المرتجع (تاسك 213)', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('local');

        $this->admin = User::factory()->create();
        $this->admin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch = Branch::factory()->create(['owner_id' => $this->admin->id]);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);

        $this->accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->accountant->addRole(Roles::ACCOUNTANT->value);

        $this->invoice = paidInvoiceForReturnRequest($this->branch, $this->employee);
        $this->cash = PaymentMethod::factory()->create(['is_active' => true, 'requires_attachment' => false]);
        $this->transfer = PaymentMethod::factory()->create(['is_active' => true, 'requires_attachment' => true]);

        $this->actingAs($this->employee)
            ->post(route('pos.service.return', $this->invoice), ['reason' => 'العميل غيّر رأيه'])
            ->assertSessionHasNoErrors();
        $this->request = InvoiceReturnRequest::sole();
    });

    it('requires the receipt when approving by a transfer method, and keeps the request pending without it', function () {
        $this->actingAs($this->accountant)
            ->post(route('refunds.requests.approve', $this->request), ['payment_method_id' => $this->transfer->id])
            ->assertSessionHasErrors(['receipts' => 'يجب إرفاق إيصال التحويل للطريقة المحددة.']);

        expect($this->request->refresh()->status->value)->toBe('pending')
            ->and(Refund::count())->toBe(0);
    });

    it('attaches every receipt to the refund and lists them (task 229)', function () {
        $this->actingAs($this->accountant)
            ->post(route('refunds.requests.approve', $this->request), [
                'payment_method_id' => $this->transfer->id,
                'receipts' => [UploadedFile::fake()->image('one.jpg'), UploadedFile::fake()->image('two.jpg')],
            ])
            ->assertSessionHasNoErrors();

        expect(Refund::sole()->getMedia(Refund::RECEIPT_COLLECTION))->toHaveCount(2);
        $this->get(route('refunds.index'))->assertInertia(fn ($page) => $page->has('items.data.0.receipts', 2));
    });

    it('attaches the receipt to the refund of a full and of a partial approval', function (?float $amount) {
        $this->actingAs($this->accountant)
            ->post(route('refunds.requests.approve', $this->request), array_filter([
                'payment_method_id' => $this->transfer->id,
                'amount' => $amount,
                'receipts' => [UploadedFile::fake()->image('transfer.jpg')],
            ]))
            ->assertSessionHasNoErrors();

        $refund = Refund::sole();
        expect($refund->getFirstMedia(Refund::RECEIPT_COLLECTION))->not->toBeNull()
            ->and($this->request->refresh()->refund_id)->toBe($refund->id);

        $this->get(route('refunds.receipt', $refund))->assertOk();
        $this->get(route('refunds.index'))
            ->assertInertia(fn ($page) => $page->where('items.data.0.receipts.0.url', $refund->receiptUrls()[0]['url']));
    })->with([
        'full' => [null],
        'partial' => [500.0],
    ]);

    it('approves by cash without a receipt', function () {
        $this->actingAs($this->accountant)
            ->post(route('refunds.requests.approve', $this->request), ['payment_method_id' => $this->cash->id])
            ->assertSessionHasNoErrors();

        expect(Refund::sole()->receiptUrl())->toBeNull();
    });

    it('requires and stores the receipt on a refund created by the branch admin', function () {
        $data = [
            'source_type' => 'service',
            'invoice_id' => $this->invoice->id,
            'amount' => 100,
            'reason' => 'خطأ في الطباعة',
            'payment_method_id' => $this->transfer->id,
        ];

        $this->actingAs($this->admin)->post(route('refunds.store'), $data)->assertSessionHasErrors('receipts');
        expect(Refund::count())->toBe(0);

        $this->post(route('refunds.store'), [...$data, 'receipts' => [UploadedFile::fake()->image('transfer.png')]])
            ->assertSessionHasNoErrors();

        expect(Refund::sole()->getFirstMedia(Refund::RECEIPT_COLLECTION))->not->toBeNull();
    });

    it('keeps the receipt from another branch', function () {
        $this->actingAs($this->accountant)->post(route('refunds.requests.approve', $this->request), [
            'payment_method_id' => $this->transfer->id,
            'receipts' => [UploadedFile::fake()->image('transfer.jpg')],
        ]);

        $outsider = User::factory()->create(['branch_id' => Branch::factory()->create()->id]);
        $outsider->addRole(Roles::ACCOUNTANT->value);

        $this->actingAs($outsider)->get(route('refunds.receipt', Refund::sole()))->assertForbidden();
    });
});
