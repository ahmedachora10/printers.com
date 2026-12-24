<?php

namespace App\Actions\Report;

use App\Enums\InvoiceStatusEnum;
use App\Models\ServiceInvoiceHelper;
use App\Models\ServiceInvoiceLine;
use Illuminate\Database\Query\Builder;

/**
 * القاعدة المشتركة لمعاملة عمولة الفاتورة المرتجعة (تاسك 10)، يستدعيها تقرير
 * العمولات والتقرير اليومي معاً حتى لا يعطيا رقمين مختلفين لليوم نفسه.
 *
 * الاسترجاع يكتب صفاً سالباً مقابلاً بدل تعديل الـ ledger (فهو جدول للإضافة
 * فقط)، فالمقاصّة وحدها لا تستقيم إلا إذا صادف أن نافذة التقرير ضمّت الاستحقاق
 * والاسترجاع معاً. إسقاط الصفّين معاً يجعل «المستحق» صحيحاً في كل نافذة.
 *
 * أما ما **صُرِف** فعلاً فيبقى محسوباً: ذلك مال خرج من الصندوق ولا يُسترد (M14).
 *
 * تاسك 283: وغيرُ مصروفٍ مجموعُه سالبٌ على السطر يبقى كذلك — نقصٌ رُحِّل إلى الصرف
 * القادم بتعديل مرتجعٍ بعد صرف عمولته، وإسقاطه يُظهر مستحقاً أكبر ممّا سيُصرف.
 */
class ExcludeReturnedCommission
{
    /**
     * Drop the unpaid ledger rows of returned service invoices from a
     * commission_ledger query, in place.
     *
     * @param  Builder  $query  a query already rooted at commission_ledger
     */
    public static function apply(Builder $query): Builder
    {
        return $query->where(
            fn (Builder $q) => $q
                ->whereNotNull('commission_ledger.paid_at')
                ->orWhereNotExists(fn (Builder $sub) => self::returnedInvoice($sub))
                ->orWhereExists(fn (Builder $sub) => $sub->selectRaw('1')
                    ->from('commission_ledger as carried')
                    ->whereColumn('carried.invoice_line_id', 'commission_ledger.invoice_line_id')
                    ->whereColumn('carried.invoice_line_type', 'commission_ledger.invoice_line_type')
                    ->whereColumn('carried.user_id', 'commission_ledger.user_id')
                    ->whereNull('carried.paid_at')
                    ->groupBy('carried.user_id')
                    ->havingRaw('SUM(carried.amount) < 0')),
        );
    }

    /**
     * Correlated subquery: does this ledger row belong to a returned invoice?
     * Written as EXISTS rather than a join so it composes with every caller.
     */
    public static function returnedInvoice(Builder $query): Builder
    {
        // الصفّ لسطر الفاتورة (صاحبها) أو لأحد مساعديها.
        return $query->selectRaw('1')
            ->from('service_invoices')
            ->where('service_invoices.status', InvoiceStatusEnum::RETURNED->value)
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q
                    ->where('commission_ledger.invoice_line_type', ServiceInvoiceLine::class)
                    ->whereExists(fn (Builder $s) => $s->selectRaw('1')->from('service_invoice_lines')
                        ->whereColumn('service_invoice_lines.id', 'commission_ledger.invoice_line_id')
                        ->whereColumn('service_invoice_lines.invoice_id', 'service_invoices.id')))
                ->orWhere(fn (Builder $q) => $q
                    ->where('commission_ledger.invoice_line_type', ServiceInvoiceHelper::class)
                    ->whereExists(fn (Builder $s) => $s->selectRaw('1')->from('service_invoice_helpers')
                        ->whereColumn('service_invoice_helpers.id', 'commission_ledger.invoice_line_id')
                        ->whereColumn('service_invoice_helpers.service_invoice_id', 'service_invoices.id'))));
    }
}
