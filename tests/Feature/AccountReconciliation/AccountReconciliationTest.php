<?php

use App\Enums\Roles;
use App\Models\AccountReconciliation;
use App\Models\Branch;
use App\Models\CardType;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\NetworkDevice;
use App\Models\PaymentMethod;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// Task 121 — account reconciliation: the entered devices + the automatic − the system net.
describe('Account reconciliation', function () {
    beforeEach(function () {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->branchAdmin = User::factory()->create();
        $this->branchAdmin->addRole(Roles::BRANCH_ADMIN->value);
        $this->branch = Branch::factory()->create(['owner_id' => $this->branchAdmin->id]);
        $this->branchAdmin->update(['branch_id' => $this->branch->id]);
        $this->accountant = User::factory()->create(['branch_id' => $this->branch->id]);
        $this->accountant->addRole(Roles::ACCOUNTANT->value);
        $this->otherBranch = Branch::factory()->create();

        $this->mada = PaymentMethod::factory()->network()->create(['name' => 'مدى']);
        $this->rajhi = PaymentMethod::factory()->create(['name' => 'الراجحي']);
        $this->cash = PaymentMethod::factory()->cash()->create(['name' => 'نقد']);

        $this->sell = fn (PaymentMethod $method, float $total) => ServiceInvoice::create([
            'invoice_number' => 'SINV-T-'.fake()->unique()->numberBetween(1, 999999),
            'branch_id' => $this->branch->id,
            'user_id' => $this->branchAdmin->id,
            'subtotal' => $total,
            'vat_pct' => 0,
            'vat_amount' => 0,
            'total_amount' => $total,
            'employee_commission' => 0,
            'status' => 'paid',
            'paid_at' => now(),
            'payment_method_id' => $method->id,
        ]);

        // Task 146: a row = device + card type (mada, Visa, Mastercard from the migration).
        $this->device = NetworkDevice::create([
            'branch_id' => $this->branch->id, 'payment_method_id' => $this->mada->id,
            'name' => 'جهاز الشبكة 1', 'number' => '123456', 'is_default' => true,
        ]);
        $this->cardTypes = CardType::orderBy('id')->get();

        $this->save = fn (User $as, array $amounts, array $extra = []) => $this->actingAs($as)
            ->post(route('finance.reconciliation.store'), [
                'date' => today()->toDateString(),
                'devices' => array_map(fn ($a, $i) => [
                    'network_device_id' => $this->device->id,
                    'card_type_id' => $this->cardTypes[$i]->id,
                    'amount' => $a,
                ], $amounts, array_keys($amounts)),
                ...$extra,
            ]);
    });

    // The client's three examples to the letter: net 1000, automatic 500 (Al Rajhi), network 500 in
    // the system.
    it('reports matched, shortage and surplus', function (array $devices, int $difference) {
        ($this->sell)($this->mada, 500);
        ($this->sell)($this->rajhi, 500);

        ($this->save)($this->accountant, $devices)->assertRedirect()->assertSessionHasNoErrors();
        $reconciliation = AccountReconciliation::sole();

        $this->actingAs($this->branchAdmin)
            ->post(route('finance.reconciliation.approve', $reconciliation))
            ->assertRedirect();

        $this->actingAs($this->accountant)
            ->get(route('finance.reconciliation.index'))
            ->assertInertia(fn ($page) => $page
                ->component('finance/reconciliation/index')
                ->where('figures.systemNet', 1000)
                ->where('figures.autoTotal', 500)
                ->where('figures.frozen', true)
                ->where('history.data.0.difference', $difference)
                // Task 180: what has to be matched = the system net − the automatic.
                ->where('history.data.0.networkSystem', 500));
    })->with([
        'مطابق — جهازان لنفس الطريقة' => [[200, 300], 0],
        'عجز 100' => [[400], -100],
        'زيادة 100' => [[600], 100],
    ]);

    it('pulls net cash automatically, cash expenses included', function () {
        ($this->sell)($this->cash, 300);
        ($this->sell)($this->mada, 200);
        Expense::factory()->create([
            'branch_id' => $this->branch->id,
            'user_id' => $this->accountant->id,
            'expense_category_id' => ExpenseCategory::factory(),
            'total' => 50,
            'paid_from' => 'cash_drawer',
            'date' => today()->toDateString(),
        ]);

        $this->actingAs($this->accountant)
            ->get(route('finance.reconciliation.index'))
            ->assertInertia(fn ($page) => $page
                // Task 158: the network (system) card = 450 − 250 = 200 (mada) — it relies on this
                // invariant.
                ->where('figures.systemNet', 450)
                ->where('figures.autoTotal', 250)
                ->where('figures.frozen', false)
                ->where('reconciliation', null));
    });

    it('freezes the system figures at approval', function () {
        ($this->sell)($this->rajhi, 500);
        ($this->save)($this->accountant, [0]);
        $this->actingAs($this->branchAdmin)->post(route('finance.reconciliation.approve', AccountReconciliation::sole()));

        ($this->sell)($this->rajhi, 999);

        $this->actingAs($this->accountant)
            ->get(route('finance.reconciliation.index'))
            ->assertInertia(fn ($page) => $page->where('figures.systemNet', 500));

        // Unapproving makes them live again.
        $this->actingAs($this->branchAdmin)->post(route('finance.reconciliation.unapprove', AccountReconciliation::sole()));
        $this->actingAs($this->accountant)
            ->get(route('finance.reconciliation.index'))
            ->assertInertia(fn ($page) => $page->where('figures.systemNet', 1499)->where('figures.frozen', false)
                ->where('history.data.0.networkSystem', null));
    });

    // Task 283 — client answer: editing the refund is allowed, and its day's approved
    // reconciliation is marked.
    it('flags an approved reconciliation when a refund of its day is revised, and clears the flag', function () {
        $invoice = ($this->sell)($this->mada, 500);
        $refund = Refund::create([
            'branch_id' => $this->branch->id, 'user_id' => $this->branchAdmin->id, 'source_type' => 'service',
            'invoice_id' => $invoice->id, 'invoice_type' => ServiceInvoice::class,
            'amount' => 100, 'reason' => 'مرتجع', 'payment_method_id' => $this->mada->id,
        ]);
        ($this->save)($this->accountant, [400]);
        $reconciliation = AccountReconciliation::sole();
        $this->actingAs($this->branchAdmin)->post(route('finance.reconciliation.approve', $reconciliation));

        $revise = fn (float $amount, PaymentMethod $method) => $this->actingAs($this->branchAdmin)
            ->patch(route('refunds.update', $refund), ['amount' => $amount, 'payment_method_id' => $method->id, 'reason' => 'تصحيح'])
            ->assertSessionHasNoErrors();
        $page = fn (?int $changedNet) => $this->get(route('finance.reconciliation.index'))->assertInertia(fn ($page) => $page
            ->where('figures.systemNet', 400)
            ->where('figures.changedNet', $changedNet)
            ->where('history.data.0.changed', $changedNet !== null));

        $page(null);
        $revise(50, $this->mada);
        $page(450);
        // Restored as it was ⇒ the mark is lifted; and the method alone moves the amount to the
        // automatic ⇒ marked.
        $revise(100, $this->mada);
        $page(null);
        $revise(100, $this->rajhi);
        $page(400);

        $this->post(route('finance.reconciliation.unapprove', $reconciliation));
        $this->post(route('finance.reconciliation.approve', $reconciliation));
        $page(null);
    });

    it('locks an approved reconciliation and keeps approval from the accountant', function () {
        ($this->save)($this->accountant, [100]);
        $reconciliation = AccountReconciliation::sole();

        $this->actingAs($this->accountant)
            ->post(route('finance.reconciliation.approve', $reconciliation))
            ->assertForbidden();

        $this->actingAs($this->branchAdmin)->post(route('finance.reconciliation.approve', $reconciliation));

        ($this->save)($this->accountant, [999])->assertSessionHasErrors('devices');
        expect((float) $reconciliation->fresh()->devices_total)->toBe(100.0);
    });

    it('pins the accountant to their branch and accepts that branch\'s live devices only', function () {
        ($this->save)($this->accountant, [100], ['branch' => $this->otherBranch->id]);
        expect(AccountReconciliation::sole()->branch_id)->toBe($this->branch->id);

        $foreign = NetworkDevice::create([
            'branch_id' => $this->otherBranch->id, 'payment_method_id' => $this->mada->id, 'name' => 'x', 'number' => '9',
        ]);
        $deleted = NetworkDevice::create([
            'branch_id' => $this->branch->id, 'payment_method_id' => $this->mada->id, 'name' => 'y', 'number' => '8',
        ]);
        $deleted->delete();

        foreach ([$foreign, $deleted] as $device) {
            $this->actingAs($this->accountant)
                ->post(route('finance.reconciliation.store'), [
                    'date' => today()->toDateString(),
                    'devices' => [['network_device_id' => $device->id, 'card_type_id' => $this->cardTypes[0]->id, 'amount' => 10]],
                ])
                ->assertSessionHasErrors('devices.0.network_device_id');
        }
    });

    // Task 146 — a device carries its method and number, and the default is filled into a new
    // reconciliation.
    it('snapshots the device method and number, and offers the default device', function () {
        ($this->save)($this->accountant, [500, 200])->assertSessionHasNoErrors();

        expect(AccountReconciliation::sole()->devices()->orderBy('id')->get(['payment_method_id', 'device_label', 'card_type_id', 'amount'])->toArray())
            ->toBe([
                ['payment_method_id' => $this->mada->id, 'device_label' => '123456', 'card_type_id' => $this->cardTypes[0]->id, 'amount' => '500.00'],
                ['payment_method_id' => $this->mada->id, 'device_label' => '123456', 'card_type_id' => $this->cardTypes[1]->id, 'amount' => '200.00'],
            ])
            ->and((float) AccountReconciliation::sole()->devices_total)->toBe(700.0);

        $this->actingAs($this->accountant)
            ->get(route('finance.reconciliation.index', ['date' => today()->subDay()->toDateString()]))
            ->assertInertia(fn ($page) => $page
                ->where('networkDevices.0.id', $this->device->id)
                ->where('networkDevices.0.isDefault', true)
                ->where('cardTypes.0.name', 'مدى')
                ->has('cardTypes', 3));
    });

    // Task 156 — more than one balancing for the same device.
    it('keeps two settlements of the same device and card type, in order', function () {
        $row = fn (float $amount) => ['network_device_id' => $this->device->id, 'card_type_id' => $this->cardTypes[0]->id, 'amount' => $amount];

        $this->actingAs($this->accountant)
            ->post(route('finance.reconciliation.store'), ['date' => today()->toDateString(), 'devices' => [$row(50), $row(30)]])
            ->assertSessionHasNoErrors();

        $this->get(route('finance.reconciliation.index'))
            ->assertInertia(fn ($page) => $page
                ->has('reconciliation.devices', 2)
                ->where('reconciliation.devices.0.amount', 50)
                ->where('reconciliation.devices.1.amount', 30));

        expect((float) AccountReconciliation::firstOrFail()->devices_total)->toBe(80.0);
    });

    it('keeps rows saved before task 146 when the day is saved again', function () {
        $reconciliation = AccountReconciliation::create([
            'branch_id' => $this->branch->id, 'date' => today()->toDateString(), 'created_by' => $this->accountant->id,
        ]);
        $reconciliation->devices()->create(['payment_method_id' => $this->mada->id, 'device_label' => 'قديم', 'amount' => 50]);

        ($this->save)($this->accountant, [100])->assertSessionHasNoErrors();

        expect($reconciliation->devices()->count())->toBe(2)
            ->and((float) $reconciliation->fresh()->devices_total)->toBe(150.0);
    });

    it('keeps another branch\'s reconciliation from its branch admin', function () {
        $other = AccountReconciliation::create([
            'branch_id' => $this->otherBranch->id,
            'date' => today()->toDateString(),
            'created_by' => $this->branchAdmin->id,
        ]);

        $this->actingAs($this->branchAdmin)
            ->post(route('finance.reconciliation.approve', $other))
            ->assertForbidden();
    });

    // Task 144: the client's example — a surplus and two shortages ⇒ the difference is a shortage;
    // the unapproved and those outside the range do not enter.
    it('totals the approved surplus and shortage within the history range', function () {
        $row = fn (string $date, float $devices, bool $approved = true) => AccountReconciliation::create([
            'branch_id' => $this->branch->id,
            'date' => $date,
            'created_by' => $this->branchAdmin->id,
            'system_net' => 1000,
            'auto_total' => 0,
            'devices_total' => $devices,
            'approved_at' => $approved ? now() : null,
        ]);
        $row('2026-09-01', 1100);
        $row('2026-09-02', 950);
        $row('2026-09-03', 919.95);
        $row('2026-09-04', 500, approved: false);
        $row('2026-08-31', 5000);

        $this->actingAs($this->branchAdmin)
            ->get(route('finance.reconciliation.index', ['history_from' => '2026-09-01', 'history_to' => '2026-09-30']))
            ->assertInertia(fn ($page) => $page
                ->where('historyTotals.surplus', 100)
                ->where('historyTotals.shortage', 130.05)
                ->where('historyTotals.net', -30.05)
                ->where('historyTotals.pending', 1)
                ->has('history.data', 4));
    });
});
