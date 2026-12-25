<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Tells the super admins that someone is trying keys on the deployment screen.
 *
 * Throttling refuses the attempt but tells no one about it, and the activity log is only read after
 * something has happened. So the news is raised once per window: an alert, not a nuisance.
 */
class DeployUnlockAttemptsNotification extends Notification
{
    public function __construct(
        private readonly string $ip,
        private readonly int $attempts,
        private readonly int $windowMinutes,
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
            'type' => 'deploy_unlock_attempts',
            'title' => 'محاولات فتحٍ لشاشة النشر',
            'body' => "{$this->attempts} محاولات بمفتاحٍ خاطئ خلال {$this->windowMinutes} دقيقة من العنوان {$this->ip}.",
            'url' => route('deployment.index'),
            'icon' => 'ShieldAlert',
            'ip' => $this->ip,
            'attempts' => $this->attempts,
        ];
    }
}
