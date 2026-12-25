<?php

use App\Enums\InvoiceStatusEnum;
use App\Enums\Roles;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\Customer;
use App\Models\InvoiceMessage;
use App\Models\InvoicePayment;
use App\Models\PaymentMethod;
use App\Models\ProductInvoice;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceLine;
use App\Models\ServiceTemplate;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Task 92 — the additional filters on /invoices: the employee, the service type, the payment
 * method, and the catch-all option "unsettled (has a remainder)". The single dialog and the
 * combining have existed since Task 17, so the test is on the new fields and how they combine.
 */
function filterInvoice(int $branchId, int $userId, array $overrides = [], ?int $branchServiceId = null): ServiceInvoice
{
    $invoice = ServiceInvoice::create(array_merge([
        'invoice_number' => 'SINV-FLT-'.fake()->unique()->numberBetween(1, 999999),
        'branch_id' => $branchId,
        'user_id' => $userId,
        'subtotal' => 100,
        'vat_pct' => 15,
        'vat_amount' => 13.04,
        'total_amount' => 100,
        'employee_commission' => 0,
        'status' => InvoiceStatusEnum::DUE,
    ], $overrides));

    ServiceInvoiceLine::create([
        'invoice_id' => $invoice->id,
        'branch_service_id' => $branchServiceId,
        'service_name' => 'خدمة',
        'qty' => 1,
        'unit_price' => 100,
        'discount_pct' => 0,
        'subtotal' => 100,
        'commission_pct' => 0,
        'commission_amount' => 0,
    ]);

    return $invoice;
}

/**
 * A service attached to a branch. The attachment goes through the relation rather than
 * `BranchService::create()`: the model is a Pivot, so direct creation does not return a key to
 * filter by.
 */
function filterService(Branch $branch, string $name): BranchService
{
    $template = ServiceTemplate::factory()->create(['name' => $name]);
    $template->branches()->attach($branch->id, ['base_commission_pct' => 10, 'is_active' => true]);

    return BranchService::query()
        ->where('branch_id', $branch->id)
        ->where('service_template_id', $template->id)
        ->firstOrFail();
}

/** The invoice numbers in the list payload. */
function listedNumbers(array $items): array
{
    return collect($items)->pluck('invoiceNumber')->sort()->values()->all();
}

describe('Invoice list filters', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch = Branch::factory()->create(['owner_id' => $this->branchAdmin->id]);
        $this->branchAdmin->update(['branch_id' => $this->branch->id]);

        $this->alice = User::factory()->create(['branch_id' => $this->branch->id, 'name' => 'أليس']);
        $this->alice->addRole(Roles::EMPLOYEE->value);
        $this->bob = User::factory()->create(['branch_id' => $this->branch->id, 'name' => 'بدر']);
        $this->bob->addRole(Roles::EMPLOYEE->value);

        $this->cash = PaymentMethod::factory()->create(['name' => 'نقد']);
        $this->card = PaymentMethod::factory()->create(['name' => 'شبكة']);

        $this->printing = filterService($this->branch, 'طباعة');
        $this->design = filterService($this->branch, 'تصميم');
    });

    // ── The catch-all option ────────────────────────────────────────────

    it('gathers the due and the partially paid under one unsettled option', function () {
        $due = filterInvoice($this->branch->id, $this->alice->id);
        $partial = filterInvoice($this->branch->id, $this->alice->id, ['status' => InvoiceStatusEnum::PARTIALLY_PAID]);
        filterInvoice($this->branch->id, $this->alice->id, ['status' => InvoiceStatusEnum::PAID]);

        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index', ['status' => 'unsettled']))
            ->assertInertia(fn ($page) => $page->has('items.data', 2)
                ->where('items.data', fn ($rows) => listedNumbers($rows->toArray())
                    === collect([$due->invoice_number, $partial->invoice_number])->sort()->values()->all()));
    });

    it('serves the status options from the enum, so «غير مسددة» is what the server calls it', function () {
        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index'))
            ->assertInertia(fn ($page) => $page
                ->where('statusOptions.0.value', 'unsettled')
                ->where('statusOptions.3.value', 'due')
                ->where('statusOptions.3.label', 'غير مسددة'));
    });

    // Task 284 — a partial refund is a tag, not a status, so it is filtered through the refunds
    // table.
    it('filters by partial refund, across both invoice types, and unions it with the other statuses', function () {
        $refund = fn (ServiceInvoice|ProductInvoice $invoice, float $amount) => Refund::create([
            'branch_id' => $invoice->branch_id,
            'user_id' => $this->branchAdmin->id,
            'source_type' => $invoice instanceof ProductInvoice ? 'product' : 'service',
            'invoice_id' => $invoice->id,
            'invoice_type' => $invoice::class,
            'amount' => $amount,
            'reason' => 'مرتجع',
        ]);
        $paid = ['status' => InvoiceStatusEnum::PAID];

        filterInvoice($this->branch->id, $this->alice->id, $paid);
        $partial = filterInvoice($this->branch->id, $this->alice->id, $paid);
        $refund($partial, 40);
        $returned = filterInvoice($this->branch->id, $this->alice->id, ['status' => InvoiceStatusEnum::RETURNED]);
        $refund($returned, 100);
        $undone = filterInvoice($this->branch->id, $this->alice->id, $paid);
        $refund($undone, 40)->delete();
        $product = ProductInvoice::create([
            'invoice_number' => 'INV-FLT-284', 'branch_id' => $this->branch->id, 'user_id' => $this->alice->id,
            'subtotal' => 50, 'vat_pct' => 15, 'vat_amount' => 6.52, 'total_amount' => 50, 'status' => InvoiceStatusEnum::PAID,
        ]);
        $refund($product, 10);
        // A partial refund of another employee: the status "or" does not leak into the employee
        // filter.
        $refund(filterInvoice($this->branch->id, $this->bob->id, $paid), 40);

        foreach (['partial_refund' => [$partial, $product], 'partial_refund,returned' => [$partial, $product, $returned]] as $status => $expected) {
            $this->actingAs($this->branchAdmin)
                ->get(route('invoices.index', ['status' => $status, 'user_id' => $this->alice->id]))
                ->assertInertia(fn ($page) => $page
                    ->where('items.data', fn ($rows) => listedNumbers($rows->toArray())
                        === collect($expected)->pluck('invoice_number')->sort()->values()->all())
                    ->where('statusOptions', fn ($options) => collect($options)->last() == ['value' => 'partial_refund', 'label' => 'مرتجع جزئي']));
        }
    });

    // ── The four fields ───────────────────────────────────────────

    it('filters by the employee who raised the invoice', function () {
        $hers = filterInvoice($this->branch->id, $this->alice->id);
        filterInvoice($this->branch->id, $this->bob->id);

        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index', ['user_id' => $this->alice->id]))
            ->assertInertia(fn ($page) => $page->has('items.data', 1)
                ->where('items.data.0.invoiceNumber', $hers->invoice_number));
    });

    it('filters by payment method', function () {
        $paidCash = filterInvoice($this->branch->id, $this->alice->id, ['payment_method_id' => $this->cash->id]);
        filterInvoice($this->branch->id, $this->alice->id, ['payment_method_id' => $this->card->id]);

        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index', ['payment_method_id' => $this->cash->id]))
            ->assertInertia(fn ($page) => $page->has('items.data', 1)
                ->where('items.data.0.invoiceNumber', $paidCash->invoice_number));
    });

    it('filters by the service on the line, not by its printed name', function () {
        $printed = filterInvoice($this->branch->id, $this->alice->id, [], $this->printing->id);
        filterInvoice($this->branch->id, $this->alice->id, [], $this->design->id);

        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index', ['branch_service_id' => $this->printing->id]))
            ->assertInertia(fn ($page) => $page->has('items.data', 1)
                ->where('items.data.0.invoiceNumber', $printed->invoice_number));
    });

    it('drops product invoices out of the union when a service is chosen', function () {
        ProductInvoice::create([
            'invoice_number' => 'INV-FLT-001',
            'branch_id' => $this->branch->id,
            'user_id' => $this->alice->id,
            'subtotal' => 50,
            'vat_pct' => 15,
            'vat_amount' => 6.52,
            'total_amount' => 50,
            'status' => InvoiceStatusEnum::DUE,
        ]);
        $service = filterInvoice($this->branch->id, $this->alice->id, [], $this->printing->id);

        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index', ['branch_service_id' => $this->printing->id]))
            ->assertInertia(fn ($page) => $page->has('items.data', 1)
                ->where('items.data.0.invoiceNumber', $service->invoice_number));
    });

    // Task 207 — a deleted message does not keep the invoice in the filter.
    it('keeps only the invoices that carry internal notes', function () {
        $noted = filterInvoice($this->branch->id, $this->alice->id);
        InvoiceMessage::create(['service_invoice_id' => $noted->id, 'user_id' => $this->alice->id, 'body' => 'ملاحظة']);
        $deleted = filterInvoice($this->branch->id, $this->alice->id);
        InvoiceMessage::create(['service_invoice_id' => $deleted->id, 'user_id' => $this->alice->id, 'body' => 'x'])->delete();
        filterInvoice($this->branch->id, $this->alice->id);

        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index', ['messages' => 'any']))
            ->assertInertia(fn ($page) => $page->has('items.data', 1)
                ->where('items.data.0.invoiceNumber', $noted->invoice_number)
                ->where('filters.messages', 'any'));
    });

    // ── Combining ──────────────────────────────────────────────────

    it('stacks employee, service, payment method, unsettled and a date range', function () {
        $match = filterInvoice($this->branch->id, $this->alice->id, [
            'payment_method_id' => $this->cash->id,
            'status' => InvoiceStatusEnum::PARTIALLY_PAID,
        ], $this->printing->id);

        // Each of these breaks the filter on one item only.
        filterInvoice($this->branch->id, $this->bob->id, ['payment_method_id' => $this->cash->id], $this->printing->id);
        filterInvoice($this->branch->id, $this->alice->id, ['payment_method_id' => $this->card->id], $this->printing->id);
        filterInvoice($this->branch->id, $this->alice->id, ['payment_method_id' => $this->cash->id], $this->design->id);
        filterInvoice($this->branch->id, $this->alice->id, [
            'payment_method_id' => $this->cash->id,
            'status' => InvoiceStatusEnum::PAID,
        ], $this->printing->id);

        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index', [
                'user_id' => $this->alice->id,
                'branch_service_id' => $this->printing->id,
                'payment_method_id' => $this->cash->id,
                'status' => 'unsettled',
                'date_from' => today()->toDateString(),
                'date_to' => today()->toDateString(),
            ]))
            ->assertInertia(fn ($page) => $page->has('items.data', 1)
                ->where('items.data.0.invoiceNumber', $match->invoice_number));
    });

    // ── Multiple selection: "or" within a field, "and" between fields ─────────

    it('takes several values per field and matches any of them', function () {
        $printedByAlice = filterInvoice($this->branch->id, $this->alice->id, ['payment_method_id' => $this->cash->id], $this->printing->id);
        $designedByBob = filterInvoice($this->branch->id, $this->bob->id, ['payment_method_id' => $this->card->id], $this->design->id);
        $cancelled = filterInvoice($this->branch->id, $this->bob->id, ['status' => InvoiceStatusEnum::CANCELLED, 'total_amount' => 999], $this->design->id);
        // It breaks the status field alone.
        filterInvoice($this->branch->id, $this->alice->id, ['status' => InvoiceStatusEnum::PAID], $this->printing->id);

        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index', [
                'user_id' => "{$this->alice->id},{$this->bob->id}",
                'branch_service_id' => "{$this->printing->id},{$this->design->id}",
                'status' => 'unsettled,cancelled',
            ]))
            ->assertInertia(fn ($page) => $page->has('items.data', 3)
                ->where('items.data', fn ($rows) => listedNumbers($rows->toArray())
                    === collect([$printedByAlice, $designedByBob, $cancelled])->pluck('invoice_number')->sort()->values()->all())
                // The cancelled one is selected among the statuses, so it is summed.
                ->where('totals.total', 1199));

        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index', ['payment_method_id' => "{$this->cash->id},{$this->card->id}", 'status' => 'due']))
            ->assertInertia(fn ($page) => $page->has('items.data', 2));
    });

    it('matches any of several delivery buckets', function () {
        $today = filterInvoice($this->branch->id, $this->alice->id, ['delivery_at' => now()]);
        $late = filterInvoice($this->branch->id, $this->alice->id, ['delivery_at' => now()->subDays(2)]);
        filterInvoice($this->branch->id, $this->alice->id, ['delivery_at' => now()->subDay(), 'delivered_at' => now()]);
        filterInvoice($this->branch->id, $this->alice->id, ['delivery_at' => now()->addDays(3)]);

        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index', ['delivery' => 'today,overdue']))
            ->assertInertia(fn ($page) => $page->has('items.data', 2)
                ->where('items.data', fn ($rows) => listedNumbers($rows->toArray())
                    === collect([$today, $late])->pluck('invoice_number')->sort()->values()->all()));
    });

    // ── The scope of the lists ─────────────────────────────────────────────

    it('never offers a branch admin the employees of another branch', function () {
        $other = Branch::factory()->create();
        $stranger = User::factory()->create(['branch_id' => $other->id, 'name' => 'غريب']);
        $stranger->addRole(Roles::EMPLOYEE->value);

        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index'))
            ->assertInertia(fn ($page) => $page->where(
                'filterOptions.employees',
                fn ($rows) => ! collect($rows)->pluck('name')->contains('غريب')
                    && collect($rows)->pluck('name')->contains('أليس'),
            ));
    });

    it('tells a super-admin which branch each same-named service belongs to (task 101)', function () {
        $superAdmin = User::factory()->create();
        $superAdmin->addRole(Roles::SUPER_ADMIN->value);
        $this->branch->update(['name' => 'الفرع الأول']);
        $template = ServiceTemplate::factory()->create(['name' => 'طباعة جاهزة']);
        $template->branches()->attach($this->branch->id, ['base_commission_pct' => 10, 'is_active' => true]);
        $template->branches()->attach(Branch::factory()->create(['name' => 'الفرع الثاني'])->id, ['base_commission_pct' => 10, 'is_active' => true]);

        $this->actingAs($superAdmin)
            ->get(route('invoices.index'))
            ->assertInertia(fn ($page) => $page->where(
                'filterOptions.services',
                fn ($rows) => collect($rows)->pluck('name')->intersect(['طباعة جاهزة — الفرع الأول', 'طباعة جاهزة — الفرع الثاني'])->count() === 2,
            ));

        // Every option carries its branch so the filter narrows the lists when a branch is chosen —
        // and a branch manager's branch comes from owner_id, not from their column.
        $this->actingAs($superAdmin)
            ->get(route('invoices.index'))
            ->assertInertia(fn ($page) => $page
                ->where('filterOptions.employees', fn ($rows) => collect($rows)->firstWhere('id', $this->branchAdmin->id)['branchId'] == $this->branch->id)
                ->where('filterOptions.services', fn ($rows) => collect($rows)->firstWhere('name', 'طباعة جاهزة — الفرع الأول')['branchId'] == $this->branch->id));

        // The branch manager sees their branch's services alone, so there is no suffix.
        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index'))
            ->assertInertia(fn ($page) => $page->where(
                'filterOptions.services',
                fn ($rows) => collect($rows)->pluck('name')->contains('طباعة جاهزة'),
            ));
    });

    // ── Task 171: searching by customer ─────────────────────────────────

    it('finds an invoice by part of the customer name or phone (task 171)', function () {
        $customer = Customer::factory()->create(['branch_id' => $this->branch->id, 'full_name' => 'عبد الله مبروك', 'phone' => '0546576625']);
        $his = filterInvoice($this->branch->id, $this->alice->id, ['customer_id' => $customer->id]);
        filterInvoice($this->branch->id, $this->alice->id);

        // And the mobile in whatever format it was typed: spaces or +966.
        foreach (['مبروك', '657662', '+966 54 657 6625', '054 657'] as $term) {
            $this->actingAs($this->branchAdmin)
                ->get(route('invoices.index', ['search' => $term]))
                ->assertInertia(fn ($page) => $page->has('items.data', 1)
                    ->where('items.data.0.invoiceNumber', $his->invoice_number));
        }

        // The employee does not find a colleague's invoice through the same customer.
        filterInvoice($this->branch->id, $this->bob->id, ['customer_id' => $customer->id]);
        $this->actingAs($this->alice)
            ->get(route('invoices.index', ['search' => 'مبروك']))
            ->assertInertia(fn ($page) => $page->has('items.data', 1)
                ->where('items.data.0.invoiceNumber', $his->invoice_number));
    });

    // ── Search directed by the text's shape ───────────────────────────────

    it('routes the search by the shape of the term', function () {
        $target = filterInvoice($this->branch->id, $this->alice->id, ['invoice_number' => 'SINV-001-00777']);
        filterInvoice($this->branch->id, $this->bob->id, ['invoice_number' => 'SINV-001-00123']);
        ProductInvoice::create([
            'invoice_number' => 'INV-001-00777',
            'branch_id' => $this->branch->id,
            'user_id' => $this->bob->id,
            'subtotal' => 100,
            'vat_pct' => 15,
            'vat_amount' => 13.04,
            'total_amount' => 100,
            'status' => InvoiceStatusEnum::PAID,
            'paid_at' => now(),
        ]);

        $find = fn (string $term) => $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index', ['search' => $term]))
            ->assertOk()
            ->viewData('page')['props']['items']['data'];

        // A complete number in its format ← its prefix: SINV does not pick up INV and vice versa.
        expect(listedNumbers($find('SINV-001-00777')))->toBe(['SINV-001-00777'])
            ->and(listedNumbers($find('inv-001-00777')))->toBe(['INV-001-00777'])
            // Digits alone ← the invoice sequence in both tables, and Arabic digits are like Latin
            // ones.
            ->and(listedNumbers($find('777')))->toBe(['INV-001-00777', 'SINV-001-00777'])
            ->and(listedNumbers($find('٧٧٧')))->toBe(['INV-001-00777', 'SINV-001-00777'])
            // Letters ← the employee's name.
            ->and(listedNumbers($find('أليس')))->toBe([$target->invoice_number]);
    });

    it('includes both edge days of the date range', function () {
        // created_at is not in fillable, so it is stamped after creation.
        $at = fn (string $time) => tap(filterInvoice($this->branch->id, $this->alice->id))
            ->forceFill(['created_at' => $time])->saveQuietly();
        $at('2026-09-30 23:59:59');
        $at('2026-10-01 00:00:00');
        $at('2026-10-05 23:59:59');
        $at('2026-10-06 00:00:00');

        $rows = $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index', ['date_from' => '2026-10-01', 'date_to' => '2026-10-05']))
            ->viewData('page')['props']['items']['data'];

        expect(collect($rows)->pluck('createdAt')->map(fn ($d) => substr($d, 0, 10))->sort()->values()->all())
            ->toBe(['2026-10-01', '2026-10-05']);
    });

    // ── Task 169: the total row ──────────────────────────────────

    it('totals every filtered invoice, not just the visible page (task 169)', function () {
        filterInvoice($this->branch->id, $this->alice->id, ['status' => InvoiceStatusEnum::PAID, 'total_amount' => 300]);
        $partial = filterInvoice($this->branch->id, $this->alice->id, ['status' => InvoiceStatusEnum::PARTIALLY_PAID, 'total_amount' => 200]);
        InvoicePayment::create([
            'invoice_id' => $partial->id,
            'invoice_type' => ServiceInvoice::class,
            'branch_id' => $this->branch->id,
            'amount' => 50,
            'paid_at' => now(),
            'recorded_by' => $this->branchAdmin->id,
        ]);
        filterInvoice($this->branch->id, $this->alice->id, ['total_amount' => 100]); // Due
        filterInvoice($this->branch->id, $this->alice->id, ['status' => InvoiceStatusEnum::CANCELLED, 'total_amount' => 999]);
        filterInvoice($this->branch->id, $this->bob->id, ['total_amount' => 40]);
        // It exceeds one page (20), so the sum is not the sum of what is visible.
        foreach (range(1, 20) as $_) {
            filterInvoice($this->branch->id, $this->alice->id, ['status' => InvoiceStatusEnum::PAID, 'total_amount' => 10]);
        }

        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index', ['user_id' => $this->alice->id]))
            ->assertInertia(fn ($page) => $page->has('items.data', 20)
                ->where('totals.total', 800)
                ->where('totals.remaining', 250));

        // Cancelled ones are summed when that is the chosen status.
        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index', ['status' => 'cancelled']))
            ->assertInertia(fn ($page) => $page->where('totals.total', 999)->where('totals.remaining', 0));

        // And the employee sees the sum of their own invoices alone.
        $this->actingAs($this->bob)
            ->get(route('invoices.index'))
            ->assertInertia(fn ($page) => $page->where('totals.total', 40)->where('totals.remaining', 40));
    });

    // ── Task 173: the materials cost column ────────────────────────────

    it('lists the materials cost per invoice and totals it for reviewers only (task 173)', function () {
        $invoice = filterInvoice($this->branch->id, $this->alice->id, ['status' => InvoiceStatusEnum::PAID]);
        $invoice->lines()->first()->update(['materials_cost' => 350, 'materials_total' => 350]);
        ServiceInvoiceLine::create([
            'invoice_id' => $invoice->id,
            'service_name' => 'خدمة',
            'qty' => 2,
            'unit_price' => 50,
            'discount_pct' => 0,
            'subtotal' => 100,
            'commission_pct' => 0,
            'commission_amount' => 0,
            'materials_cost' => 25,
            'materials_total' => 50,
        ]);
        $cancelled = filterInvoice($this->branch->id, $this->alice->id, ['status' => InvoiceStatusEnum::CANCELLED]);
        $cancelled->lines()->first()->update(['materials_total' => 999]);
        filterInvoice($this->branch->id, $this->bob->id);

        $this->actingAs($this->branchAdmin)
            ->get(route('invoices.index', ['user_id' => $this->alice->id]))
            ->assertInertia(fn ($page) => $page
                ->where('items.data', fn ($rows) => collect($rows)->firstWhere('id', $invoice->id)['materialsTotal'] == 400)
                ->where('totals.materials', 400));

        // The employee receives neither the column nor its value nor its sum.
        $this->actingAs($this->alice)
            ->get(route('invoices.index'))
            ->assertInertia(fn ($page) => $page->missing('totals.materials')
                ->missing('items.data.0.materialsTotal'));
    });

    // ── Task 114: hours of every day ──────────────────────────────

    it('keeps the same hours of every day in the range, midnight-crossing windows included', function () {
        $at = fn (string $time) => tap(filterInvoice($this->branch->id, $this->alice->id), fn ($i) => $i
            ->forceFill(['created_at' => today()->setTimeFromTimeString($time)])->saveQuietly());
        $morning = $at('09:30');
        $evening = $at('19:15');
        $lateNight = $at('23:40');
        $pastMidnight = $at('01:05');

        $numbers = function (array $query) {
            $rows = [];
            $this->actingAs($this->branchAdmin)
                ->get(route('invoices.index', $query))
                ->assertInertia(function ($page) use (&$rows) {
                    $rows = $page->toArray()['props']['items']['data'];

                    return $page;
                });

            return $rows;
        };

        expect(listedNumbers($numbers(['time_from' => '18:00', 'time_to' => '22:00'])))
            ->toBe([$evening->invoice_number])
            ->and(listedNumbers($numbers(['time_from' => '23:00', 'time_to' => '02:00'])))
            ->toBe(collect([$lateNight->invoice_number, $pastMidnight->invoice_number])->sort()->values()->all())
            ->and(listedNumbers($numbers(['time_to' => '10:00'])))
            ->toBe(collect([$morning->invoice_number, $pastMidnight->invoice_number])->sort()->values()->all());
    });
});
