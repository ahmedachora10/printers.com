<?php

use App\Enums\CustomerTierEnum;
use App\Enums\CustomerTypeEnum;
use App\Enums\Roles;
use App\Exports\CustomersExport;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;

uses(RefreshDatabase::class);

function makeSuperAdmin(): User
{
    $user = User::factory()->create(['branch_id' => null]);
    $user->addRole(Roles::SUPER_ADMIN->value);

    return $user;
}

describe('Customer Management', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branchAdmin = User::factory()->create();
        $this->branch = Branch::factory()->create(['owner_id' => $this->branchAdmin->id]);
        $this->branchAdmin->update(['branch_id' => $this->branch->id]);
        $this->branchAdmin->addRole('branch-admin');
        $this->actingAs($this->branchAdmin);
    });

    // ── The accountant is outside the customer registry (Task 40) ─────

    it('keeps the accountant out of the customer register', function () {
        $accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $accountant->addRole('accountant');
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);
        $this->actingAs($accountant);

        $this->get(route('customers.index'))->assertForbidden();
        $this->get(route('customers.show', $customer))->assertForbidden();
        $this->get(route('customers.export'))->assertForbidden();
        $this->post(route('customers.store'), [
            'full_name' => 'عميل جديد',
            'phone' => '0500000111',
            'customer_type' => 'individual',
        ])->assertForbidden();
        $this->put(route('customers.update', $customer), [
            'full_name' => 'اسم معدّل',
            'phone' => $customer->phone,
            'customer_type' => 'individual',
        ])->assertForbidden();
        $this->delete(route('customers.destroy', $customer))->assertForbidden();
    });

    it('still lets the accountant look a customer up from the product POS', function () {
        // ⚠️ Selling on credit depends on these two routes — hiding the screen must not touch them.
        $accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $accountant->addRole('accountant');
        Customer::factory()->create(['branch_id' => $this->branch->id, 'full_name' => 'شركة الأفق']);
        $this->actingAs($accountant);

        $this->getJson(route('pos.customers.search', ['q' => 'الأفق']))
            ->assertOk()
            ->assertJsonPath('data.0.fullName', 'شركة الأفق');

        $this->getJson(route('customers.outstanding-balance'))->assertOk();
    });

    // ── INDEX ──────────────────────────────────────────────────────

    it('allows branch-admin to view customer list', function () {
        Customer::factory()->count(3)->create(['branch_id' => $this->branch->id]);

        $this->get(route('customers.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('customers/index'));
    });

    it('allows employee to view customer list', function () {
        $employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $employee->addRole('employee');
        $this->actingAs($employee);

        $this->get(route('customers.index'))->assertOk();
    });

    it('prevents agent from viewing customer list', function () {
        $agent = User::factory()->create(['branch_id' => $this->branch->id]);
        $agent->addRole('agent');
        $this->actingAs($agent);

        $this->get(route('customers.index'))->assertForbidden();
    });

    it('scopes customer list to own branch', function () {
        $otherBranch = Branch::factory()->create();
        Customer::factory()->create(['branch_id' => $this->branch->id, 'full_name' => 'عميل الفرع']);
        Customer::factory()->create(['branch_id' => $otherBranch->id, 'full_name' => 'عميل آخر']);

        $this->get(route('customers.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('items.data', 1));
    });

    // ── STORE ──────────────────────────────────────────────────────

    it('creates an individual customer with valid data', function () {
        $this->post(route('customers.store'), [
            'full_name' => 'أحمد محمد',
            'phone' => '0512345678',
            'customer_type' => 'individual',
            'is_active' => true,
        ])->assertRedirect(route('customers.index'));

        $this->assertDatabaseHas('customers', [
            'full_name' => 'أحمد محمد',
            'phone' => '0512345678',
        ]);
        expect(account(Customer::where('phone', '0512345678')->sole(), $this->branch->id))->not->toBeNull();
    });

    it('creates a corporate customer with company_name', function () {
        $this->post(route('customers.store'), [
            'full_name' => 'خالد العمري',
            'phone' => '0523456789',
            'customer_type' => 'corporate',
            'company_name' => 'شركة النجاح',
            'is_active' => true,
        ])->assertRedirect(route('customers.index'));

        $this->assertDatabaseHas('customers', [
            'phone' => '0523456789',
            'company_name' => 'شركة النجاح',
        ]);
    });

    it('creates a customer with credit limit', function () {
        $this->post(route('customers.store'), [
            'full_name' => 'سعد العتيبي',
            'phone' => '0534567890',
            'customer_type' => 'individual',
            'credit_limit' => 5000,
            'is_active' => true,
        ])->assertRedirect(route('customers.index'));

        expect(account(Customer::where('phone', '0534567890')->sole())->credit_limit)->toBe('5000.00');
    });

    it('fails to create customer without required fields', function () {
        $this->post(route('customers.store'), [])
            ->assertSessionHasErrors(['full_name', 'phone', 'customer_type']);
    });

    it('fails to create corporate customer without company_name', function () {
        $this->post(route('customers.store'), [
            'full_name' => 'اسم المؤسسة',
            'phone' => '0545678901',
            'customer_type' => 'corporate',
        ])->assertSessionHasErrors(['company_name']);
    });

    it('fails to create duplicate phone in same branch', function () {
        Customer::factory()->create([
            'branch_id' => $this->branch->id,
            'phone' => '0512345678',
        ]);

        $this->post(route('customers.store'), [
            'full_name' => 'عميل آخر',
            'phone' => '0512345678',
            'customer_type' => 'individual',
        ])->assertSessionHasErrors(['phone']);
    });

    it('allows same phone in different branches', function () {
        $otherBranch = Branch::factory()->create();
        Customer::factory()->create([
            'branch_id' => $otherBranch->id,
            'phone' => '0512345678',
        ]);

        $this->post(route('customers.store'), [
            'full_name' => 'عميل جديد',
            'phone' => '0512345678',
            'customer_type' => 'individual',
        ])->assertRedirect(route('customers.index'));
    });

    // ── SHOW ───────────────────────────────────────────────────────

    it('allows branch-admin to view customer profile', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);

        $this->get(route('customers.show', $customer))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('customers/show'));
    });

    it('prevents branch-admin from viewing another branch customer', function () {
        $otherBranch = Branch::factory()->create();
        $customer = Customer::factory()->create(['branch_id' => $otherBranch->id]);

        $this->get(route('customers.show', $customer))->assertForbidden();
    });

    // ── UPDATE ─────────────────────────────────────────────────────

    it('updates a customer', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);

        $this->put(route('customers.update', $customer), [
            'full_name' => 'اسم محدّث',
            'phone' => '0598765432',
            'customer_type' => 'individual',
            'is_active' => true,
        ])->assertRedirect(route('customers.show', $customer));

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
            'full_name' => 'اسم محدّث',
        ]);
    });

    it('lets an employee update a customer of their branch, not of another', function () {
        $employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $employee->addRole('employee');
        $this->actingAs($employee);

        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);
        $foreign = Customer::factory()->create(['branch_id' => Branch::factory()->create()->id]);
        $data = ['full_name' => 'اسم مصحّح', 'phone' => '0598765432', 'customer_type' => 'individual'];

        $this->put(route('customers.update', $foreign), $data)->assertForbidden();
        $this->put(route('customers.update', $customer), $data)->assertSessionHasNoErrors()->assertRedirect();

        expect($customer->refresh()->full_name)->toBe('اسم مصحّح');
    });

    it('keeps a corporate customer for the branch manager alone', function () {
        $corporate = Customer::factory()->create([
            'branch_id' => $this->branch->id, 'customer_type' => 'corporate', 'company_name' => 'شركة', 'full_name' => 'اسم قديم',
        ]);
        $data = ['full_name' => 'اسم جديد', 'phone' => $corporate->phone, 'customer_type' => 'corporate', 'company_name' => 'شركة'];
        $canEdit = fn (bool $expected) => $this->get(route('customers.index', ['type' => 'corporate']))
            ->assertInertia(fn ($page) => $page->has('items.data', 1)->where('items.data.0.canEdit', $expected));

        $manager = auth()->user();
        $employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $employee->addRole('employee');

        $this->actingAs($employee);
        $canEdit(false);
        $this->put(route('customers.update', $corporate), $data)->assertForbidden();
        $this->patch(route('customers.toggle-status', $corporate))->assertForbidden();
        expect($corporate->refresh()->full_name)->toBe('اسم قديم');

        $this->actingAs($manager);
        $canEdit(true);
        $this->put(route('customers.update', $corporate), $data)->assertRedirect();
        expect($corporate->refresh()->full_name)->toBe('اسم جديد');
    });

    // ── TOGGLE STATUS ──────────────────────────────────────────────

    it('toggles customer active status', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id, 'is_active' => true]);

        $this->patch(route('customers.toggle-status', $customer))
            ->assertRedirect(route('customers.index'));

        expect(account($customer)->is_active)->toBeFalse();
    });

    // ── DELETE ─────────────────────────────────────────────────────

    it('unlinks a customer with no invoices from the branch admin branch only', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);
        $customer->attachTo(Branch::factory()->create()->id);

        $this->delete(route('customers.destroy', $customer))
            ->assertRedirect(route('customers.index'));

        expect($customer->accounts()->pluck('branch_id')->all())->not->toContain($this->branch->id)
            ->and($customer->fresh()->trashed())->toBeFalse();
    });

    it('lets the super admin delete a customer with no invoices from every branch', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);

        $this->actingAs(makeSuperAdmin())->delete(route('customers.destroy', $customer))
            ->assertRedirect(route('customers.index'));

        $this->assertSoftDeleted('customers', ['id' => $customer->id]);
    });

    it('prevents employee from deleting a customer', function () {
        $employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $employee->addRole('employee');
        $this->actingAs($employee);

        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);

        $this->delete(route('customers.destroy', $customer))->assertForbidden();
    });

    it('prevents branch-admin from deleting another branch customer', function () {
        $otherBranch = Branch::factory()->create();
        $customer = Customer::factory()->create(['branch_id' => $otherBranch->id]);

        $this->delete(route('customers.destroy', $customer))->assertForbidden();
    });

    // ── MERGE ──────────────────────────────────────────────────────

    it('merges secondary customer into primary and soft-deletes secondary', function () {
        $primary = Customer::factory()->create([
            'branch_id' => $this->branch->id,
            'points_balance' => 100,
        ]);
        $secondary = Customer::factory()->create([
            'branch_id' => $this->branch->id,
            'points_balance' => 50,
        ]);

        $this->post(route('customers.merge', $primary), [
            'secondary_customer_id' => $secondary->id,
        ])->assertRedirect(route('customers.show', $primary));

        $primary->refresh();
        expect(account($primary)->points_balance)->toBe(150);
        $this->assertSoftDeleted('customers', ['id' => $secondary->id]);
    });

    it('fails to merge a customer with itself', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id]);

        $this->post(route('customers.merge', $customer), [
            'secondary_customer_id' => $customer->id,
        ])->assertSessionHasErrors(['secondary_customer_id']);
    });

    it('prevents employee from merging customers', function () {
        $employee = User::factory()->create(['branch_id' => $this->branch->id]);
        $employee->addRole('employee');
        $this->actingAs($employee);

        $primary = Customer::factory()->create(['branch_id' => $this->branch->id]);
        $secondary = Customer::factory()->create(['branch_id' => $this->branch->id]);

        $this->post(route('customers.merge', $primary), [
            'secondary_customer_id' => $secondary->id,
        ])->assertForbidden();
    });

    // ── OUTSTANDING BALANCE REPORT ─────────────────────────────────

    it('renders outstanding balance report page', function () {
        $this->get(route('customers.outstanding-balance'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('customers/outstanding-balance'));
    });

    // ── BRANCH COLUMN (super-admin only) ───────────────────────────

    it('exposes the branch column and picker to a super admin', function () {
        $this->actingAs(makeSuperAdmin());

        Customer::factory()->create(['branch_id' => $this->branch->id]);

        $this->get(route('customers.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('items.data.0.branchName', $this->branch->name)
                ->has('branches', 1));
    });

    it('hides the branch column from non super admins', function () {
        Customer::factory()->create(['branch_id' => $this->branch->id]);

        $this->get(route('customers.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->missing('items.data.0.branchName'));
    });

    it('lets a super admin narrow the customer list to one branch', function () {
        $this->actingAs(makeSuperAdmin());

        $other = Branch::factory()->create();
        Customer::factory()->create(['branch_id' => $this->branch->id]);
        Customer::factory()->create(['branch_id' => $other->id]);

        $this->get(route('customers.index', ['branch_id' => $other->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('items.data', 1)
                ->where('items.data.0.branchName', $other->name));
    });

    it('ignores a branch_id filter from a branch-scoped role', function () {
        $other = Branch::factory()->create();
        Customer::factory()->create(['branch_id' => $this->branch->id]);
        Customer::factory()->create(['branch_id' => $other->id]);

        $this->get(route('customers.index', ['branch_id' => $other->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('items.data', 1));
    });

    it('includes the branch column in the super admin excel export', function () {
        $this->actingAs(makeSuperAdmin());

        $other = Branch::factory()->create();
        Customer::factory()->create(['branch_id' => $this->branch->id, 'full_name' => 'أحمد']);
        Customer::factory()->create(['branch_id' => $other->id, 'full_name' => 'باسم']);

        Excel::fake();

        $this->get(route('customers.export'))->assertOk();

        Excel::assertDownloaded('customers.xlsx', function (CustomersExport $export) use ($other) {
            expect($export->headings())->toContain('الفرع');

            // Name, phone, then branch — every branch is in scope for a super-admin.
            expect($export->collection()->pluck(2)->all())
                ->toBe([$this->branch->name, $other->name]);

            return true;
        });
    });

    it('omits the branch column from a branch-scoped excel export', function () {
        Customer::factory()->create(['branch_id' => $this->branch->id]);

        Excel::fake();

        $this->get(route('customers.export'))->assertOk();

        Excel::assertDownloaded('customers.xlsx', function (CustomersExport $export) {
            expect($export->headings())->not->toContain('الفرع');
            expect($export->collection()->first())->toHaveCount(7);

            return true;
        });
    });

    it('exports only the customers the screen filters to, across every page', function () {
        $this->actingAs(makeSuperAdmin());

        $other = Branch::factory()->create();
        Customer::factory()->create(['branch_id' => $this->branch->id, 'full_name' => 'أحمد سالم']);
        Customer::factory()->create(['branch_id' => $this->branch->id, 'full_name' => 'باسم']);
        Customer::factory()->create(['branch_id' => $other->id, 'full_name' => 'أحمد خالد']);

        Excel::fake();

        $this->get(route('customers.export', ['branch_id' => $this->branch->id, 'search' => 'أحمد', 'page' => 2]))
            ->assertOk();

        Excel::assertDownloaded('customers.xlsx', function (CustomersExport $export) {
            expect($export->collection()->pluck(0)->all())->toBe(['أحمد سالم']);

            return true;
        });
    });

    // ── FACTORY STATES ─────────────────────────────────────────────

    it('creates bronze tier customer via factory', function () {
        $customer = Customer::factory()->bronze()->create(['branch_id' => $this->branch->id]);

        expect(account($customer)->tier)->toBe(CustomerTierEnum::Bronze);
        expect((float) account($customer)->cumulative_spend)->toBeGreaterThanOrEqual(500);
    });

    it('creates gold tier customer via factory', function () {
        $customer = Customer::factory()->gold()->create(['branch_id' => $this->branch->id]);

        expect(account($customer)->tier)->toBe(CustomerTierEnum::Gold);
    });

    it('creates corporate customer via factory', function () {
        $customer = Customer::factory()->corporate()->create(['branch_id' => $this->branch->id]);

        expect($customer->customer_type)->toBe(CustomerTypeEnum::Corporate);
        expect($customer->company_name)->not->toBeNull();
    });
});
