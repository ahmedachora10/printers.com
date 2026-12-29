<?php

use App\Actions\ServiceInvoice\ReturnServiceInvoiceAction;
use App\Enums\AgentDiscountModeEnum;
use App\Enums\CustomerTierEnum;
use App\Enums\CustomerTypeEnum;
use App\Enums\LoyaltyTransactionTypeEnum;
use App\Enums\Roles;
use App\Enums\StockMovementTypeEnum;
use App\Models\AgentPayment;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\BranchServiceMaterial;
use App\Models\CommissionLedger;
use App\Models\Customer;
use App\Models\LoyaltyConfig;
use App\Models\LoyaltyTransaction;
use App\Models\Product;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceAgent;
use App\Models\ServiceTemplate;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\UserService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function makeEditService(): BranchService
{
    $template = ServiceTemplate::factory()->create();

    BranchService::create([
        'branch_id' => test()->branch->id,
        'service_template_id' => $template->id,
        'base_commission_pct' => 10,
        'max_discount_pct' => 20,
        'is_active' => true,
    ]);

    return BranchService::where('branch_id', test()->branch->id)
        ->where('service_template_id', $template->id)
        ->firstOrFail();
}

/**
 * Create a DUE invoice owned by the acting employee through the real POS flow.
 */
function makeOwnedDueInvoice(array $lineOverrides = []): ServiceInvoice
{
    $line = array_merge(
        ['branch_service_id' => test()->service->id, 'qty' => 3, 'unit_price' => 10, 'discount_pct' => 0],
        $lineOverrides,
    );

    test()->post(route('pos.service.store'), [
        'status' => 'due',
        'payment_method_id' => paymentMethodId(),
        'lines' => [$line],
    ]);

    return ServiceInvoice::latest('id')->firstOrFail();
}

describe('Service invoice edit/return', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branch = Branch::factory()->create(['vat_rate_override' => 15.00]);

        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);

        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch->update(['owner_id' => $this->branchAdmin->id]);

        $this->service = makeEditService();
        UserService::create([
            'user_id' => $this->employee->id,
            'branch_service_id' => $this->service->id,
            'commission_override_pct' => 10,
        ]);

        $this->actingAs($this->employee);
    });

    // ---- Edit -------------------------------------------------------------

    it('lets the owner employee open the edit screen for a due invoice', function () {
        $invoice = makeOwnedDueInvoice();

        $this->get(route('pos.service.edit', $invoice))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('pos/service/index')
                ->where('invoice.id', $invoice->id)
                ->where('invoice.invoiceNumber', $invoice->invoice_number)
                ->has('invoice.lines', 1));
    });

    it('updates a due invoice in place, keeping its number and recomputing commission', function () {
        $invoice = makeOwnedDueInvoice(); // subtotal 30, commission 3
        $number = $invoice->invoice_number;

        $this->put(route('pos.service.update', $invoice), [
            'payment_method_id' => paymentMethodId(),
            'lines' => [
                ['branch_service_id' => $this->service->id, 'qty' => 5, 'unit_price' => 10, 'discount_pct' => 0],
            ],
        ])->assertRedirect(route('invoices.show', ['type' => 'service', 'id' => $invoice->id]))
            ->assertSessionHas('success');

        $invoice->refresh();

        expect($invoice->invoice_number)->toBe($number)
            ->and($invoice->status->value)->toBe('due')
            ->and((float) $invoice->subtotal)->toBe(50.00)
            // Net of VAT 50 / 1.15 = 43.48, at 10% = 4.35.
            ->and((float) $invoice->employee_commission)->toBe(4.35)
            // The price includes VAT, so the total is the subtotal itself.
            ->and((float) $invoice->total_amount)->toBe(50.00)
            ->and($invoice->lines()->count())->toBe(1);

        // A due invoice carries no ledger yet; approving it writes the recomputed
        // commission (4.35, not the original 2.61) to the immutable ledger.
        expect(CommissionLedger::count())->toBe(0);

        $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));

        expect((float) CommissionLedger::where('user_id', $this->employee->id)->sum('amount'))->toBe(4.35);
    });

    it('forbids the employee editing a paid invoice', function () {
        $invoice = makeOwnedDueInvoice();
        $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));
        $this->actingAs($this->employee);

        $this->get(route('pos.service.edit', $invoice))->assertForbidden();
        $this->put(route('pos.service.update', $invoice), [
            'payment_method_id' => paymentMethodId(),
            'lines' => [['branch_service_id' => $this->service->id, 'qty' => 1, 'unit_price' => 10]],
        ])->assertForbidden();
    });

    // ---- Edit after approval (branch admin / super admin) -----------------

    it('lets the branch admin edit a paid invoice, rewriting its commission in the same period', function () {
        $invoice = makeOwnedDueInvoice(); // 30 → commission 2.61
        $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));
        $paidAt = $invoice->refresh()->paid_at;

        $this->travel(40)->days();

        $this->get(route('pos.service.edit', $invoice))->assertOk();
        $this->put(route('pos.service.update', $invoice), [
            'payment_method_id' => $invoice->payment_method_id,
            'lines' => [['branch_service_id' => $this->service->id, 'qty' => 5, 'unit_price' => 10, 'discount_pct' => 0]],
        ])->assertSessionHasNoErrors();

        $invoice->refresh();

        expect($invoice->status->value)->toBe('paid')
            ->and($invoice->paid_at->equalTo($paidAt))->toBeTrue()
            ->and((float) $invoice->total_amount)->toBe(50.00)
            ->and((float) CommissionLedger::where('user_id', $this->employee->id)->sum('amount'))->toBe(4.35)
            // The original, its reversal and the new one are all in the approval month, not the
            // edit month.
            ->and(CommissionLedger::pluck('earned_at')->every(fn ($at) => $at->equalTo($paidAt)))->toBeTrue();
    });

    it('lets the branch admin switch a paid line to another service: its commission, a reversing entry, its materials', function () {
        // Task 248.
        $product = Product::factory()->create(['branch_id' => $this->branch->id, 'cost_price' => 0]);
        StockMovement::factory()->create([
            'product_id' => $product->id, 'branch_id' => $this->branch->id,
            'type' => StockMovementTypeEnum::OPENING_STOCK, 'qty' => 100, 'created_by' => $this->branchAdmin->id,
        ]);
        $other = makeEditService();
        BranchServiceMaterial::create(['branch_service_id' => $other->id, 'product_id' => $product->id, 'qty_per_unit' => 1, 'waste_pct' => 0]);
        UserService::create(['user_id' => $this->employee->id, 'branch_service_id' => $other->id, 'commission_override_pct' => 20]);

        $invoice = makeOwnedDueInvoice(); // 30 → commission 2.61
        $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));

        $this->put(route('pos.service.update', $invoice), [
            'payment_method_id' => $invoice->refresh()->payment_method_id,
            'lines' => [['branch_service_id' => $other->id, 'qty' => 3, 'unit_price' => 10, 'discount_pct' => 0]],
        ])->assertSessionHasNoErrors();

        $line = $invoice->lines()->sole();

        expect($line->branch_service_id)->toBe($other->id)
            ->and((float) $line->commission_pct)->toBe(20.0)
            // 30 / 1.15 = 26.09 × 20%.
            ->and((float) CommissionLedger::where('user_id', $this->employee->id)->sum('amount'))->toBe(5.22)
            // The original is not modified: it is reversed with a negative entry.
            ->and(CommissionLedger::where('amount', -2.61)->exists())->toBeTrue()
            ->and((float) StockMovement::where('product_id', $product->id)->sum('qty'))->toBe(97.0);
    });

    it('puts back and redraws the materials on every edit, so a later return balances to zero', function () {
        $product = Product::factory()->create(['branch_id' => $this->branch->id, 'cost_price' => 4]);
        StockMovement::factory()->create([
            'product_id' => $product->id,
            'branch_id' => $this->branch->id,
            'type' => StockMovementTypeEnum::OPENING_STOCK,
            'qty' => 100,
            'created_by' => $this->branchAdmin->id,
        ]);
        BranchServiceMaterial::create(['branch_service_id' => $this->service->id, 'product_id' => $product->id, 'qty_per_unit' => 1, 'waste_pct' => 0]);
        $stock = fn () => (float) StockMovement::where('product_id', $product->id)->sum('qty');

        $invoice = makeOwnedDueInvoice(); // qty 3
        $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));
        expect($stock())->toBe(97.0);

        foreach ([5 => 95.0, 2 => 98.0] as $qty => $expected) {
            $this->put(route('pos.service.update', $invoice), [
                'payment_method_id' => $invoice->payment_method_id,
                'lines' => [['branch_service_id' => $this->service->id, 'qty' => $qty, 'unit_price' => 10, 'discount_pct' => 0]],
            ])->assertSessionHasNoErrors();

            expect($stock())->toBe($expected);
        }

        app(ReturnServiceInvoiceAction::class)->handle($invoice->refresh(), $this->branchAdmin, null, $invoice->payment_method_id);

        expect($stock())->toBe(100.0);
    });

    it('settles instalments against the new total: completes a partial invoice, then books a difference', function () {
        $invoice = makeOwnedDueInvoice(); // 30
        $this->actingAs($this->branchAdmin)->post(
            route('invoices.payments.store', ['type' => 'service', 'id' => $invoice->id]),
            ['amount' => 10, 'payment_method_id' => paymentMethodId()],
        )->assertSessionHasNoErrors();
        expect($invoice->refresh()->status->value)->toBe('partially_paid');

        $edit = fn (float $unitPrice) => $this->put(route('pos.service.update', $invoice), [
            'payment_method_id' => paymentMethodId(),
            'lines' => [['branch_service_id' => $this->service->id, 'qty' => 1, 'unit_price' => $unitPrice, 'discount_pct' => 0]],
        ]);

        // Below what was collected: refused.
        $edit(5)->assertSessionHasErrors('lines');

        // Equals what was collected: settlement is complete and the commission was written (10 /
        // 1.15 × 10% = 0.87).
        $edit(10)->assertSessionHasNoErrors();
        $invoice->refresh();
        expect($invoice->status->value)->toBe('paid')
            ->and((float) CommissionLedger::sum('amount'))->toBe(0.87);

        // Paid by payments, then its total increased: a settlement payment for the difference.
        $edit(20)->assertSessionHasNoErrors();
        $invoice->refresh();
        expect($invoice->paidAmount())->toBe(20.0)
            ->and($invoice->payments()->count())->toBe(2)
            ->and((float) CommissionLedger::sum('amount'))->toBe(1.74);
    });

    it('refuses to edit an invoice whose commission was already paid out', function () {
        $invoice = makeOwnedDueInvoice();
        $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));
        DB::table('commission_ledger')->update(['paid_at' => now()]);

        $this->put(route('pos.service.update', $invoice), [
            'payment_method_id' => $invoice->payment_method_id,
            'lines' => [['branch_service_id' => $this->service->id, 'qty' => 5, 'unit_price' => 10, 'discount_pct' => 0]],
        ])->assertSessionHasErrors('invoice');

        expect((float) $invoice->refresh()->total_amount)->toBe(30.00);
    });

    it('forbids an employee from editing another employee\'s invoice', function () {
        $invoice = makeOwnedDueInvoice();

        $other = User::factory()->create(['branch_id' => $this->branch->id]);
        $other->addRole(Roles::EMPLOYEE->value);

        $this->actingAs($other)->get(route('pos.service.edit', $invoice))->assertForbidden();
    });

    it('refuses to attach a customer from another branch on edit', function () {
        $invoice = makeOwnedDueInvoice();
        $foreign = Customer::factory()->create(['branch_id' => Branch::factory()->create()->id]);

        $this->put(route('pos.service.update', $invoice), [
            'customer_id' => $foreign->id,
            'lines' => [['branch_service_id' => $this->service->id, 'qty' => 1, 'unit_price' => 10]],
        ])->assertSessionHasErrors('customer_id');

        expect($invoice->refresh()->customer_id)->toBeNull();
    });

    it('keeps accepting the customer the invoice already carries', function () {
        $invoice = makeOwnedDueInvoice();
        $legacy = Customer::factory()->create(['branch_id' => Branch::factory()->create()->id]);
        $invoice->update(['customer_id' => $legacy->id]);

        $this->put(route('pos.service.update', $invoice), [
            'customer_id' => $legacy->id,
            'lines' => [['branch_service_id' => $this->service->id, 'qty' => 1, 'unit_price' => 10]],
        ])->assertSessionHasNoErrors();
    });

    // ---- Task 70: the reviewer corrects before approval -----------------------------

    it('lets a branch admin edit a due invoice raised by an employee in their branch', function () {
        // The service carries materials at 5 per unit — and this is exactly what the employee may
        // not change.
        $this->service->update(['has_materials' => true, 'materials_cost' => 5]);

        $invoice = makeOwnedDueInvoice(); // 3 × 10 = 30 including VAT ← net 26.09, materials 15

        expect((float) $invoice->lines()->firstOrFail()->commission_amount)->toEqual(1.11);

        $this->actingAs($this->branchAdmin)
            ->put(route('pos.service.update', $invoice), [
                'payment_method_id' => paymentMethodId(),
                'lines' => [[
                    'branch_service_id' => $this->service->id,
                    'qty' => 3,
                    'unit_price' => 10,
                    'discount_pct' => 0,
                    'has_materials' => true,
                    'materials_cost' => 2,
                ]],
            ])->assertRedirect(route('invoices.show', ['type' => 'service', 'id' => $invoice->id]));

        $invoice->refresh();
        $line = $invoice->lines()->firstOrFail();

        // The materials dropped to 6, so the commission base is 20.09 and at 10% = 2.01 — and the
        // invoice stays the employee's and pending: an edit is not an approval.
        expect((float) $line->materials_cost)->toEqual(2.00)
            ->and((float) $line->commission_amount)->toEqual(2.01)
            ->and((float) $invoice->employee_commission)->toEqual(2.01)
            ->and($invoice->user_id)->toBe($this->employee->id)
            ->and($invoice->status->value)->toBe('due');

        // On approval the corrected figure is written for the employee, not for whoever edited.
        $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice->refresh())));

        expect((float) CommissionLedger::where('user_id', $this->employee->id)->sum('amount'))->toEqual(2.01)
            ->and(CommissionLedger::where('user_id', $this->branchAdmin->id)->count())->toBe(0);
    });

    it('refuses an accountant the edit screen of an employee invoice', function () {
        // The accountant reviews the money, not the work: the customer's data and the payment
        // method from their two routes, while a service, a price or a material cost is not theirs.
        $invoice = makeOwnedDueInvoice();

        $accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $accountant->addRole(Roles::ACCOUNTANT->value);

        $this->actingAs($accountant)->get(route('pos.service.edit', $invoice))->assertForbidden();
        $this->actingAs($accountant)->put(route('pos.service.update', $invoice), [
            'payment_method_id' => paymentMethodId(),
            'lines' => [['branch_service_id' => $this->service->id, 'qty' => 9, 'unit_price' => 999]],
        ])->assertForbidden();

        expect((float) $invoice->refresh()->total_amount)->toBe(30.00);
    });

    it('lets a branch admin in the branch edit a due invoice', function () {
        $invoice = makeOwnedDueInvoice();

        $this->actingAs($this->branchAdmin)
            ->get(route('pos.service.edit', $invoice))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('pos/service/index')
                ->where('invoice.id', $invoice->id)
                ->where('invoice.isOwn', false)
                ->where('invoice.employeeName', $this->employee->name));
    });

    it('seeds a reviewer edit screen with the invoice owner commission rate', function () {
        $invoice = makeOwnedDueInvoice();

        // The branch manager has no user_services row at all; if the percentage were read through
        // it, it would show as zero on the screen while the server computes 10% on save.
        $this->actingAs($this->branchAdmin)
            ->get(route('pos.service.edit', $invoice))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('services.0.baseCommissionPct', 10)
                ->where('invoice.lines.0.baseCommissionPct', 10));
    });

    it('forbids a reviewer from another branch', function () {
        $invoice = makeOwnedDueInvoice();

        $otherBranch = Branch::factory()->create();
        $otherAdmin = User::factory()->create();
        $otherAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $otherBranch->update(['owner_id' => $otherAdmin->id]);

        $otherAccountant = User::factory()->create(['branch_id' => $otherBranch->id]);
        $otherAccountant->addRole(Roles::ACCOUNTANT->value);

        $this->actingAs($otherAdmin)->get(route('pos.service.edit', $invoice))->assertForbidden();
        $this->actingAs($otherAccountant)->get(route('pos.service.edit', $invoice))->assertForbidden();
    });

    it('forbids the accountant from editing an approved invoice', function () {
        $invoice = makeOwnedDueInvoice();
        $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));

        $accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $accountant->addRole(Roles::ACCOUNTANT->value);

        // After approval, the branch manager and the super admin alone edit it.
        $this->actingAs($this->branchAdmin)->get(route('pos.service.edit', $invoice))->assertOk();
        $this->actingAs($accountant)->get(route('pos.service.edit', $invoice))->assertForbidden();
        $this->actingAs($accountant)->put(route('pos.service.update', $invoice), [
            'payment_method_id' => paymentMethodId(),
            'lines' => [['branch_service_id' => $this->service->id, 'qty' => 1, 'unit_price' => 10]],
        ])->assertForbidden();
    });

    it('still refuses the owning employee the materials cost on their own edit', function () {
        $this->service->update(['has_materials' => true, 'materials_cost' => 5]);

        $invoice = makeOwnedDueInvoice();

        $this->put(route('pos.service.update', $invoice), [
            'payment_method_id' => paymentMethodId(),
            'lines' => [[
                'branch_service_id' => $this->service->id,
                'qty' => 3,
                'unit_price' => 10,
                'discount_pct' => 0,
                'has_materials' => false,
                'materials_cost' => 0,
            ]],
        ])->assertRedirect();

        // Task 54 did not break: the employee edits their invoice, and the service's materials stay
        // as they are.
        expect((float) $invoice->fresh()->lines()->firstOrFail()->materials_cost)->toEqual(5.00);
    });

    // ---- Return ---------------------------------------------------

    it('returns a due invoice without deleting it and books no refund', function () {
        $invoice = makeOwnedDueInvoice();

        $this->post(route('pos.service.return', $invoice), ['payment_method_id' => paymentMethodId($invoice->branch_id)])
            ->assertRedirect(route('invoices.index'))
            ->assertSessionHas('success');

        $invoice->refresh();

        // The row stays visible, only the status moves. A due invoice never
        // collected money (nor earned commission), so no refund is booked.
        expect($invoice->trashed())->toBeFalse()
            ->and($invoice->status->value)->toBe('returned')
            ->and(Refund::where('invoice_id', $invoice->id)->count())->toBe(0)
            ->and((float) CommissionLedger::where('user_id', $this->employee->id)->sum('amount'))->toBe(0.00);
    });

    // Task 225: a due invoice has no refund to carry the reason — so it is saved on the invoice and
    // shown.
    it('keeps the return reason on a due invoice that books no refund', function () {
        $invoice = makeOwnedDueInvoice();

        $this->post(route('pos.service.return', $invoice), ['reason' => 'العميل ألغى الطلب'])->assertSessionHasNoErrors();

        expect($invoice->refresh()->return_reason)->toBe('العميل ألغى الطلب');
        $this->get(route('invoices.show', ['type' => 'service', 'id' => $invoice->id]))
            ->assertInertia(fn ($page) => $page->where('invoice.returnReason', 'العميل ألغى الطلب'));
    });

    it('books a refund for the full total and reverses commission when returning a paid invoice', function () {
        $invoice = makeOwnedDueInvoice(); // total 30.00 including VAT, commission 2.61
        $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));

        expect((float) CommissionLedger::where('user_id', $this->employee->id)->sum('amount'))->toBe(2.61);

        returnServiceInvoice($invoice, ['reason' => 'العميل ألغى الطلب'])->assertSessionHasNoErrors();

        $invoice->refresh();
        $refund = Refund::where('invoice_id', $invoice->id)->where('invoice_type', $invoice->getMorphClass())->sole();

        expect($invoice->trashed())->toBeFalse()
            ->and($invoice->status->value)->toBe('returned')
            ->and((float) $refund->amount)->toBe(30.00)
            ->and($refund->reason)->toBe('العميل ألغى الطلب')
            // Task 135: the refund is in the name of whoever approved the request and gave the
            // amount back.
            ->and($refund->user_id)->toBe($this->branchAdmin->id)
            // The reversal is a new negative row — the ledger is never mutated.
            ->and(CommissionLedger::where('user_id', $this->employee->id)->count())->toBe(2)
            ->and((float) CommissionLedger::where('user_id', $this->employee->id)->sum('amount'))->toBe(0.00)
            ->and($refund->payment_method_id)->toBe(paymentMethodId($invoice->branch_id));
    });

    // Task 135: an invoice on which money was collected is not returned by the employee themselves
    // — they only raise a request.
    it('only raises a return request when the employee returns an invoice that collected money', function () {
        $invoice = makeOwnedDueInvoice();
        $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));

        $this->actingAs($this->employee)->post(route('pos.service.return', $invoice))
            ->assertSessionHasNoErrors();

        expect($invoice->refresh()->status->value)->toBe('paid')
            ->and(Refund::where('invoice_id', $invoice->id)->count())->toBe(0)
            ->and($invoice->returnRequests()->sole()->status->value)->toBe('pending');
    });

    it('refunds only the remainder when the invoice was already partially refunded', function () {
        $invoice = makeOwnedDueInvoice(); // total 30.00 including VAT, commission 2.61
        $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));

        $this->actingAs($this->branchAdmin)->post(route('refunds.store'), [
            'source_type' => 'service',
            'invoice_id' => $invoice->id,
            'payment_method_id' => $invoice->payment_method_id ?? paymentMethodId($invoice->branch_id),
            'amount' => 10,
            'reason' => 'مرتجع جزئي',
        ])->assertSessionHasNoErrors();

        returnServiceInvoice($invoice)->assertSessionHasNoErrors();

        $invoice->refresh();

        expect($invoice->status->value)->toBe('returned')
            ->and(Refund::where('invoice_id', $invoice->id)->count())->toBe(2)
            ->and((float) Refund::where('invoice_id', $invoice->id)->sum('amount'))->toBe(30.00)
            // What was reversed with the partial refund + what was reversed with the return = the
            // full 2.61.
            ->and(round((float) CommissionLedger::where('user_id', $this->employee->id)->sum('amount'), 2) + 0)->toBe(0.00);
    });

    it('refuses to return an invoice that is already returned', function () {
        $invoice = makeOwnedDueInvoice();

        $this->post(route('pos.service.return', $invoice), ['payment_method_id' => paymentMethodId($invoice->branch_id)])->assertRedirect(route('invoices.index'));

        // The policy denies a second return outright — no duplicate refund, and
        // the accruals are never unwound twice.
        $this->post(route('pos.service.return', $invoice), ['payment_method_id' => paymentMethodId($invoice->branch_id)])->assertForbidden();

        expect(Refund::where('invoice_id', $invoice->id)->count())->toBe(0)
            ->and($invoice->refresh()->status->value)->toBe('returned');
    });

    it('claws back earned points when returning a paid invoice', function () {
        LoyaltyConfig::query()->create(['branch_id' => $this->branch->id, 'earning_rate' => 1, 'is_active' => true]);

        $customer = Customer::factory()->create([
            'branch_id' => $this->branch->id,
            'customer_type' => CustomerTypeEnum::Individual,
            'points_balance' => 0,
            'cumulative_spend' => 0,
        ]);

        $invoice = makeOwnedDueInvoice(); // total 30.00 including VAT
        $invoice->update(['customer_id' => $customer->id]);

        // Approve → points on the net of VAT: floor(30 ÷ 1.15) = 26.
        $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));
        expect(account($customer)->points_balance)->toBe(26);

        returnServiceInvoice($invoice)->assertSessionHasNoErrors();

        $customer->refresh();
        expect($invoice->refresh()->status->value)->toBe('returned')
            ->and(account($customer)->points_balance)->toBe(0)
            ->and((float) account($customer)->cumulative_spend)->toBe(0.00)
            ->and((float) CommissionLedger::where('user_id', $this->employee->id)->sum('amount'))->toBe(0.00)
            ->and(LoyaltyTransaction::where('customer_id', $customer->id)
                ->where('type', LoyaltyTransactionTypeEnum::ManualAdjust)
                ->where('points', -26)
                ->exists())->toBeTrue();
    });

    // The spend is added and deducted by the same measure (the total including VAT), and the tier
    // follows it down — the return used to deduct 15% too much and leave the tier hanging above a
    // spend that no longer reaches it.
    it('drops the tier when returning the invoice takes the spend below its threshold', function () {
        LoyaltyConfig::query()->create([
            'branch_id' => $this->branch->id,
            'earning_rate' => 1,
            'is_active' => true,
            'bronze_threshold' => 20,
            'silver_threshold' => 2000,
            'gold_threshold' => 5000,
        ]);

        $customer = Customer::factory()->create([
            'branch_id' => $this->branch->id,
            'customer_type' => CustomerTypeEnum::Individual,
            'points_balance' => 0,
            'cumulative_spend' => 0,
            'tier' => CustomerTierEnum::None,
        ]);

        $invoice = makeOwnedDueInvoice(); // total 30.00 including VAT
        $invoice->update(['customer_id' => $customer->id]);

        $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));

        // 30.00 reaches the bronze threshold (20), so they are upgraded.
        expect(account($customer)->tier)->toBe(CustomerTierEnum::Bronze)
            ->and((float) account($customer)->cumulative_spend)->toBe(30.00);

        returnServiceInvoice($invoice);

        // And the return brings the spend back to zero, so the tier drops with it.
        expect(account($customer)->tier)->toBe(CustomerTierEnum::None)
            ->and((float) account($customer)->cumulative_spend)->toBe(0.00);
    });

    it('blocks returning an invoice already rolled into an agent payment', function () {
        $invoice = makeOwnedDueInvoice();
        $this->actingAs($this->branchAdmin)->patch(route('invoices.service.pay', payable($invoice)));

        $agent = User::factory()->create(['branch_id' => $this->branch->id]);
        $agent->addRole(Roles::AGENT->value);

        $payment = AgentPayment::create([
            'agent_id' => $agent->id,
            'branch_id' => $this->branch->id,
            'period_start' => now()->subMonth()->toDateString(),
            'period_end' => now()->toDateString(),
            'total_invoices' => 1,
            'total_rebate' => 5,
            'paid_by' => $this->branchAdmin->id,
            'paid_at' => now(),
        ]);

        ServiceInvoiceAgent::create([
            'service_invoice_id' => $invoice->id,
            'agent_id' => $agent->id,
            'discount_mode' => AgentDiscountModeEnum::Rebate,
            'rate' => 5,
            'rebate_amount' => 5,
            'discount_amount' => 0,
            'agent_payment_id' => $payment->id,
        ]);
        syncAgentLedger($invoice->refresh());

        $this->actingAs($this->employee)->post(route('pos.service.return', $invoice), ['payment_method_id' => paymentMethodId($invoice->branch_id)])
            ->assertSessionHasErrors('invoice');

        expect($invoice->refresh()->status->value)->toBe('paid')
            ->and(Refund::where('invoice_id', $invoice->id)->count())->toBe(0);
    });

    it('forbids an accountant from returning an employee invoice', function () {
        $invoice = makeOwnedDueInvoice();

        $accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $accountant->addRole(Roles::ACCOUNTANT->value);

        $this->actingAs($accountant)->post(route('pos.service.return', $invoice), ['payment_method_id' => paymentMethodId($invoice->branch_id)])->assertForbidden();

        expect($invoice->refresh()->status->value)->toBe('due');
    });

    it('forbids returning another employee\'s invoice', function () {
        $invoice = makeOwnedDueInvoice();

        $other = User::factory()->create(['branch_id' => $this->branch->id]);
        $other->addRole(Roles::EMPLOYEE->value);

        $this->actingAs($other)->post(route('pos.service.return', $invoice), ['payment_method_id' => paymentMethodId($invoice->branch_id)])->assertForbidden();
    });

    // ---- Customer details from the POS edit screen --------------------------

    it('lets the owner employee correct the customer name, phone and tax number of a due invoice', function () {
        $customer = Customer::factory()->create([
            'branch_id' => $this->branch->id,
            'full_name' => 'اسم قديم',
            'phone' => '0500000001',
            'tax_number' => null,
        ]);
        $invoice = makeOwnedDueInvoice();
        $invoice->update(['customer_id' => $customer->id]);

        $this->patch(route('invoices.service.update-customer', $invoice), [
            'full_name' => 'اسم جديد',
            'phone' => '0500000002',
            'tax_number' => '310000000000003',
        ])->assertRedirect()->assertSessionHas('success');

        expect($customer->refresh())
            ->full_name->toBe('اسم جديد')
            ->phone->toBe('0500000002')
            ->tax_number->toBe('310000000000003');
    });

    it('surfaces the customer tax number on the edit screen', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id, 'tax_number' => '310000000000003']);
        $invoice = makeOwnedDueInvoice();
        $invoice->update(['customer_id' => $customer->id]);

        $this->get(route('pos.service.edit', $invoice))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('invoice.customer.taxNumber', '310000000000003'));
    });

    it('rejects a tax number that is not exactly 15 digits', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id, 'tax_number' => null]);
        $invoice = makeOwnedDueInvoice();
        $invoice->update(['customer_id' => $customer->id]);

        $this->patch(route('invoices.service.update-customer', $invoice), [
            'full_name' => $customer->full_name,
            'phone' => $customer->phone,
            'tax_number' => '3100000',
        ])->assertSessionHasErrors('tax_number');

        expect($customer->refresh()->tax_number)->toBeNull();
    });

    it('rejects a phone already taken by another customer in the branch', function () {
        $other = Customer::factory()->create(['branch_id' => $this->branch->id, 'phone' => '0500000009']);
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id, 'phone' => '0500000001']);
        $invoice = makeOwnedDueInvoice();
        $invoice->update(['customer_id' => $customer->id]);

        $this->patch(route('invoices.service.update-customer', $invoice), [
            'full_name' => $customer->full_name,
            'phone' => $other->phone,
            'tax_number' => '',
        ])->assertSessionHasErrors(['phone' => 'رقم الجوال مستخدم لعميل آخر.']);

        expect($customer->refresh()->phone)->toBe('0500000001');
    });

    it('registers and links a customer when the due invoice has none', function () {
        $invoice = makeOwnedDueInvoice();

        $this->patch(route('invoices.service.update-customer', $invoice), [
            'full_name' => 'عميل عابر',
            'phone' => '0500000007',
            'tax_number' => '',
        ])->assertRedirect()->assertSessionHas('success');

        $customer = Customer::where('phone', '0500000007')->firstOrFail();
        expect(account($customer)->branch_id)->toBe($this->branch->id)
            ->and($invoice->refresh()->customer_id)->toBe($customer->id);
    });

    // An employee may edit any customer of their branch (CustomerPolicy::update); the accountant only an individual.
    it('refuses to let an accountant rewrite a corporate customer from the invoice', function () {
        $customer = Customer::factory()->create([
            'branch_id' => $this->branch->id,
            'customer_type' => CustomerTypeEnum::Corporate,
            'company_name' => 'شركة الاختبار',
            'full_name' => 'اسم قديم',
        ]);
        $invoice = makeOwnedDueInvoice();
        $invoice->update(['customer_id' => $customer->id]);

        $accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $accountant->addRole(Roles::ACCOUNTANT->value);

        $this->actingAs($accountant)->patch(route('invoices.service.update-customer', $invoice), [
            'full_name' => 'اسم جديد',
            'phone' => $customer->phone,
            'tax_number' => '',
        ])->assertSessionHasErrors('full_name');

        expect($customer->refresh()->full_name)->toBe('اسم قديم');
    });

    it('forbids editing the customer on another employee\'s invoice', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id, 'tax_number' => null]);
        $invoice = makeOwnedDueInvoice();
        $invoice->update(['customer_id' => $customer->id]);

        $other = User::factory()->create(['branch_id' => $this->branch->id]);
        $other->addRole(Roles::EMPLOYEE->value);

        $this->actingAs($other)
            ->patch(route('invoices.service.update-customer', $invoice), [
                'full_name' => 'اسم جديد',
                'phone' => $customer->phone,
                'tax_number' => '310000000000003',
            ])->assertForbidden();

        expect($customer->refresh()->tax_number)->toBeNull();
    });

    it('forbids the employee editing the customer once the invoice is paid', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id, 'tax_number' => null]);
        $invoice = makeOwnedDueInvoice();
        $invoice->update(['customer_id' => $customer->id, 'status' => 'paid', 'paid_at' => now()]);

        $this->patch(route('invoices.service.update-customer', $invoice), [
            'full_name' => 'اسم جديد',
            'phone' => $customer->phone,
            'tax_number' => '310000000000003',
        ])->assertForbidden();
    });

    // ---- Line notes --------------------------------------------------------

    it('stores the free-text detail typed against a service line', function () {
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $this->service->id,
                'qty' => 1,
                'unit_price' => 10,
                'discount_pct' => 0,
                'notes' => '  ورق مقوّى 300 جرام  ',
            ]],
        ])->assertRedirect();

        $line = ServiceInvoice::latest('id')->firstOrFail()->lines()->firstOrFail();

        expect($line->notes)->toBe('ورق مقوّى 300 جرام');
    });

    it('collapses a blank detail box to null', function () {
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $this->service->id,
                'qty' => 1,
                'unit_price' => 10,
                'discount_pct' => 0,
                'notes' => '   ',
            ]],
        ])->assertRedirect();

        expect(ServiceInvoice::latest('id')->firstOrFail()->lines()->firstOrFail()->notes)->toBeNull();
    });

    it('rejects a detail longer than 500 characters', function () {
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $this->service->id,
                'qty' => 1,
                'unit_price' => 10,
                'discount_pct' => 0,
                'notes' => str_repeat('ا', 501),
            ]],
        ])->assertSessionHasErrors('lines.0.notes');
    });

    it('keeps the line detail when the invoice is re-edited', function () {
        $invoice = makeOwnedDueInvoice();

        $this->put(route('pos.service.update', $invoice), [
            'payment_method_id' => paymentMethodId(),
            'lines' => [[
                'branch_service_id' => $this->service->id,
                'qty' => 2,
                'unit_price' => 10,
                'discount_pct' => 0,
                'notes' => 'تسليم الخميس',
            ]],
        ])->assertRedirect();

        expect($invoice->refresh()->lines()->firstOrFail()->notes)->toBe('تسليم الخميس');
    });

    it('surfaces the line detail on the edit screen', function () {
        $this->post(route('pos.service.store'), [
            'payment_method_id' => paymentMethodId(),
            'status' => 'due',
            'lines' => [[
                'branch_service_id' => $this->service->id,
                'qty' => 1,
                'unit_price' => 10,
                'discount_pct' => 0,
                'notes' => 'تسليم الخميس',
            ]],
        ]);

        $invoice = ServiceInvoice::latest('id')->firstOrFail();

        $this->get(route('pos.service.edit', $invoice))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('invoice.lines.0.notes', 'تسليم الخميس'));
    });
});
