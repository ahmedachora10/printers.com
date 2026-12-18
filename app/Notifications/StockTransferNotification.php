<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/** كل خطوة في النقل تُنبّه الطرف الآخر (مدير الفرع ومحاسبه). */
class StockTransferNotification extends Notification
{
    public function __construct(private readonly string $title, private readonly string $body, private readonly ?string $url = null) {}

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
