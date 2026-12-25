<?php

namespace App\Exports;

use App\Exports\Sheets\ReportSheet;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Sales report export: the invoices sheet (one collection event per row), then the "daily sales"
 * sheet.
 *
 * The second was added with Task 87: "expenses" and "remaining cash" (Task 97) are read on the
 * screen in the daily table, not the invoice list, so without a matching sheet the user would
 * export a file missing half of what they saw.
 */
class SalesReportExport implements WithMultipleSheets
{
    use Exportable;

    /**
     * @param  Collection<int, array<string, mixed>>  $invoices
     * @param  array<int, array<string, mixed>>  $byDay
     */
    public function __construct(
        private readonly Collection $invoices,
        private readonly array $byDay = [],
    ) {}

    /** @return array<int, ReportSheet> */
    public function sheets(): array
    {
        return [$this->invoicesSheet(), $this->dailySheet()];
    }

    private function invoicesSheet(): ReportSheet
    {
        return new ReportSheet(
            'الفواتير',
            // ⚠️ Headings are positional: any column added here must be added to map below in the
            // same order, or everything after it shifts away from its heading.
            ['رقم الفاتورة', 'النوع', 'الحركة', 'الفرع', 'الموظف', 'طريقة الدفع', 'الإجمالي قبل الخصم', 'الخصومات', 'الضريبة', 'التوصيل', 'الإجمالي', 'تاريخ الدفع'],
            $this->invoices->map(fn (array $inv) => [
                $inv['invoiceNumber'],
                $inv['type'],
                // "Collection" or "refund" — refund rows carry negative figures.
                $inv['kind'],
                $inv['branchName'],
                $inv['userName'],
                $inv['methodName'],
                $this->money($inv['subtotal']),
                $this->money($inv['discounts']),
                $this->money($inv['vat']),
                $this->money($inv['shipping'] ?? 0),
                $this->money($inv['total']),
                $inv['paidAt'] ? Carbon::parse($inv['paidAt'])->format('d/m/Y') : '—',
            ]),
        );
    }

    private function dailySheet(): ReportSheet
    {
        return new ReportSheet(
            'المبيعات اليومية',
            ['التاريخ', 'عدد الفواتير', 'الإجمالي', 'منها نقداً', 'المصروفات', 'المتبقي من النقد', 'الصافي'],
            collect($this->byDay)->map(fn (array $day) => [
                Carbon::parse($day['date'])->format('d/m/Y'),
                $day['count'],
                $this->money($day['total']),
                $this->money($day['cash'] ?? 0),
                $this->money($day['expenses'] ?? 0),
                $this->money($day['cashRemaining'] ?? 0),
                $this->money($day['net'] ?? 0),
            ]),
        );
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2);
    }
}
