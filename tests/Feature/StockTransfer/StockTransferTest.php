<?php

use App\Actions\StockMovement\RecordStockMovementAction;
use App\Enums\Roles;
use App\Enums\StockMovementTypeEnum;
use App\Enums\StockTransferStatusEnum;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductMaster;
use App\Models\StockTransfer;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;

beforeEach(function () {
    $this->withoutVite();
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->sender = Branch::factory()->create();
    $this->receiver = Branch::factory()->create();

    $this->senderAccountant = User::factory()->create(['branch_id' => $this->sender->id]);
    $this->senderAccountant->addRole(Roles::ACCOUNTANT->value);

    $this->receiverAdmin = User::factory()->create();
    $this->receiverAdmin->addRole(Roles::BRANCH_ADMIN->value);
    $this->receiver->update(['owner_id' => $this->receiverAdmin->id]);
    $this->receiver->syncLinks([$this->sender->id]);

    $this->source = Product::factory()->create(['branch_id' => $this->sender->id, 'cost_price' => 4, 'selling_price' => 9, 'current_stock' => 0]);
    app(RecordStockMovementAction::class)->handle($this->source, StockMovementTypeEnum::OPENING_STOCK, 20, ['created_by' => $this->senderAccountant->id]);

    // Task 302: a branch requests only what is linked to it.
    $this->mine = Product::create(['product_master_id' => $this->source->product_master_id, 'branch_id' => $this->receiver->id, 'cost_price' => 4, 'selling_price' => 9]);
});

function requestTransfer(float $qty = 10): StockTransfer
{
    test()->actingAs(test()->receiverAdmin)
        ->post(route('inventory.stock-transfers.store'), [
            'from_branch_id' => test()->sender->id,
            'lines' => [['product_id' => test()->source->id, 'qty' => $qty]],
        ])->assertSessionHasNoErrors();

    return StockTransfer::latest('id')->first();
}

it('runs the full cycle: request, ship less, receive less with a reason', function () {
    $transfer = requestTransfer(10);
    $line = $transfer->lines()->sole();
    expect($transfer->status)->toBe(StockTransferStatusEnum::REQUESTED)
        ->and($transfer->transfer_number)->toStartWith('TR-');

    // The sender hands over 8 of 10 according to what is available.
    $this->actingAs($this->senderAccountant)
        ->post(route('inventory.stock-transfers.ship', $transfer), ['lines' => [['id' => $line->id, 'shipped_qty' => 8]]])
        ->assertSessionHasNoErrors();

    expect($this->source->fresh()->current_stock)->toBe(12.0)
        ->and($transfer->fresh()->status)->toBe(StockTransferStatusEnum::IN_TRANSIT);

    $this->actingAs($this->receiverAdmin)->post(route('inventory.stock-transfers.receive', $transfer), [
        'lines' => [['id' => $line->id, 'received_qty' => 7]],
    ])->assertSessionHasErrors("lines.{$line->id}");

    $this->post(route('inventory.stock-transfers.receive', $transfer), [
        'lines' => [['id' => $line->id, 'received_qty' => 7, 'note' => 'كرتون تالف']],
    ])->assertSessionHasNoErrors();

    $mine = Product::where('branch_id', $this->receiver->id)->sole();
    $line->refresh();
    expect($mine->product_master_id)->toBe($this->source->product_master_id)
        ->and($mine->current_stock)->toBe(7.0)
        ->and($line->lost_qty)->toBe(1.0)
        ->and($line->note)->toBe('كرتون تالف')
        ->and($transfer->fresh()->status)->toBe(StockTransferStatusEnum::RECEIVED)
        ->and($mine->stockMovements()->sole()->unit_cost)->toEqual('4.00');
});

it('shows the shipped quantity as in transit on the receiver row', function () {
    $transfer = requestTransfer(5);

    $this->actingAs($this->senderAccountant)
        ->post(route('inventory.stock-transfers.ship', $transfer), ['lines' => [['id' => $transfer->lines()->value('id'), 'shipped_qty' => 5]]]);

    $row = Product::query()->select('products.*')->withInTransit()->find($this->mine->id);
    expect((float) $row->in_transit)->toBe(5.0)
        ->and($row->current_stock)->toBe(0.0);
});

it('refuses shipping more than requested or than in stock', function () {
    // The balance dropped after the request, which is capped at it (Task 310).
    $transfer = requestTransfer(20);
    app(RecordStockMovementAction::class)->handle($this->source, StockMovementTypeEnum::ADJUSTMENT_OUT, 5, ['created_by' => $this->senderAccountant->id]);
    $lineId = $transfer->lines()->value('id');

    $this->actingAs($this->senderAccountant)
        ->post(route('inventory.stock-transfers.ship', $transfer), ['lines' => [['id' => $lineId, 'shipped_qty' => 30]]])
        ->assertSessionHasErrors("lines.{$lineId}");

    $this->post(route('inventory.stock-transfers.ship', $transfer), ['lines' => [['id' => $lineId, 'shipped_qty' => 16]]])
        ->assertSessionHasErrors("lines.{$lineId}");

    expect($this->source->fresh()->current_stock)->toBe(15.0);
});

it('refuses requesting more than the sender has, or a product not linked to the branch (tasks 302, 310)', function () {
    $foreign = Product::factory()->create(['branch_id' => $this->sender->id]);
    $request = fn (int $product, float $qty) => $this->actingAs($this->receiverAdmin)->post(route('inventory.stock-transfers.store'), [
        'from_branch_id' => $this->sender->id, 'lines' => [['product_id' => $product, 'qty' => $qty]],
    ]);

    $request($this->source->id, 20.5)->assertSessionHasErrors(['lines.0.qty' => 'المتوفر 20 فقط.']);
    $request($foreign->id, 1)->assertSessionHasErrors('lines.0.product_id');
    expect(StockTransfer::count())->toBe(0);

    $this->get(route('inventory.stock-transfers.index', ['from_branch' => $this->sender->id]))
        ->assertInertia(fn ($page) => $page->reloadOnly('sourceProducts', fn ($reload) => $reload
            ->where('sourceProducts', fn ($products) => collect($products)->pluck('id')->all() === [$this->source->id])));
});

it('counts the transfers waiting for the branch and names the other branch on the movement (tasks 311, 313)', function () {
    $pending = fn (User $user, int $count) => $this->actingAs($user)->get(route('inventory.stock-transfers.index'))
        ->assertInertia(fn ($page) => $page->where('pendingCounts.stockTransfers', $count));
    $transfer = requestTransfer(5);
    $lineId = $transfer->lines()->value('id');
    $pending($this->senderAccountant, 1);
    $pending($this->receiverAdmin, 0);

    $this->actingAs($this->senderAccountant)->post(route('inventory.stock-transfers.ship', $transfer), ['lines' => [['id' => $lineId, 'shipped_qty' => 5]]]);
    $pending($this->senderAccountant, 0);
    $pending($this->receiverAdmin, 1);

    $this->post(route('inventory.stock-transfers.receive', $transfer), ['lines' => [['id' => $lineId, 'received_qty' => 5]]])->assertSessionHasNoErrors();
    $pending($this->receiverAdmin, 0);

    foreach ([[$this->receiverAdmin, 'transfer_in', $this->sender], [$this->senderAccountant, 'transfer_out', $this->receiver]] as [$user, $type, $other]) {
        $this->actingAs($user)->get(route('inventory.stock-movements.index', ['type' => $type]))
            ->assertInertia(fn ($page) => $page->where('items.data.0.type', $type)->where('items.data.0.transferBranch', $other->name));
    }
});

it('keeps each step to its own branch', function () {
    $transfer = requestTransfer();
    $lineId = $transfer->lines()->value('id');

    // The receiver does not hand over their own request, and the sender does not cancel it.
    $this->actingAs($this->receiverAdmin)
        ->post(route('inventory.stock-transfers.ship', $transfer), ['lines' => [['id' => $lineId, 'shipped_qty' => 1]]])
        ->assertForbidden();
    $this->actingAs($this->senderAccountant)->post(route('inventory.stock-transfers.cancel', $transfer))->assertForbidden();

    // Rejection needs a reason.
    $this->post(route('inventory.stock-transfers.reject', $transfer), [])->assertSessionHasErrors('reason');
    $this->post(route('inventory.stock-transfers.reject', $transfer), ['reason' => 'غير متوفر'])->assertSessionHasNoErrors();
    expect($transfer->fresh()->status)->toBe(StockTransferStatusEnum::REJECTED)
        ->and($this->source->fresh()->current_stock)->toBe(20.0);
});

it('lets the super admin see every transfer', function () {
    requestTransfer();
    $superAdmin = User::factory()->create();
    $superAdmin->addRole(Roles::SUPER_ADMIN->value);

    $this->actingAs($superAdmin)->get(route('inventory.stock-transfers.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('inventory/stock-transfers/index')->has('transfers.data', 1));

    expect(ProductMaster::count())->toBe(1);
});

it('filters transfers by product and «open», and preselects the product of a quick request (task 267)', function () {
    $open = requestTransfer(5);
    $done = requestTransfer(3);
    $done->update(['status' => StockTransferStatusEnum::CANCELLED]);
    $other = Product::factory()->create(['branch_id' => $this->sender->id, 'current_stock' => 1]);
    Product::factory()->create(['branch_id' => $this->receiver->id, 'product_master_id' => $other->product_master_id]);
    $this->post(route('inventory.stock-transfers.store'), ['from_branch_id' => $this->sender->id, 'lines' => [['product_id' => $other->id, 'qty' => 1]]])->assertSessionHasNoErrors();
    $master = $this->source->product_master_id;

    $this->get(route('inventory.stock-transfers.index', ['master' => $master, 'status' => 'open']))
        ->assertInertia(fn ($page) => $page->count('transfers.data', 1)
            ->where('transfers.data.0.id', $open->id)
            ->where('masterName', ProductMaster::find($master)->name));
    $this->get(route('inventory.stock-transfers.index', ['master' => $master]))
        ->assertInertia(fn ($page) => $page->count('transfers.data', 2));

    // "Request a transfer to my branch": the sender's items carry their card, so the UI picks the
    // cell's item.
    $this->get(route('inventory.stock-transfers.index', ['request_master' => $master, 'from_branch' => $this->sender->id]))
        ->assertInertia(fn ($page) => $page->where('filters.request_master', (string) $master)
            ->reloadOnly('sourceProducts', fn ($reload) => $reload->where('sourceProducts', fn ($products) => collect($products)->contains('masterId', $master))));

    // Requesting a transfer is for the branch's staff alone (StockTransferPolicy::create), so the
    // option does not appear for the super admin.
    $this->get(route('inventory.products.index'))->assertInertia(fn ($page) => $page->where('canRequestTransfer', true));
    $superAdmin = User::factory()->create();
    $superAdmin->addRole(Roles::SUPER_ADMIN->value);
    $this->actingAs($superAdmin)->get(route('inventory.products.index'))->assertInertia(fn ($page) => $page->where('canRequestTransfer', false));
});

it('suggests a transfer from a branch with surplus before purchasing (task 268)', function () {
    // Alnaasik has 100 with a minimum of 30, and Al-Dhahabiya zero ⇒ a surplus of 70 is suggested
    // for transfer.
    app(RecordStockMovementAction::class)->handle($this->source, StockMovementTypeEnum::ADJUSTMENT_IN, 80, ['created_by' => $this->senderAccountant->id]);
    $this->source->update(['min_stock_level' => 30]);
    $mine = $this->mine;
    $expected = [['master' => $mine->product_master_id, 'branchId' => $this->sender->id, 'branch' => $this->sender->name, 'qty' => 70]];

    $this->actingAs($this->receiverAdmin)->get(route('purchase-requests.index'))
        ->assertInertia(fn ($page) => $page
            ->where('canRequestTransfer', true)
            ->where('products', fn ($products) => collect($products)->firstWhere('id', $mine->id)['surplus'] == $expected));

    $this->get(route('inventory.purchase-orders.index'))
        ->assertInertia(fn ($page) => $page
            ->where('products', fn ($products) => collect($products)->firstWhere('id', $mine->id)['surplus'] == $expected));
});

describe('branch links (task 309)', function () {
    it('links both ways from the branch form, and an empty choice makes the branch independent', function () {
        $superAdmin = User::factory()->create();
        $superAdmin->addRole(Roles::SUPER_ADMIN->value);
        $third = Branch::factory()->create();
        $payload = fn (string $ids) => [...$this->receiver->only(['name', 'city_id', 'vat_rate_override']), 'linked_branch_ids' => $ids];

        $this->actingAs($superAdmin)->put(route('branches.update', $this->receiver), $payload("{$third->id}"))->assertSessionHasNoErrors();
        expect(Branch::links()->all())->toEqual([$this->receiver->id => [$third->id], $third->id => [$this->receiver->id]]);

        $this->put(route('branches.update', $this->receiver), $payload("{$this->receiver->id}"))->assertSessionHasErrors('linked_branch_ids.0');
        $this->patch(route('branches.toggle-status', $this->receiver));
        expect(Branch::links())->toHaveCount(2);

        $this->put(route('branches.update', $third), [...$third->only(['name', 'city_id', 'vat_rate_override']), 'linked_branch_ids' => ''])->assertSessionHasNoErrors();
        expect(Branch::links())->toBeEmpty();
    });

    it('offers and accepts the linked branches alone', function () {
        Branch::factory()->create();
        $index = fn () => $this->actingAs($this->receiverAdmin)->get(route('inventory.stock-transfers.index'));
        $index()->assertInertia(fn ($page) => $page->count('branches', 1)->where('branches.0.id', $this->sender->id));

        $this->receiver->syncLinks([]);
        $index()->assertInertia(fn ($page) => $page->count('branches', 0));
        $this->post(route('inventory.stock-transfers.store'), [
            'from_branch_id' => $this->sender->id,
            'lines' => [['product_id' => $this->source->id, 'qty' => 1]],
        ])->assertSessionHasErrors('from_branch_id');
        $this->get(route('purchase-requests.index'))
            ->assertInertia(fn ($page) => $page->where('products', fn ($products) => collect($products)->every(fn ($p) => $p['surplus'] === [])));
    });
});
