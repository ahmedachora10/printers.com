<?php

use App\Enums\InvoiceStatusEnum;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\CommissionLedger;
use App\Models\InvoicePayment;
use App\Models\PaymentMethod;
use App\Models\ServiceInvoice;
use App\Models\User;
use App\Notifications\ServiceInvoiceReviewedNotification;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/**
 * The payments system: a deposit + later payments on a service invoice. The invoice becomes
 * "partially paid" as long as what was collected is less than the total, and closes as "paid" when
 * it is complete — which is when the points are counted. The commission is written once: at the
 * payment that reaches the limit of materials, commissions and VAT (Task 182), or on completion if
 * it came as a single payment.
 */
function paymentTestInvoice(array $overrides = [], float $commission = 10): ServiceInvoice
{
    $invoice = ServiceInvoice::create(array_merge([
        'invoice_number' => 'SINV-PAY-'.fake()->unique()->numerify('#####'),
        'branch_id' => test()->branch->id,
        'user_id' => test()->employee->id,
        'subtotal' => 100,
        'vat_pct' => 15,
        'vat_amount' => 15,
        'total_amount' => 115,
        'employee_commission' => $commission,
        'status' => InvoiceStatusEnum::DUE->value,
    ], $overrides));

    $invoice->lines()->create([
        'service_name' => 'خدمة اختبار',
        'qty' => 1,
        'unit_price' => 100,
        'discount_pct' => 0,
        'subtotal' => 100,
        'commission_pct' => 10,
        'commission_amount' => $commission,
    ]);

    return $invoice;
}

/**
 * Matching an amount in the Inertia payload: the value 40.0 is sent in JSON as 40, so a strict
 * comparison does not work — it is compared after rounding to two places.
 */
function money(float $expected): Closure
{
    return fn ($actual) => round((float) $actual, 2) === round($expected, 2);
}

/**
 * POST a payment on a service invoice. The payment method is mandatory on the server, so it is
 * filled by default with the cash method prepared in beforeEach unless the test passes another one
 * explicitly.
 */
function postPayment(ServiceInvoice $invoice, array $payload): TestResponse
{
    return test()->post(
        route('invoices.payments.store', ['type' => 'service', 'id' => $invoice->id]),
        array_merge(['payment_method_id' => test()->cash->id], $payload),
    );
}

describe('Invoice payments', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);

        $this->accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->accountant->addRole(Roles::ACCOUNTANT->value);

        // The payment method is mandatory on every payment, so the branch needs at least one active
        // method. "Bank transfer" requires a receipt and is used in the attachment tests.
        $this->cash = PaymentMethod::factory()->create(['is_active' => true, 'requires_attachment' => false]);
        $this->transfer = PaymentMethod::factory()->create(['is_active' => true, 'requires_attachment' => true]);

        $this->actingAs($this->accountant);
    });

    // ── Two payments completing the invoice ────────────────────────────────────

    it('settles the invoice on the second payment and writes the commission ledger once', function () {
        Notification::fake();
        $invoice = paymentTestInvoice();

        // The deposit: the invoice is partially paid, and its share of the commission is written
        // now (Task 191): 10 × 50 ÷ 115.
        postPayment($invoice, ['amount' => 50])->assertRedirect();

        $invoice->refresh();
        expect($invoice->status)->toBe(InvoiceStatusEnum::PARTIALLY_PAID)
            ->and($invoice->paid_at)->toBeNull()
            ->and($invoice->paidAmount())->toBe(50.0)
            ->and($invoice->remainingAmount())->toBe(65.0)
            ->and((float) CommissionLedger::sole()->amount)->toBe(4.35);

        // The remainder's payment: it closes the invoice and writes only the rest of the
        // commission.
        $this->travel(1)->days();
        postPayment($invoice, ['amount' => 65])->assertRedirect();

        $invoice->refresh();
        expect($invoice->status)->toBe(InvoiceStatusEnum::PAID)
            ->and($invoice->paidAmount())->toBe(115.0)
            ->and($invoice->remainingAmount())->toBe(0.0)
            ->and($invoice->payments()->count())->toBe(2);

        // Two rows for the only line — each payment's share — adding up to the full commission, not
        // twice.
        expect(CommissionLedger::pluck('amount')->map(fn ($a) => (float) $a)->all())->toBe([4.35, 5.65]);

        // The settlement date is the moment of the last payment, not the moment the invoice was
        // created.
        $lastPayment = $invoice->payments()->latest('paid_at')->first();
        expect($invoice->paid_at->toIso8601String())->toBe($lastPayment->paid_at->toIso8601String());

        Notification::assertSentTo($this->employee, ServiceInvoiceReviewedNotification::class);
    });

    // Task 166: a payment recorded with an earlier date ⇒ the commission is on its date, not on the
    // day it was entered.
    it('dates the commission by the settling payment, not by when it was entered', function () {
        $invoice = paymentTestInvoice();

        $collectedAt = now()->subMonth()->startOfDay()->addHours(10);
        postPayment($invoice, ['amount' => 115, 'paid_at' => $collectedAt->toDateTimeString()])->assertRedirect();

        expect(CommissionLedger::sole()->earned_at->toDateTimeString())->toBe($collectedAt->toDateTimeString());
    });

    // Task 191: a September deposit and an October completion ⇒ each one's share is in its month.
    it('dates each payment share of the commission by that payment', function () {
        $invoice = paymentTestInvoice();

        $depositAt = now()->subMonth()->startOfDay()->addHours(10);
        postPayment($invoice, ['amount' => 50, 'paid_at' => $depositAt->toDateTimeString()])->assertRedirect();
        postPayment($invoice, ['amount' => 65])->assertRedirect();

        expect($invoice->refresh()->status)->toBe(InvoiceStatusEnum::PAID)
            ->and(CommissionLedger::orderBy('id')->pluck('earned_at')->map->toDateTimeString()->all())
            ->toBe([$depositAt->toDateTimeString(), $invoice->paid_at->toDateTimeString()]);
    });

    it('refuses another payment once the invoice is settled, so nothing is written twice', function () {
        $invoice = paymentTestInvoice();

        postPayment($invoice, ['amount' => 115])->assertRedirect();
        expect($invoice->refresh()->status)->toBe(InvoiceStatusEnum::PAID)
            ->and(CommissionLedger::count())->toBe(1);

        // The first guard is the policy: a settled invoice accepts no collection at all.
        postPayment($invoice, ['amount' => 10])->assertForbidden();

        expect($invoice->refresh()->status)->toBe(InvoiceStatusEnum::PAID)
            ->and($invoice->payments()->count())->toBe(1)
            ->and(CommissionLedger::count())->toBe(1);
    });

    // ── An excess payment ────────────────────────────────────────────────

    it('rejects a payment that exceeds the remaining amount', function () {
        $invoice = paymentTestInvoice();
        postPayment($invoice, ['amount' => 100])->assertRedirect();

        postPayment($invoice, ['amount' => 20])
            ->assertSessionHasErrors(['amount' => 'المبلغ يتجاوز المتبقي على الفاتورة. المتبقي: 15.00 ر.س.']);

        $invoice->refresh();
        expect($invoice->status)->toBe(InvoiceStatusEnum::PARTIALLY_PAID)
            ->and($invoice->payments()->count())->toBe(1)
            ->and($invoice->paidAmount())->toBe(100.0);
    });

    it('rejects a payment of zero or less', function () {
        $invoice = paymentTestInvoice();

        postPayment($invoice, ['amount' => 0])->assertSessionHasErrors('amount');
        postPayment($invoice, ['amount' => -5])->assertSessionHasErrors('amount');

        expect(InvoicePayment::count())->toBe(0);
    });

    it('forbids an employee from recording a payment', function () {
        $invoice = paymentTestInvoice();

        $this->actingAs($this->employee);
        postPayment($invoice, ['amount' => 50])->assertForbidden();

        expect(InvoicePayment::count())->toBe(0);
    });

    it('refuses to approve a partially paid invoice outright', function () {
        $invoice = paymentTestInvoice();
        postPayment($invoice, ['amount' => 50])->assertRedirect();

        $this->from(route('invoices.index'))
            ->patch(route('invoices.service.pay', $invoice))
            ->assertSessionHasErrors('status');

        // The deposit's row alone (Task 182) — the refused approval writes nothing.
        expect($invoice->refresh()->status)->toBe(InvoiceStatusEnum::PARTIALLY_PAID)
            ->and(CommissionLedger::count())->toBe(1);
    });

    it('records the payment method of each instalment', function () {
        // The payment_methods table is general and carries no branch_id — branches activate what
        // they like from it.
        $cash = PaymentMethod::factory()->create(['is_active' => true]);
        $invoice = paymentTestInvoice();

        postPayment($invoice, ['amount' => 40, 'payment_method_id' => $cash->id, 'notes' => 'عربون نقداً'])
            ->assertRedirect();

        $payment = $invoice->payments()->first();
        expect($payment->payment_method_id)->toBe($cash->id)
            ->and($payment->notes)->toBe('عربون نقداً')
            ->and($payment->recorded_by)->toBe($this->accountant->id)
            ->and($payment->branch_id)->toBe($this->branch->id);
    });

    // ── The payment method is mandatory, and the transfer receipt (Task 38) ──────────────

    it('rejects a payment with no payment method', function () {
        $invoice = paymentTestInvoice();

        // A payment without a method drops out of the payment methods breakdown in reports — the
        // rule rejects it.
        $this->post(
            route('invoices.payments.store', ['type' => 'service', 'id' => $invoice->id]),
            ['amount' => 40],
        )->assertSessionHasErrors('payment_method_id');

        expect($invoice->payments()->count())->toBe(0);
    });

    it('rejects a payment method that the branch has not enabled', function () {
        $disabled = PaymentMethod::factory()->create(['is_active' => false]);
        $invoice = paymentTestInvoice();

        postPayment($invoice, ['amount' => 40, 'payment_method_id' => $disabled->id])
            ->assertSessionHasErrors('payment_method_id');

        expect($invoice->payments()->count())->toBe(0);
    });

    it('rejects a bank transfer with no receipt attached', function () {
        $invoice = paymentTestInvoice();

        postPayment($invoice, ['amount' => 40, 'payment_method_id' => $this->transfer->id])
            ->assertSessionHasErrors('receipts');

        expect($invoice->payments()->count())->toBe(0);
    });

    it('stores the receipt of a bank transfer and exposes it on the payment', function () {
        Storage::fake('local');
        $invoice = paymentTestInvoice();

        postPayment($invoice, [
            'amount' => 40,
            'payment_method_id' => $this->transfer->id,
            'receipts' => [UploadedFile::fake()->image('transfer.jpg')],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $payment = $invoice->payments()->firstOrFail();

        expect($payment->receipt())->not->toBeNull()
            ->and($payment->receiptUrl())->toBe(route('invoices.payments.receipt', ['payment' => $payment->id]));

        // The receipt is on the private disk and is served only from the permission-protected
        // route.
        $this->get($payment->receiptUrl())->assertOk();
    });

    it('keeps every receipt of a payment and serves each one (task 229)', function () {
        Storage::fake('local');
        $invoice = paymentTestInvoice();

        postPayment($invoice, [
            'amount' => 40,
            'payment_method_id' => $this->transfer->id,
            'receipts' => [UploadedFile::fake()->image('one.jpg'), UploadedFile::fake()->image('two.jpg')],
        ])->assertSessionHasNoErrors();

        $urls = $invoice->payments()->firstOrFail()->receiptUrls();

        expect($urls)->toHaveCount(2);
        $this->get($urls[1]['url'])->assertOk();
    });

    it('needs no receipt for a method that does not require one', function () {
        $invoice = paymentTestInvoice();

        postPayment($invoice, ['amount' => 40])->assertRedirect()->assertSessionHasNoErrors();

        expect($invoice->payments()->firstOrFail()->receipt())->toBeNull();
    });

    it('hides a payment receipt from staff of another branch', function () {
        Storage::fake('local');
        $invoice = paymentTestInvoice();

        postPayment($invoice, [
            'amount' => 40,
            'payment_method_id' => $this->transfer->id,
            'receipts' => [UploadedFile::fake()->image('transfer.jpg')],
        ])->assertRedirect();

        $payment = $invoice->payments()->firstOrFail();

        $outsider = User::factory()->create(['branch_id' => Branch::factory()->create()->id]);
        $outsider->addRole(Roles::ACCOUNTANT->value);

        $this->actingAs($outsider)->get($payment->receiptUrl())->assertForbidden();
    });

    // ── Appearing in the list and the reports ────────────────────────────────

    it('shows a deposited invoice as partially paid in the invoice list, with its remaining amount', function () {
        $invoice = paymentTestInvoice();
        postPayment($invoice, ['amount' => 40])->assertRedirect();

        $this->get(route('invoices.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('invoices/index')
                ->has('items.data', 1)
                ->where('items.data.0.status', 'partially_paid')
                ->where('items.data.0.statusLabel', 'مدفوعة جزئياً')
                ->where('items.data.0.paidAmount', money(40))
                ->where('items.data.0.remainingAmount', money(75)));
    });

    it('counts only the collected amount as realized revenue in the sales report', function () {
        $invoice = paymentTestInvoice();
        postPayment($invoice, ['amount' => 40])->assertRedirect();

        $this->get(route('reports.sales'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('reports/sales/index')
                // 40 collected out of 115 — not the full total.
                ->where('totals.total', money(40))
                ->where('totals.invoiceCount', 1)
                // The sub-figures are distributed by the payment's share: 100 × (40/115).
                ->where('totals.subtotal', money(34.78))
                ->where('totals.vat', money(5.22)));
    });

    it('reports the collected amount on the day the money came in', function () {
        $invoice = paymentTestInvoice();
        postPayment($invoice, ['amount' => 40])->assertRedirect();

        $this->get(route('reports.daily'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('reports/daily/index')
                ->where('totals.collected', money(40))
                // The total stays on accrual: the whole invoice including VAT (Task 58), not the
                // share of the payment received.
                ->where('totals.total', money(115)));
    });

    // ── The print sheet ──────────────────────────────────────────────

    it('prints a deposited invoice as a tax invoice carrying the branch tax number and the ZATCA QR', function () {
        $invoice = paymentTestInvoice();

        // Before any payment: a quotation stripped of the elements of a tax invoice.
        $this->get(route('invoices.print', ['type' => 'service', 'id' => $invoice->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('invoice.status', 'due')
                ->where('invoice.branch.taxNumber', null)
                ->where('zatcaQr', null));

        postPayment($invoice, ['amount' => 40])->assertRedirect();

        // The deposit is a payment: the sheet became a tax invoice with all its elements.
        $this->get(route('invoices.print', ['type' => 'service', 'id' => $invoice->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('invoices/print')
                ->where('invoice.status', 'partially_paid')
                ->where('invoice.branch.taxNumber', $this->branch->tax_number)
                ->whereNot('zatcaQr', null)
                ->where('invoice.paidAmount', money(40))
                ->where('invoice.paymentRemaining', money(75)));
    });

    it('encodes the whole invoice total in the ZATCA QR, not the collected deposit', function () {
        $invoice = paymentTestInvoice();
        postPayment($invoice, ['amount' => 40])->assertRedirect();

        $response = $this->get(route('invoices.print', ['type' => 'service', 'id' => $invoice->id]));
        $tlv = base64_decode($response->viewData('page')['props']['zatcaQr']);

        // The invoice is due at its full value with the VAT on all of it — not on what was
        // received.
        expect($tlv)->toContain('115.00')
            ->and($tlv)->toContain('15.00')
            ->and($tlv)->not->toContain('40.00');
    });

    it('prints the deposit and the remaining amount on the POS receipt', function () {
        $invoice = paymentTestInvoice();
        postPayment($invoice, ['amount' => 40])->assertRedirect();

        // The POS sheet is reserved for whoever issues invoices, not for the accountant who
        // recorded the payment.
        $this->actingAs($this->employee)
            ->get(route('pos.service.print', $invoice))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('pos/service/print')
                ->where('invoice.status', 'partially_paid')
                ->where('invoice.hasPayments', true)
                ->where('invoice.paidAmount', money(40))
                ->where('invoice.paymentRemaining', money(75))
                ->where('branch.taxNumber', $this->branch->tax_number));
    });

    it('shows the payments and the remaining amount on the invoice page', function () {
        $invoice = paymentTestInvoice();
        postPayment($invoice, ['amount' => 40])->assertRedirect();

        $this->get(route('invoices.show', ['type' => 'service', 'id' => $invoice->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('invoices/show')
                ->where('invoice.paidAmount', money(40))
                ->where('invoice.paymentRemaining', money(75))
                ->where('invoice.canRecordPayment', true)
                ->has('invoice.payments', 1)
                ->where('invoice.payments.0.amount', money(40)));
    });
});
