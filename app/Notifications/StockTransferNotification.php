<?php

namespace App\Notifications;

use App\Enums\Roles;
use App\Models\StockTransfer;
use App\Models\User;
use App\Support\BranchNotifiables;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifier;

/** Every step in a transfer alerts the other party (StockTransferPolicy). */
class StockTransferNotification extends Notification
{
    public function __construct(private readonly string $title, private readonly string $body, private readonly ?string $url = null) {}

    /** Sent to whoever acts on the branch's transfers — StockTransferPolicy. */
    public static function toBranch(int $branchId, string $title, string $body, ?string $url = null): void
    {
        $users = BranchNotifiables::forBranch($branchId, [Roles::BRANCH_ADMIN->value, Roles::ACCOUNTANT->value, Roles::PRODUCTS_MANAGER->value])
            ->filter(fn (User $user) => $user->can('create', StockTransfer::class));

        Notifier::send($users, new self($title, $body, $url));
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'stock_transfer',
            'title' => $this->title,
            'body' => $this->body,
            'url' => $this->url ?? route('inventory.stock-transfers.index'),
            'icon' => 'Package',
        ];
    }
}
