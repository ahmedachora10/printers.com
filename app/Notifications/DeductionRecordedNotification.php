<?php

namespace App\Notifications;

use App\Models\EmployeeDeduction;
use Illuminate\Notifications\Notification;

/**
 * Task 74: the employee is told of the deduction and its reason — the opposite counterpart of
 * BonusPaidNotification. A deduction without a notification is a surprise on the payslip.
 */
class DeductionRecordedNotification extends Notification
{
    public function __construct(
        private readonly EmployeeDeduction $deduction,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $amount = number_format((float) $this->deduction->amount, 2);

        return [
            'type' => 'deduction_recorded',
            'title' => 'تم تسجيل حسم عليك',
            'body' => "حسم بمبلغ {$amount} ر.س — السبب: {$this->deduction->reasonLabel()}.",
            'url' => route('my-incentives.index'),
            'icon' => 'TrendingDown',
        ];
    }
}
