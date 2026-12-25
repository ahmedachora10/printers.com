<?php

namespace App\Console\Commands;

use App\Actions\ServiceInvoice\MarkServiceInvoicePaidAction;
use App\Enums\InvoiceStatusEnum;
use App\Models\ServiceInvoice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/**
 * Task 191 — a one-off command: partially paid invoices had their commission written in full (Task
 * 182), so they are brought back to the collected ratio dated on the last payment. Only the unpaid
 * part is reversed; what was paid stays, and later payments add no commission until their ratio
 * exceeds it. One whose collected amount does not reach the materials is left without commission,
 * as if its payment were refused today.
 */
class RebasePartialCommissionsCommand extends Command
{
    protected $signature = 'commissions:rebase-partial
        {--dry-run : اعرض ما سيتغيّر بلا حفظ}';

    protected $description = 'إعادة عمولة الفواتير المدفوعة جزئياً إلى نسبة المحصَّل';

    public function handle(MarkServiceInvoicePaidAction $markPaid): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $rows = [];

        ServiceInvoice::query()
            ->where('status', InvoiceStatusEnum::PARTIALLY_PAID)
            ->each(function (ServiceInvoice $invoice) use ($markPaid, $dryRun, &$rows) {
                if ($invoice->commission_earned_at === null && $invoice->minimumPayment() !== null) {
                    return;
                }

                // An error ends the command before commit, cancelling the open transaction with it.
                DB::beginTransaction();
                $before = round((float) $invoice->ledgerEntries()->sum('amount'), 2);
                $markPaid->syncCommissionLedger($invoice, Date::parse($invoice->payments()->max('paid_at') ?? now()));
                $after = round((float) $invoice->ledgerEntries()->sum('amount'), 2);
                $paid = round((float) $invoice->ledgerEntries()->whereNotNull('paid_at')->sum('amount'), 2);
                $dryRun ? DB::rollBack() : DB::commit();

                if ($before !== $after) {
                    $rows[] = [
                        $invoice->invoice_number,
                        number_format($invoice->paidAmount(), 2).' / '.number_format((float) $invoice->total_amount, 2),
                        number_format($before, 2),
                        number_format($after, 2),
                        // The reversal never exceeds the unpaid part, so only the paid part
                        // remaining means it reached or exceeded the ratio.
                        $paid > 0 && $paid >= $after ? 'صُرف '.number_format($paid, 2).' — لا يُستردّ' : '',
                    ];
                }
            });

        if ($rows === []) {
            $this->info('لا فواتير مدفوعة جزئياً تتغيّر عمولتها.');

            return self::SUCCESS;
        }

        $this->table(['الفاتورة', 'المحصَّل / الإجمالي', 'العمولة قبل', 'العمولة بعد', 'ملاحظة'], $rows);

        $dryRun
            ? $this->warn('تشغيل تجريبي — لم يُحفظ شيء. أعد التشغيل بلا ‎--dry-run‎ للتنفيذ.')
            : $this->info('أُعيدت عمولة '.count($rows).' فاتورة إلى نسبة المحصَّل.');

        return self::SUCCESS;
    }
}
