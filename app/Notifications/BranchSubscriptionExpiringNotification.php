<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Task 228: alerts the branch manager that the subscription is nearing its end — 30, 15 and 7 days
 * before. Sent by the scheduled command `branches:notify-subscription-expiry` once per threshold.
 */
class BranchSubscriptionExpiringNotification extends Notification
{
    public function __construct(
        private readonly int $branchId,
        private readonly string $branchName,
        private readonly int $daysLeft,
        private readonly string $endsAt,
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
            'type' => 'branch_subscription_expiring',
            // The branch + the end date + the threshold are what prevent duplicates; a renewal (a
            // new end) brings the alerts back.
            'branchId' => $this->branchId,
            'endsAt' => $this->endsAt,
            'daysLeft' => $this->daysLeft,
            'title' => 'اقتراب انتهاء اشتراك الفرع',
            'body' => "يتبقّى {$this->daysLeft} يوماً على انتهاء اشتراك فرع {$this->branchName} (".date('d/m/Y', strtotime($this->endsAt)).'). تواصل مع الإدارة للتجديد.',
            'url' => route('dashboard'),
            'icon' => 'CalendarClock',
        ];
    }
}
