<?php

namespace App\Actions\Loyalty;

use App\Enums\LoyaltyTransactionTypeEnum;
use App\Models\CustomerBranch;
use App\Models\LoyaltyConfig;
use App\Models\LoyaltyTransaction;
use App\Models\ProductInvoice;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use Illuminate\Database\Eloquent\Builder;

/**
 * يفكّ أثر الولاء عن فاتورة استُرجع جزءٌ من قيمتها أو كلّها، بنسبة ما استُرجع من
 * إجماليها — على المنوال نفسه الذي تُعكس به العمولة في CreateRefundAction:
 *
 *  - النقاط المكتسبة تُسحب من الرصيد، ولا يهبط الرصيد تحت الصفر؛
 *  - النقاط التي استبدلها العميل على الفاتورة تُعاد إليه، فالمبلغ المسترجَع نقديٌّ
 *    ولا يشمل ما دفعه نقاطاً؛
 *  - الإنفاق التراكمي يُخصم منه المبلغ المسترجَع، والفئة لا تنزل أبداً (قاعدة عمل:
 *    الفئات تُرقّى ولا تُنزَّل إلا بتدخل يدوي).
 *
 * الحساب يقوم على مجموع ما استُرجع على الفاتورة حتى الآن — لا على الدفعة الواحدة —
 * ثم يطرح منه ما سبق تطبيقه فعلاً. فمرتجعان جزئيان يبلغان بالضبط ما يبلغه مرتجعٌ
 * كامل، ولا يُسحب شيء مرتين. وهذا نفسه ما يجعل مرتجعاً على فاتورة سبق ردّها عبر
 * ReversesServiceInvoiceAccruals لا يكرّر السحب: ما ردّه مسارُ الإرجاع محسوبٌ هنا
 * ضمن «ما سبق تطبيقه».
 *
 * السجل غير قابل للتعديل: كل عكس صفٌّ جديد من نوع «تعديل يدوي».
 *
 * وتعديلُ مرتجعٍ نزولاً أو التراجعُ عنه (ReviseRefundAction) يمرّ بالحساب نفسه
 * بمبلغٍ سالب، فيعطي ولا يأخذ: يعيد ما زاد سحبه من النقاط ويستردّ ما زاد ردّه،
 * ويعيد الإنفاق. صفوفه من نوع «تراجع عن مرتجع» لأن «التعديل اليدوي» يُفرز بإشارته.
 */
class ReverseLoyaltyForRefundAction
{
    /**
     * @param  float  $refundAmount  مبلغ هذه الدفعة من المرتجع، بعد كتابة صفّها —
     *                               وسالبٌ حين يُنقَص مرتجعٌ أو يُتراجع عنه
     * @param  float  $shippingRefunded  ما كان من ذلك المبلغ ردّاً لقيمة التوصيل
     *                                   بقرار المحاسب (تاسك 93) — جزءٌ من المبلغ
     *                                   لا إضافةٌ عليه
     */
    public function handle(ProductInvoice|ServiceInvoice $invoice, float $refundAmount, float $shippingRefunded = 0.0): void
    {
        $invoiceTotal = (float) $invoice->total_amount;

        if ($invoice->customer_id === null || $invoiceTotal <= 0) {
            return;
        }

        // صفّ هذا المرتجع مكتوبٌ سلفاً، فالمجموع يشمله.
        $refundedToDate = (float) Refund::query()
            ->where('invoice_type', $invoice->getMorphClass())
            ->where('invoice_id', $invoice->id)
            ->sum('amount');

        $fraction = min(1.0, $refundedToDate / $invoiceTotal);

        $earned = $this->pointsOfType($invoice, LoyaltyTransactionTypeEnum::Earn);
        $redeemed = -$this->pointsOfType($invoice, LoyaltyTransactionTypeEnum::Redeem);
        [$alreadyClawed, $alreadyRestored] = $this->adjustmentsSoFar($invoice);

        // تعديل فاتورةٍ معتمدة يعكس صفوفها كاملةً ثم يكتبها من جديد، فالنسبة على
        // القائم منها وحده، وما قبله معكوسٌ كلُّه. بلا تعديلٍ: القائم هو المجموع.
        $standingEarn = $this->standingEarn($invoice);
        $standingRedeem = $invoice->points_redeemed_at !== null ? min($redeemed, (int) $invoice->points_redeemed) : 0;

        // المرتجع الجديد يأخذ فقط، والإنقاص يعطي فقط — فلا يقلب أحدُهما فرقاً
        // تقريبياً خلّفه مسارٌ آخر (تعديل فاتورة، رصيدٌ لم يكفِ السحب).
        $settle = fn (int $gap) => $refundAmount < 0 ? min(0, $gap) : max(0, $gap);
        $toClaw = $settle($earned - $standingEarn + (int) floor($standingEarn * $fraction) - $alreadyClawed);
        $toRestore = $settle($redeemed - $standingRedeem + (int) floor($standingRedeem * $fraction) - $alreadyRestored);

        // الإنفاق التراكمي لا يُرفع إلا في الكتلة نفسها التي تكتب صفّ الاكتساب،
        // فوجود اكتسابٍ على الفاتورة هو بعينه شرطُ صحّة الخصم منه. والمبلغ
        // المسترجَع إجماليٌّ شامل الضريبة، وهو المقياس الذي أُضيف به الإنفاق،
        // فيُخصم كما هو بلا اقتطاع الضريبة منه.
        //
        // تاسك 93: إلا ما كان منه ردّاً لقيمة التوصيل — الشحن لم يدخل الإنفاق
        // أصلاً فلا يخرج منه. والحصّة تُقرأ من قرار المحاسب المكتوب على صفّ
        // المرتجع، لا تُستنتج نسبياً: الاستنتاج يخالف قراره في كل مرّة.
        $spendRollback = $standingEarn > 0
            ? round($refundAmount - $shippingRefunded, 2)
            : 0.0;

        if ($toClaw === 0 && $toRestore === 0 && $spendRollback == 0) {
            return;
        }

        // حسابه في فرع الفاتورة: هناك كسب النقاط وهناك تُسحب.
        $account = CustomerBranch::lockFor($invoice->customer_id, (int) $invoice->branch_id);

        if (! $account) {
            return;
        }

        // السحب أولاً ثم الاسترجاع، ليأتي balance_after في الصفّين متسلسلاً.
        // يُقيَّد السحب بالرصيد المتاح: نقاطٌ أُنفقت لا تُستردّ بجعل الرصيد سالباً.
        $removed = min($toClaw, (int) $account->points_balance);

        if ($removed > 0) {
            $account->points_balance -= $removed;
            $this->record($invoice, $account, -$removed, "سحب نقاط مكتسبة بعد مرتجع الفاتورة {$invoice->invoice_number}");
        } elseif ($toClaw < 0) {
            $account->points_balance -= $toClaw;
            $this->record($invoice, $account, -$toClaw, "إعادة نقاط مسحوبة بعد تعديل مرتجع الفاتورة {$invoice->invoice_number}", LoyaltyTransactionTypeEnum::RefundReversal);
        }

        if ($toRestore > 0) {
            $account->points_balance += $toRestore;
            $this->record($invoice, $account, $toRestore, "استرجاع نقاط مستبدلة بعد مرتجع الفاتورة {$invoice->invoice_number}");
        } elseif ($toRestore < 0 && ($retaken = min(-$toRestore, (int) $account->points_balance)) > 0) {
            // كالسحب: لا يهبط الرصيد تحت الصفر بنقاطٍ أُنفقت بعد ردّها.
            $account->points_balance -= $retaken;
            $this->record($invoice, $account, -$retaken, "إعادة خصم نقاط مستبدلة بعد تعديل مرتجع الفاتورة {$invoice->invoice_number}", LoyaltyTransactionTypeEnum::RefundReversal);
        }

        // الفئة تتبع الإنفاق هبوطاً كما تتبعه صعوداً، فمرتجعٌ يهبط بالإنفاق دون
        // حدّ الفئة يُنزل صاحبه عنها.
        $newSpend = max(0, (float) $account->cumulative_spend - $spendRollback);

        $account->update([
            'cumulative_spend' => $newSpend,
            'tier' => LoyaltyConfig::forBranch($account->branch_id)->tierForSpend($newSpend),
        ]);
    }

    /**
     * تاسك 285 — بعد تعديل فاتورةٍ عليها مرتجعٌ جزئي: كُتبت نقاطها وإنفاقها كاملةً
     * من جديد، فيُعاد عليها أثر مرتجعاتها كلها.
     */
    public function reapply(ProductInvoice|ServiceInvoice $invoice): void
    {
        $refunded = round((float) $invoice->refunds()->sum('amount'), 2);

        if ($refunded > 0) {
            $this->handle($invoice, $refunded, round((float) $invoice->refunds()->sum('shipping_refunded'), 2));
        }
    }

    /**
     * النقاط التي تقوم على الفاتورة الآن: آخر اكتسابٍ لعميلها الحالي. صفرٌ إن بدّل
     * التعديلُ عميلها أو أضاف إليها مندوباً — اكتسابها السابق عُكس ولم يُكتب غيره.
     *
     * ponytail: تعديلٌ وبرنامج الولاء موقوف لا يكتب اكتساباً أيضاً ولا يُميَّز هنا؛
     * يلزمه صفٌّ يختم دورة التعديل إن وقع.
     */
    private function standingEarn(ProductInvoice|ServiceInvoice $invoice): int
    {
        return EarnLoyaltyPointsAction::hasAgent($invoice) ? 0 : (int) $this->transactions($invoice)
            ->where('type', LoyaltyTransactionTypeEnum::Earn)
            ->where('customer_id', $invoice->customer_id)
            ->latest('id')
            ->value('points');
    }

    private function pointsOfType(ProductInvoice|ServiceInvoice $invoice, LoyaltyTransactionTypeEnum $type): int
    {
        return (int) $this->transactions($invoice)->where('type', $type)->sum('points');
    }

    /**
     * ما سبق عكسه على هذه الفاتورة، مفروزاً بالإشارة: السالب سحبٌ لنقاط مكتسبة،
     * والموجب ردٌّ لنقاط مستبدلة — وصفوف «تراجع عن مرتجع» بالعكس، تُنقص منهما.
     *
     * @return array{0: int, 1: int} [clawedBack, restored]
     */
    private function adjustmentsSoFar(ProductInvoice|ServiceInvoice $invoice): array
    {
        $sum = fn (LoyaltyTransactionTypeEnum $type, string $sign) => (int) $this->transactions($invoice)
            ->where('type', $type)->where('points', $sign, 0)->sum('points');
        $adjust = LoyaltyTransactionTypeEnum::ManualAdjust;
        $reversal = LoyaltyTransactionTypeEnum::RefundReversal;

        return [
            -$sum($adjust, '<') - $sum($reversal, '>'),
            $sum($adjust, '>') + $sum($reversal, '<'),
        ];
    }

    /** @return Builder<LoyaltyTransaction> */
    private function transactions(ProductInvoice|ServiceInvoice $invoice): Builder
    {
        return LoyaltyTransaction::query()
            ->where('invoice_id', $invoice->id)
            ->where('invoice_type', $invoice->getMorphClass());
    }

    private function record(
        ProductInvoice|ServiceInvoice $invoice,
        CustomerBranch $account,
        int $points,
        string $notes,
        LoyaltyTransactionTypeEnum $type = LoyaltyTransactionTypeEnum::ManualAdjust,
    ): void {
        $account->record([
            'invoice_id' => $invoice->id,
            'invoice_type' => $invoice->getMorphClass(),
            'type' => $type,
            'points' => $points,
            'notes' => $notes,
        ]);
    }
}
