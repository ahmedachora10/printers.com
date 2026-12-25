<?php

use App\Enums\InvoiceStatusEnum;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\InvoiceReturnRequest;
use App\Models\PurchaseRequest;
use App\Models\ServiceInvoice;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/** Task 196 — the pending queues' counters on the sidebar. */
describe('Sidebar pending counts', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch = Branch::factory()->create(['owner_id' => $this->admin->id]);

        $this->accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->accountant->addRole(Roles::ACCOUNTANT->value);
        $this->employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->employee->addRole(Roles::EMPLOYEE->value);

        $this->invoice = fn (InvoiceStatusEnum $status, ?Branch $branch = null) => ServiceInvoice::create([
            'invoice_number' => 'SINV-PC-'.fake()->unique()->numerify('#####'),
            'branch_id' => ($branch ?? $this->branch)->id,
            'user_id' => $this->employee->id,
            'subtotal' => 115, 'vat_pct' => 15, 'vat_amount' => 15, 'total_amount' => 115,
            'employee_commission' => 0,
            'status' => $status,
        ]);

        // Another branch carries one of every queue — it does not enter this branch's counter.
        $other = Branch::factory()->create();
        foreach ([$this->branch, $other] as $branch) {
            ($this->invoice)(InvoiceStatusEnum::DUE, $branch);

            $paid = ($this->invoice)(InvoiceStatusEnum::PAID, $branch);
            InvoiceReturnRequest::create(['service_invoice_id' => $paid->id, 'branch_id' => $branch->id, 'requested_by' => $this->employee->id, 'status' => 'pending']);
            $paid->pendingShipments()->create(['fee' => 23, 'requested_by' => $this->employee->id]);

            Expense::factory()->create(['branch_id' => $branch->id, 'requested_by' => $this->employee->id, 'accepted_at' => null, 'approved_at' => null]);
            PurchaseRequest::factory()->create(['branch_id' => $branch->id, 'requested_by' => $this->employee->id]);
        }

        // What was decided is not counted.
        $decided = ($this->invoice)(InvoiceStatusEnum::PAID);
        InvoiceReturnRequest::create(['service_invoice_id' => $decided->id, 'branch_id' => $this->branch->id, 'requested_by' => $this->employee->id, 'status' => 'rejected']);
        Expense::factory()->create(['branch_id' => $this->branch->id, 'requested_by' => $this->employee->id, 'accepted_at' => now()]);
        PurchaseRequest::factory()->approved()->create(['branch_id' => $this->branch->id, 'requested_by' => $this->employee->id]);
        // A delivery request on an invoice that was returned can no longer be approved.
        ($this->invoice)(InvoiceStatusEnum::RETURNED)->pendingShipments()->create(['fee' => 23, 'requested_by' => $this->employee->id]);
    });

    it('counts each queue in the accountant\'s branch, without purchase requests they cannot decide', function () {
        $this->actingAs($this->accountant)->get(route('invoices.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pendingCounts.reviewQueue', 1)
                ->where('pendingCounts.returnRequests', 1)
                ->where('pendingCounts.shipmentRequests', 1)
                ->where('pendingCounts.expenseRequests', 1)
                ->missing('pendingCounts.purchaseRequests'));
    });

    it('adds purchase requests for the branch admin', function () {
        $this->actingAs($this->admin)->get(route('invoices.index'))
            ->assertInertia(fn (Assert $page) => $page->where('pendingCounts.purchaseRequests', 1));
    });

    // Task 222: the employee does not decide in the queues, but has a counter of their unread
    // notes.
    it('gives employees only the unread-notes counter and auditors none', function (Roles $role, array $expected) {
        $user = User::factory()->create(['branch_id' => $this->branch->id]);
        $user->addRole($role->value);

        $this->actingAs($user)->get(route('invoices.index'))
            ->assertInertia(fn (Assert $page) => $page->where('pendingCounts', $expected));
    })->with([[Roles::EMPLOYEE, ['unreadMessages' => 0]], [Roles::AUDITOR, []]]);

    it('lands the shipment counter on the invoices awaiting a shipment approval', function () {
        $this->actingAs($this->accountant)->get(route('invoices.index', ['pending_shipments' => 1]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('items.data', 1)
                ->where('items.data.0.status', InvoiceStatusEnum::PAID->value));
    });
});
