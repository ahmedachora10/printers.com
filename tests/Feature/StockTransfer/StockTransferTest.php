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

    // المرسل يسلّم 8 من 10 حسب المتوفر.
    $this->actingAs($this->senderAccountant)
        ->post(route('inventory.stock-transfers.ship', $transfer), ['lines' => [['id' => $line->id, 'shipped_qty' => 8]]])
        ->assertSessionHasNoErrors();

    expect($this->source->fresh()->current_stock)->toBe(12.0)
        ->and($transfer->fresh()->status)->toBe(StockTransferStatusEnum::IN_TRANSIT);

    // «قيد النقل» يظهر للمستلم ولا يدخل رصيده — والصف لم يُنشأ بعد، فيُقرأ من البطاقة.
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

    // المستلم لا يسلّم طلبه بنفسه، والمرسل لا يلغيه.
    $this->actingAs($this->receiverAdmin)
        ->post(route('inventory.stock-transfers.ship', $transfer), ['lines' => [['id' => $lineId, 'shipped_qty' => 1]]])
        ->assertForbidden();
    $this->actingAs($this->senderAccountant)->post(route('inventory.stock-transfers.cancel', $transfer))->assertForbidden();

    // الرفض يحتاج سبباً.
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
