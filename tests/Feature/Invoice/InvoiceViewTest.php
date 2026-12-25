<?php

use App\Actions\Invoice\GenerateZatcaQrAction;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\InvoiceReturnRequest;
use App\Models\ProductInvoice;
use App\Models\ProductInvoiceLine;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceLine;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeProductInvoice(Branch $branch, User $user, array $overrides = []): ProductInvoice
{
    $invoice = ProductInvoice::create(array_merge([
        'invoice_number' => 'INV-'.$branch->id.'-'.fake()->unique()->numerify('#####'),
        'branch_id' => $branch->id,
        'user_id' => $user->id,
        'subtotal' => 100,
        'vat_pct' => 15,
        'vat_amount' => 15,
        'total_amount' => 115,
        'status' => 'paid',
        'paid_at' => now(),
    ], $overrides));

    ProductInvoiceLine::create([
        'invoice_id' => $invoice->id,
        'product_name' => 'منتج تجريبي',
        'qty' => 2,
        'unit_price' => 50,
        'discount_pct' => 0,
        'subtotal' => 100,
    ]);

    return $invoice;
}

function makeServiceInvoice(Branch $branch, User $user, array $overrides = []): ServiceInvoice
{
    $invoice = ServiceInvoice::create(array_merge([
        'invoice_number' => 'SINV-'.$branch->id.'-'.fake()->unique()->numerify('#####'),
        'branch_id' => $branch->id,
        'user_id' => $user->id,
        'subtotal' => 200,
        'vat_pct' => 15,
        'vat_amount' => 30,
        'total_amount' => 230,
        'employee_commission' => 20,
        'status' => 'paid',
        'paid_at' => now(),
    ], $overrides));

    ServiceInvoiceLine::create([
        'invoice_id' => $invoice->id,
        'service_name' => 'خدمة تجريبية',
        'qty' => 1,
        'unit_price' => 200,
        'discount_pct' => 0,
        'subtotal' => 200,
        'commission_pct' => 10,
        'commission_amount' => 20,
    ]);

    return $invoice;
}

describe('Invoice View (M13)', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->admin = User::factory()->create();
        $this->branch = Branch::factory()->create(['owner_id' => $this->admin->id]);
        $this->admin->update(['branch_id' => $this->branch->id]);
        $this->admin->addRole(Roles::BRANCH_ADMIN->value);
        $this->actingAs($this->admin);
    });

    it('renders the invoices index for a branch admin', function () {
        $this->get(route('invoices.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('invoices/index'));
    });

    it('lists both product and service invoices', function () {
        makeProductInvoice($this->branch, $this->admin);
        makeServiceInvoice($this->branch, $this->admin);

        $this->get(route('invoices.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('items.data', 2));
    });

    it('scopes the list to the user branch', function () {
        $other = Branch::factory()->create();
        makeProductInvoice($this->branch, $this->admin);
        makeProductInvoice($other, $this->admin);

        $this->get(route('invoices.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('items.data', 1));
    });

    it('filters by type', function () {
        makeProductInvoice($this->branch, $this->admin);
        makeServiceInvoice($this->branch, $this->admin);

        $this->get(route('invoices.index', ['type' => 'service']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('items.data', 1)
                ->where('items.data.0.type', 'service'));
    });

    it('limits an accountant to product invoices only', function () {
        $accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $accountant->addRole(Roles::ACCOUNTANT->value);
        $this->actingAs($accountant);

        makeProductInvoice($this->branch, $accountant);
        makeServiceInvoice($this->branch, $accountant);

        $this->get(route('invoices.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('items.data', 1)
                ->where('items.data.0.type', 'product'));
    });

    it('limits an employee to service invoices only', function () {
        $employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $employee->addRole(Roles::EMPLOYEE->value);
        $this->actingAs($employee);

        makeProductInvoice($this->branch, $employee);
        makeServiceInvoice($this->branch, $employee);

        $this->get(route('invoices.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('items.data', 1)
                ->where('items.data.0.type', 'service'));
    });

    it('exposes the branch column and picker to a super admin', function () {
        $superAdmin = User::factory()->create(['branch_id' => null]);
        $superAdmin->addRole(Roles::SUPER_ADMIN->value);
        $this->actingAs($superAdmin);

        makeProductInvoice($this->branch, $this->admin);

        $this->get(route('invoices.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('items.data.0.branchName', $this->branch->name)
                ->has('branches'));
    });

    it('hides the branch column and picker from non super admins', function () {
        makeProductInvoice($this->branch, $this->admin);

        $this->get(route('invoices.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->missing('items.data.0.branchName')
                ->where('branches', null));
    });

    it('lets a super admin narrow the list to one branch', function () {
        $superAdmin = User::factory()->create(['branch_id' => null]);
        $superAdmin->addRole(Roles::SUPER_ADMIN->value);
        $this->actingAs($superAdmin);

        $other = Branch::factory()->create();
        makeProductInvoice($this->branch, $this->admin);
        makeProductInvoice($other, $this->admin);

        $this->get(route('invoices.index', ['branch_id' => $other->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('items.data', 1)
                ->where('items.data.0.branchName', $other->name));
    });

    it('ignores a branch_id filter from a branch-scoped role', function () {
        $other = Branch::factory()->create();
        makeProductInvoice($this->branch, $this->admin);
        makeProductInvoice($other, $this->admin);

        // A branch admin stays pinned to their own branch even if they forge the param.
        $this->get(route('invoices.index', ['branch_id' => $other->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('items.data', 1)
                ->where('items.data.0.invoiceNumber', ProductInvoice::where('branch_id', $this->branch->id)->value('invoice_number')));
    });

    it('shows a product invoice detail', function () {
        $invoice = makeProductInvoice($this->branch, $this->admin);

        $this->get(route('invoices.show', ['type' => 'product', 'id' => $invoice->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('invoices/show')
                ->where('invoice.invoiceNumber', $invoice->invoice_number)
                ->where('invoice.type', 'product')
                ->has('invoice.lines', 1));
    });

    it('forbids viewing an invoice from another branch', function () {
        $other = Branch::factory()->create();
        $invoice = makeProductInvoice($other, $this->admin);

        $this->get(route('invoices.show', ['type' => 'product', 'id' => $invoice->id]))
            ->assertForbidden();
    });

    it('returns 404 for an unknown invoice type', function () {
        $invoice = makeProductInvoice($this->branch, $this->admin);

        $this->get('/invoices/unknown/'.$invoice->id)->assertNotFound();
    });

    it('renders the A4 print view by default', function () {
        $invoice = makeServiceInvoice($this->branch, $this->admin);

        $this->get(route('invoices.print', ['type' => 'service', 'id' => $invoice->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('invoices/print')
                ->where('format', 'a4')
                ->has('zatcaQr'));
    });

    it('renders the thermal print view when requested', function () {
        $invoice = makeProductInvoice($this->branch, $this->admin);

        $this->get(route('invoices.print', ['type' => 'product', 'id' => $invoice->id, 'format' => 'thermal']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('format', 'thermal'));
    });

    it('omits the ZATCA QR for an unapproved (due) invoice printed as a quotation', function () {
        $invoice = makeServiceInvoice($this->branch, $this->admin, ['status' => 'due', 'paid_at' => null]);

        $this->get(route('invoices.print', ['type' => 'service', 'id' => $invoice->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('invoices/print')
                ->where('invoice.status', 'due')
                ->where('zatcaQr', null));
    });

    it('keeps the ZATCA QR for an approved (paid) invoice', function () {
        $invoice = makeServiceInvoice($this->branch, $this->admin);

        $this->get(route('invoices.print', ['type' => 'service', 'id' => $invoice->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->whereNot('zatcaQr', null));
    });

    it('strips the branch tax number from a quotation (تاسك 13)', function () {
        $invoice = makeServiceInvoice($this->branch, $this->admin, ['status' => 'due', 'paid_at' => null]);

        $this->get(route('invoices.print', ['type' => 'service', 'id' => $invoice->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('invoices/print')
                // The title is derived in the UI from the status: unpaid ⇒ "not confirmed"
                ->where('invoice.status', 'due')
                ->where('invoice.branch.taxNumber', null)
                ->where('zatcaQr', null));
    });

    it('keeps the branch tax number on an approved tax invoice (تاسك 13)', function () {
        $invoice = makeProductInvoice($this->branch, $this->admin);

        $this->get(route('invoices.print', ['type' => 'product', 'id' => $invoice->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('invoices/print')
                ->where('invoice.status', 'paid')
                ->where('invoice.branch.taxNumber', $this->branch->tax_number)
                ->whereNot('zatcaQr', null));
    });

    it('prints the employee who raised the invoice, not the one printing it', function () {
        $employee = User::factory()->create(['name' => 'موظف الفاتورة', 'branch_id' => $this->branch->id]);
        $employee->addRole(Roles::EMPLOYEE->value);
        $invoice = makeServiceInvoice($this->branch, $employee);

        // The manager is the one printing, and the printed name stays the invoice owner's.
        $this->get(route('invoices.print', ['type' => 'service', 'id' => $invoice->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('invoices/print')
                ->where('invoice.userName', 'موظف الفاتورة'));
    });

    it('carries the customer phone into a reprint (تاسك 143)', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id, 'phone' => '0551234567']);
        $invoice = makeServiceInvoice($this->branch, $this->admin, ['customer_id' => $customer->id]);

        $this->get(route('invoices.print', ['type' => 'service', 'id' => $invoice->id, 'format' => 'thermal']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('invoices/print')
                ->where('invoice.customerPhone', '0551234567'));
    });

    it('links the previous and next invoice within the viewer list scope (تاسك 147)', function () {
        $employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $employee->addRole(Roles::EMPLOYEE->value);
        $colleague = User::factory()->create(['branch_id' => $this->branch->id]);
        $colleague->addRole(Roles::EMPLOYEE->value);

        $first = makeServiceInvoice($this->branch, $employee);
        $middle = makeServiceInvoice($this->branch, $colleague);
        $last = makeServiceInvoice($this->branch, $employee);

        // The branch manager sees the whole branch.
        $this->get(route('invoices.show', ['type' => 'service', 'id' => $first->id]))
            ->assertInertia(fn ($page) => $page->where('neighbours.prevId', null)->where('neighbours.nextId', $middle->id));

        // The employee skips a colleague's invoice, as in their list.
        $this->actingAs($employee)
            ->get(route('invoices.show', ['type' => 'service', 'id' => $first->id]))
            ->assertInertia(fn ($page) => $page->where('neighbours.nextId', $last->id));
    });

    it('follows the invoice list filters when moving between invoices (تاسك 147)', function () {
        $first = makeServiceInvoice($this->branch, $this->admin);
        makeServiceInvoice($this->branch, $this->admin, ['status' => 'due', 'paid_at' => null]);
        $third = makeServiceInvoice($this->branch, $this->admin);

        // The list is filtered on "paid" ⇒ the next one skips the due invoice.
        $this->get(route('invoices.index', ['status' => 'paid']))->assertOk();

        $this->get(route('invoices.show', ['type' => 'service', 'id' => $first->id]))
            ->assertInertia(fn ($page) => $page->where('neighbours.nextId', $third->id));
    });

    it('flags a pending return request on the invoice list (تاسك 148)', function () {
        $invoice = makeServiceInvoice($this->branch, $this->admin);
        makeProductInvoice($this->branch, $this->admin);
        $request = InvoiceReturnRequest::create([
            'service_invoice_id' => $invoice->id,
            'branch_id' => $this->branch->id,
            'requested_by' => $this->admin->id,
            'status' => 'pending',
        ]);

        $flags = fn () => collect($this->get(route('invoices.index'))->viewData('page')['props']['items']['data'])
            ->mapWithKeys(fn ($row) => [$row['type'] => $row['hasPendingReturnRequest']]);

        expect($flags()->all())->toEqual(['service' => true, 'product' => false]);

        $request->update(['status' => 'completed']);
        expect($flags()['service'])->toBeFalse();
    });

    it('prints a refund notice with the VAT drawn out at the invoice rate (تاسك 150)', function () {
        $invoice = makeServiceInvoice($this->branch, $this->admin); // 230 including 30 VAT
        $refund = Refund::create([
            'branch_id' => $this->branch->id,
            'user_id' => $this->admin->id,
            'source_type' => 'service',
            'invoice_id' => $invoice->id,
            'invoice_type' => ServiceInvoice::class,
            'amount' => 115,
            'reason' => 'مرتجع جزئي',
        ]);

        $this->get(route('invoices.refund-print', ['type' => 'service', 'id' => $invoice->id, 'refund' => $refund->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('invoices/refund-print')
                ->where('notice.noticeNumber', sprintf('CN-%03d-00001', $this->branch->id))
                ->where('notice.invoiceNumber', $invoice->invoice_number)
                ->where('zatcaQr', app(GenerateZatcaQrAction::class)->forAmounts($invoice->branch, $refund->created_at, 115, 15))
                ->where('notice.amount', 115)
                ->where('notice.vatAmount', 15)
                ->where('notice.netAmount', 100));

        // A refund that does not belong to the invoice named in the route.
        $other = makeServiceInvoice($this->branch, $this->admin);
        $this->get(route('invoices.refund-print', ['type' => 'service', 'id' => $other->id, 'refund' => $refund->id]))
            ->assertNotFound();

        // Another branch.
        $outsider = User::factory()->create(['branch_id' => Branch::factory()->create()->id]);
        $outsider->addRole(Roles::ACCOUNTANT->value);
        $this->actingAs($outsider)
            ->get(route('invoices.refund-print', ['type' => 'service', 'id' => $invoice->id, 'refund' => $refund->id]))
            ->assertForbidden();
    });

    it('carries the employee name onto a quotation too', function () {
        $invoice = makeServiceInvoice($this->branch, $this->admin, ['status' => 'due', 'paid_at' => null]);

        $this->get(route('invoices.print', ['type' => 'service', 'id' => $invoice->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('invoice.status', 'due')
                ->where('invoice.userName', $this->admin->name));
    });

    it('forbids printing a cancelled invoice', function () {
        $invoice = makeProductInvoice($this->branch, $this->admin, ['status' => 'cancelled', 'paid_at' => null]);

        $this->get(route('invoices.print', ['type' => 'product', 'id' => $invoice->id]))
            ->assertForbidden();
    });
});

describe('ZATCA QR generation', function () {
    it('encodes a valid Base64 TLV payload', function () {
        $branch = Branch::factory()->create(['name' => 'فرع الاختبار', 'tax_number' => '300000000000003']);
        $user = User::factory()->create(['branch_id' => $branch->id]);
        $invoice = makeProductInvoice($branch, $user, ['total_amount' => 115, 'vat_amount' => 15]);
        $invoice->load('branch');

        $base64 = app(GenerateZatcaQrAction::class)->handle($invoice);
        $tlv = base64_decode($base64, true);

        expect($tlv)->not->toBeFalse();

        // Parse TLV into [tag => value].
        $parsed = [];
        $offset = 0;
        while ($offset < strlen($tlv)) {
            $tag = ord($tlv[$offset]);
            $len = ord($tlv[$offset + 1]);
            $parsed[$tag] = substr($tlv, $offset + 2, $len);
            $offset += 2 + $len;
        }

        expect($parsed)->toHaveKeys([1, 2, 3, 4, 5])
            ->and($parsed[1])->toBe('فرع الاختبار')
            ->and($parsed[2])->toBe('300000000000003')
            ->and($parsed[4])->toBe('115.00')
            ->and($parsed[5])->toBe('15.00');
    });
});
