<?php

namespace App\Actions\ServiceInvoice\Concerns;

use App\Actions\Agent\SyncAgentCommissionAction;
use App\Enums\CommissionSourceTypeEnum;
use App\Models\CommissionLedger;
use App\Models\CommissionPayment;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceHelper;
use App\Models\ServiceInvoiceLine;
use Carbon\CarbonInterface;

/**
 * Persists a service invoice's calculated line rows and, once the invoice is
 * approved (paid), their immutable commission-ledger entries. Shared by create
 * and edit so a line is always shaped identically. Call inside the surrounding
 * transaction.
 *
 * Line rows are written up front (they exist the moment the invoice does), but
 * the commission ledger is deferred until the invoice is paid — an employee's
 * commission is only earned once the accountant approves the invoice, mirroring
 * how loyalty points are credited only on paid invoices. So a due invoice never
 * writes a ledger row (nothing to reverse if it is later cancelled), and payment
 * writes the ledger from the persisted lines — each partial payment its share
 * (task 191), approval the rest.
 */
trait WritesServiceInvoiceLines
{
    /**
     * Persist the invoice's line rows (no ledger). The tahazir flag is snapshotted
     * onto the line so the ledger can be written faithfully later, at payment time.
     *
     * @param  list<array<string, mixed>>  $lines  rows from CalculateServiceInvoiceAction
     */
    protected function writeLines(ServiceInvoice $invoice, array $lines): void
    {
        foreach ($lines as $line) {
            $created = $invoice->lines()->create([
                'branch_service_id' => $line['branch_service_id'],
                'service_name' => $line['service_name'],
                'notes' => $line['notes'] ?? null,
                'qty' => $line['qty'],
                'unit_price' => $line['unit_price'],
                'width_cm' => $line['width_cm'] ?? null,
                'height_cm' => $line['height_cm'] ?? null,
                // ما يقيسه unit_price: سعر متر لسطر مسعّر بالمتر، وسعر وحدة لغيره.
                'unit_price_basis' => $line['unit_price_basis'] ?? null,
                'discount_pct' => $line['discount_pct'],
                'subtotal' => $line['subtotal'],
                'commission_pct' => $line['commission_pct'],
                'commission_fixed' => $line['commission_fixed'] ?? null,
                'commission_amount' => $line['commission_amount'],
                'materials_cost' => $line['materials_cost'] ?? 0,
                'materials_total' => $line['materials_total'] ?? 0,
                'is_tahazir' => $line['is_tahazir'],
            ]);

            $created->lineAgents()->createMany($line['agents'] ?? []);
        }
    }

    /**
     * المساعدون كما حسبتهم الحاسبة — لقطةٌ يُكتب منها صفّ عمولة كلٍّ منهم عند الاعتماد.
     *
     * @param  list<array<string, mixed>>  $helpers  rows from CalculateServiceInvoiceAction
     */
    protected function writeHelpers(ServiceInvoice $invoice, array $helpers): void
    {
        foreach ($helpers as $helper) {
            $invoice->helpers()->create($helper);
        }
    }

    /**
     * تاسك 191: العمولة تتبع المحصَّل. لكل سطر (لصاحب الفاتورة) ولكل مساعد الهدفُ =
     * عمولته × صافي المحصَّل ÷ الإجمالي — وعمولته كاملةً بالضبط متى بلغ الإجمالي —
     * ويُكتب الفرق عمّا في الدفتر صفّاً غير قابل للتعديل. idempotent: استدعاءٌ ثانٍ
     * لا يكتب شيئاً، فيمرّ به الجميع (الدفعة، الاعتماد، الخصم، التعديل، المرتجع).
     *
     * تُمشى الدفعات بترتيب تاريخها فيُؤرَّخ نصيب كلٍّ منها بتاريخها (البند 4)، ثم
     * خطوةٌ أخيرة بتاريخ $at تُطابق الهدف بالضبط. الفرق السالب يُكتب في الأخيرة
     * وحدها ولا يتجاوز غير المصروف (M14: ما صُرف لا يُستردّ). المعتمَدة محصَّلها
     * إجماليُّها، والمرتجعات تُطرح منه. داخل معاملة المتصل.
     *
     * تاسك 283: مراجعة مرتجعٍ ($ratioBefore = نسبة المحصَّل قبلها) تكتب الفرق كلّه يوم
     * المرتجع ($at) لا على أيام الدفعات، فيُلغي قيدَه حيث كُتب. فإن صُرف ذلك اليوم فبتاريخ
     * الآن: فترتُه أُقفلت، والفرق فيها لا يلتقطه صرفٌ لاحق. وما أنقصته المراجعة نفسها يُرحَّل
     * إلى الصرف القادم ولو صُرفت العمولة (جواب العميل 24/12)، فيصير غير المصروف سالباً.
     */
    public function syncCommissionLedger(ServiceInvoice $invoice, CarbonInterface $at, ?float $ratioBefore = null): void
    {
        $key = fn (string $type, int $id, int $userId) => $type.'#'.$id.'#'.$userId;
        $entries = $invoice->ledgerEntries()->lockForUpdate()->get();
        $group = fn ($rows) => $rows->groupBy(fn (CommissionLedger $e) => $key($e->invoice_line_type, $e->invoice_line_id, $e->user_id))
            ->map(fn ($g) => round((float) $g->sum('amount'), 2))->all();
        $written = $group($entries);
        $unpaid = $group($entries->whereNull('paid_at'));

        $owed = [
            ...$invoice->helpers()->get()->map(fn ($h) => [$h, ServiceInvoiceHelper::class, $h->user_id]),
            ...$invoice->lines()->get()->map(fn ($l) => [$l, ServiceInvoiceLine::class, (int) $invoice->user_id]),
        ];

        $steps = $invoice->collectionSteps($at);
        $steps = $ratioBefore !== null ? array_slice($steps, -1) : $steps;
        $last = count($steps) - 1;
        $paidOut = $ratioBefore === null ? [] : collect($owed)->pluck(2)->unique()->filter(function ($userId) use ($entries, $at) {
            $onDay = $entries->filter(fn (CommissionLedger $e) => (int) $e->user_id === (int) $userId && $e->earned_at->isSameDay($at));

            // بلا قيدٍ في ذلك اليوم: أقفلته دفعةُ عمولةٍ شملته؟
            return $onDay->isNotEmpty()
                ? $onDay->contains(fn (CommissionLedger $e) => $e->paid_at !== null)
                : CommissionPayment::query()->where('user_id', $userId)
                    ->whereDate('period_start', '<=', $at)->whereDate('period_end', '>=', $at)->exists();
        })->all();

        foreach ($steps as $i => [$date, $ratio]) {
            foreach ($owed as [$row, $type, $userId]) {
                $k = $key($type, $row->id, $userId);
                $full = (float) $row->commission_amount;
                $delta = round(($ratio >= 1.0 ? $full : round($full * $ratio, 2)) - ($written[$k] ?? 0), 2);

                if ($delta < 0) {
                    if ($i < $last) {
                        continue;
                    }

                    $revised = $ratioBefore === null ? 0 : round($full * $ratioBefore, 2) - round($full * $ratio, 2);
                    $delta = -round(min(-$delta, max($unpaid[$k] ?? 0, $revised, 0)), 2);
                }

                // سطرٌ بلا عمولة يُكتب صفُّه الصفري مرّة، كما كان الاعتماد يكتبه.
                if ($delta == 0 && ! ($i === $last && ! isset($written[$k]) && $full == 0)) {
                    continue;
                }

                CommissionLedger::create([
                    'user_id' => $userId,
                    'branch_id' => $invoice->branch_id,
                    'invoice_line_id' => $row->id,
                    'invoice_line_type' => $type,
                    'amount' => $delta,
                    'is_tahazir' => $row->is_tahazir,
                    'tier_applied' => null,
                    'source_type' => CommissionSourceTypeEnum::STANDARD,
                    'earned_at' => in_array($userId, $paidOut) ? now() : $date,
                ]);

                $written[$k] = round(($written[$k] ?? 0) + $delta, 2);
                $unpaid[$k] = round(($unpaid[$k] ?? 0) + $delta, 2);
            }
        }

        // تاسك 217: والمندوب على الخطوات نفسها — كل مستدعٍ لهذه الدالة يمرّ بدفتره.
        app(SyncAgentCommissionAction::class)->handle($invoice, $at, $ratioBefore);
    }
}
