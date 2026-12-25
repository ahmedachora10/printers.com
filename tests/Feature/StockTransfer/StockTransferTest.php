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

    $this->source = Product::factory()->create(['branch_id' => $this->sender->id, 'cost_price' => 4, 'selling_price' => 9, 'current_stock' => 0]);
    app(RecordStockMovementAction::class)->handle($this->source, StockMovementTypeEnum::OPENING_STOCK, 20, ['created_by' => $this->senderAccountant->id]);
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

    // "In transit" appears for the receiver and does not enter their balance — and the row has not
    // been created yet, so it is read from the card.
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
    $mine = Product::create(['product_master_id' => $this->source->product_master_id, 'branch_id' => $this->receiver->id, 'cost_price' => 4, 'selling_price' => 9]);
    $transfer = requestTransfer(5);

    $this->actingAs($this->senderAccountant)
        ->post(route('inventory.stock-transfers.ship', $transfer), ['lines' => [['id' => $transfer->lines()->value('id'), 'shipped_qty' => 5]]]);

    $row = Product::query()->select('products.*')->withInTransit()->find($mine->id);
    expect((float) $row->in_transit)->toBe(5.0)
        ->and($row->current_stock)->toBe(0.0);
});

it('refuses shipping more than requested or than in stock', function () {
    $transfer = requestTransfer(25);
    $lineId = $transfer->lines()->value('id');

    $this->actingAs($this->senderAccountant)
        ->post(route('inventory.stock-transfers.ship', $transfer), ['lines' => [['id' => $lineId, 'shipped_qty' => 30]]])
        ->assertSessionHasErrors("lines.{$lineId}");

    $this->post(route('inventory.stock-transfers.ship', $transfer), ['lines' => [['id' => $lineId, 'shipped_qty' => 21]]])
        ->assertSessionHasErrors("lines.{$lineId}");

    expect($this->source->fresh()->current_stock)->toBe(20.0);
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
    $other = Product::factory()->create(['branch_id' => $this->sender->id]);
    $this->post(route('inventory.stock-transfers.store'), ['from_branch_id' => $this->sender->id, 'lines' => [['product_id' => $other->id, 'qty' => 1]]]);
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
    $mine = Product::factory()->create(['branch_id' => $this->receiver->id, 'product_master_id' => $this->source->product_master_id, 'current_stock' => 0]);
    $expected = [['master' => $mine->product_master_id, 'branchId' => $this->sender->id, 'branch' => $this->sender->name, 'qty' => 70]];

    $this->actingAs($this->receiverAdmin)->get(route('purchase-requests.index'))
        ->assertInertia(fn ($page) => $page
            ->where('canRequestTransfer', true)
            ->where('products', fn ($products) => collect($products)->firstWhere('id', $mine->id)['surplus'] == $expected));

    $this->get(route('inventory.purchase-orders.index'))
        ->assertInertia(fn ($page) => $page
            ->where('products', fn ($products) => collect($products)->firstWhere('id', $mine->id)['surplus'] == $expected));
});
