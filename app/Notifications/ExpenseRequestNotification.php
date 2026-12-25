<?php

namespace App\Notifications;

use App\Models\Expense;
use Illuminate\Notifications\Notification;

/**
 * Task 157 — an employee's expense request: when raised, to the branch's accountant and manager,
 * and when decided, to the employee who owns it (accepted / rejected with its reason).
 */
class ExpenseRequestNotification extends Notification
{
    public const SUBMITTED = 'submitted';

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    public function __construct(
        private readonly Expense $expense,
        private readonly string $event,
        private readonly ?string $reason = null,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $amount = number_format((float) $this->expense->total, 2).' ر.س';
        // An employee request is linked to their own invoice alone (Task 157).
        $linked = $this->expense->invoices->first();
        $invoice = $linked?->invoice_number;
        $invoiceUrl = route('invoices.show', ['type' => 'service', 'id' => $linked?->id]);

        return match ($this->event) {
            self::SUBMITTED => [
                'type' => 'expense_request_submitted',
                'title' => 'طلب مصروف جديد',
                'body' => "طلب {$this->expense->requestedBy?->name} تسجيل مصروف {$amount} على الفاتورة {$invoice}.",
                'url' => route('expenses.index', ['approval' => 'requested', 'range' => 'all']),
                'icon' => 'Wallet',
            ],
            self::ACCEPTED => [
                'type' => 'expense_request_accepted',
                'title' => 'تم قبول طلب المصروف',
                'body' => "تم قبول طلب المصروف {$amount} على الفاتورة {$invoice}.",
                'url' => $invoiceUrl,
                'icon' => 'ClipboardCheck',
            ],
            self::REJECTED => [
                'type' => 'expense_request_rejected',
                'title' => 'تم رفض طلب المصروف',
                'body' => "تم رفض طلب المصروف {$amount} على الفاتورة {$invoice} — السبب: {$this->reason}",
                'url' => $invoiceUrl,
                'icon' => 'Undo2',
            ],
        };
    }
}
