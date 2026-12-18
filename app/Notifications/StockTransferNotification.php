<?php

namespace App\Notifications;

use App\Enums\Roles;
use App\Support\BranchNotifiables;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifier;

/** كل خطوة في النقل تُنبّه الطرف الآخر (مدير الفرع ومحاسبه). */
class StockTransferNotification extends Notification
{
    public function __construct(private readonly string $title, private readonly string $body, private readonly ?string $url = null) {}

    /** يُرسل لمدير الفرع ومحاسبه. */
    public static function toBranch(int $branchId, string $title, string $body, ?string $url = null): void
    {
        Notifier::send(BranchNotifiables::forBranch($branchId, [Roles::BRANCH_ADMIN->value, Roles::ACCOUNTANT->value]), new self($title, $body, $url));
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
