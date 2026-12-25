<?php

namespace App\Notifications;

use App\Enums\InvoiceTypeEnum;
use Illuminate\Notifications\Notification;

/**
 * Reminds the employee owning the service invoice that its work is due for delivery tomorrow. Sent
 * by the scheduled command `invoices:notify-upcoming-deliveries` once per invoice.
 */
class UpcomingDeliveryNotification extends Notification
{
    public function __construct(
        private readonly string $invoiceNumber,
        private readonly int $invoiceId,
        private readonly string $deliveryAt,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'upcoming_delivery',
            // The id is what prevents a repeated reminder if the command is run again on the same
            // day.
            'invoiceId' => $this->invoiceId,
            'title' => 'تذكير: موعد تسليم غداً',
            'body' => "موعد تسليم عمل الفاتورة {$this->invoiceNumber} غداً {$this->deliveryAt}.",
            'url' => route('invoices.show', ['type' => InvoiceTypeEnum::SERVICE->value, 'id' => $this->invoiceId]),
            'icon' => 'CalendarClock',
        ];
    }
}
