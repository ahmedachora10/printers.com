<?php

namespace App\Actions\ServiceInvoice;

use App\Actions\Agent\ResolveInvoiceAgentsAction;
use App\Actions\Loyalty\ApplyLoyaltyDiscountsAction;
use App\Actions\Loyalty\ResolveAvailablePointsAction;
use App\Enums\AgentDiscountModeEnum;
use App\Enums\AgentDiscountTypeEnum;
use App\Enums\CouponDiscountTypeEnum;
use App\Enums\CustomerTypeEnum;
use App\Enums\LineAgentCommissionTypeEnum;
use App\Enums\Roles;
use App\Enums\ServicePricingTypeEnum;
use App\Models\Agent;
use App\Models\AgentService;
use App\Models\BranchService;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\DeliveryProvider;
use App\Models\DeliveryZone;
use App\Models\LoyaltyConfig;
use App\Models\ServiceInvoice;
use App\Models\User;
use App\Models\UserService;
use App\Support\PriceTiers;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Pure pricing pipeline for a service invoice — shared by create and edit so the
 * two can never drift. Resolves the customer, lines, commission, and the full
 * discount cascade (tier → coupon → agent → points → VAT), returning the invoice
 * attributes and line rows to persist. It performs no invoice/ledger writes; the
 * only side effect is finding-or-creating a walk-in customer from name/phone.
 *
 * @phpstan-type CalculatedLine array{branch_service_id:int, service_name:string, notes:?string, qty:int, unit_price:float, width_cm:?float, height_cm:?float, unit_price_basis:ServicePricingTypeEnum, discount_pct:float, subtotal:float, commission_pct:float, commission_fixed:?float, commission_amount:float, is_tahazir:bool, agents:list<array{agent_id:int, commission_type:LineAgentCommissionTypeEnum, commission_value:float, commission_amount:float}>}
 */
class CalculateServiceInvoiceAction
{
    public function __construct(
        private readonly ResolveInvoiceAgentsAction $resolveAgents,
        private readonly ApplyLoyaltyDiscountsAction $loyalty,
        private readonly ResolveAvailablePointsAction $availablePoints,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  ServiceInvoice|null  $editing  الفاتورة المُعاد حسابها، إن كان هذا تعديلاً:
     *                                        نقاطها المحجوزة لها هي، فلا تُحسب عليها.
     * @return array{attributes: array<string, mixed>, lines: list<CalculatedLine>, agents: list<array<string, mixed>>, coupon: ?Coupon, pointsRedeemed: int}
     */
    public function handle(array $data, User $user, int $branchId, float $vatPct, ?ServiceInvoice $editing = null): array
    {
        $customerId = $this->resolveCustomerId($data, $branchId, $editing);

        // Load the branch services referenced by the lines so we can resolve
        // their name, commission rate, tahazir flag and discount ceiling.
        $branchServiceIds = collect((array) $data['lines'])->pluck('branch_service_id')->unique();

        // تاسك 116: غير القابلة للبيع لا تُحمَّل أصلاً — فالسطر الذي يرجع بخدمةٍ
        // عطّلها مدير النظام يسقط على شرط `$branchService` أدناه بالرسالة نفسها.
        $branchServices = BranchService::query()
            ->where('branch_id', $branchId)
            ->whereIn('id', $branchServiceIds)
            ->sellable()
            ->with('serviceTemplate:id,name')
            ->get()
            ->keyBy('id');

        // Per-employee commission rates for this employee. A service with no
        // row earns 0% commission for them (zero fallback, not the base rate).
        $commissionRates = UserService::query()
            ->where('user_id', $user->id)
            ->whereIn('branch_service_id', $branchServiceIds)
            ->get(['branch_service_id', 'commission_override_pct', 'commission_amount'])
            ->keyBy('branch_service_id');

        $lineAgents = $this->resolveLineAgents($data, $branchId);

        // تاسك 153: عمولة المندوب المحدَّدة للخدمة تُفرض على الموظف وحده — مدير
        // الفرع ومدير النظام يكتبان فوقها. والقرار من المستخدم الفاعل، كسقف السعر.
        $lockedAgentTerms = $lineAgents->isNotEmpty() && $this->actorBoundByPriceCap()
            ? AgentService::query()
                ->whereIn('agent_id', $lineAgents->keys())
                ->whereIn('branch_service_id', $branchServiceIds)
                ->get()
                ->keyBy(fn (AgentService $t) => $t->agent_id.'-'.$t->branch_service_id)
            : collect();

        // تاسك 54: تكلفة الخامات تُخصم من أساس عمولة الموظف (تاسك 7)، فلا يكتبها
        // الموظف على نفسه. القرار يُتّخذ مرة واحدة هنا من المستخدم الفاعل — لا من
        // صاحب الفاتورة، فمسار التعديل يمرّر موظف الفاتورة لا من يعدّلها.
        $mayEditMaterials = $this->actorMayEditMaterials();

        // سقف سعر البيع يلزم الموظف وحده؛ المحاسب ومدير الفرع يبيعان بما يريان.
        // القرار — كقرار الخامات — يُقرأ من المستخدم الفاعل لا من صاحب الفاتورة،
        // فتعديل المحاسب لفاتورة موظف لا يرثُ قيد الموظف.
        $priceCapApplies = $this->actorBoundByPriceCap();

        $lines = [];
        $subtotal = 0.0;

        foreach ($data['lines'] as $line) {
            /** @var BranchService|null $branchService */
            $branchService = $branchServices->get($line['branch_service_id']);

            if (! $branchService) {
                throw ValidationException::withMessages([
                    'lines' => 'إحدى الخدمات غير متاحة في هذا الفرع.',
                ]);
            }

            $qty = (int) $line['qty'];
            $discountPct = (float) ($line['discount_pct'] ?? 0);
            $maxDiscount = (float) $branchService->max_discount_pct;

            if ($maxDiscount > 0 && $discountPct > $maxDiscount) {
                throw ValidationException::withMessages([
                    'lines' => "الخصم على \"{$branchService->serviceTemplate?->name}\" يتجاوز الحد المسموح ({$maxDiscount}%).",
                ]);
            }

            // الخدمة المسعّرة بالمتر المربع: المقاس مطلوب — فهو جزءٌ من الطلبية
            // ومنه تُحتسب عمولة المتر — والسعر الوارد من نقطة البيع هو **سعر المتر**
            // لا سعر القطعة: يُملأ من سعر الخدمة ويبقى قابلاً للكتابة فوقه (تاسك 44)،
            // وإجمالي السطر = الكمية × المساحة × سعر المتر. ولا يسقط إلى سعر
            // الخدمة إلا حين لا يصل سعرٌ موجب، فلا يُفوتر مترٌ بصفر لأن الحقل لم يُملأ.
            $widthCm = isset($line['width_cm']) && $line['width_cm'] !== '' ? (float) $line['width_cm'] : null;
            $heightCm = isset($line['height_cm']) && $line['height_cm'] !== '' ? (float) $line['height_cm'] : null;

            if ($branchService->pricing_type === ServicePricingTypeEnum::Sqm) {
                if ($widthCm === null || $widthCm <= 0 || $heightCm === null || $heightCm <= 0) {
                    throw ValidationException::withMessages([
                        'lines' => "أدخل العرض والطول لخدمة \"{$branchService->serviceTemplate?->name}\" المسعّرة بالمتر المربع.",
                    ]);
                }

                // المساحة بلا تقريب — يُقرّب الإجمالي وحده، وتفعل الواجهة مثله.
                $units = $qty * (($widthCm / 100) * ($heightCm / 100));
            } elseif ($branchService->pricing_type === ServicePricingTypeEnum::Linear) {
                // تاسك 80: الطولي بُعدٌ واحد لا بُعدان — يُخزَّن في width_cm ويبقى
                // height_cm فارغاً، فيقرأ كلُّ ما بُني على المقاس (الخامات، عمولة
                // وحدة القياس، أوراق الطباعة) البعد نفسه بلا فرعٍ ثالث.
                if ($widthCm === null || $widthCm <= 0) {
                    throw ValidationException::withMessages([
                        'lines' => "أدخل الطول لخدمة \"{$branchService->serviceTemplate?->name}\" المسعّرة بالمتر الطولي.",
                    ]);
                }

                $heightCm = null;
                $units = $qty * ($widthCm / 100);
            } else {
                $widthCm = null;
                $heightCm = null;
                $units = (float) $qty;
            }

            // تاسك 241: شريحة الكمية — على وحدات السطر وحده (القطع، أو مجموع الأمتار).
            // السعر المرسَل الموجب يبقى (تاسك 44)؛ وإلا سعر الشريحة، ثم سعر وحدة القياس
            // للمقيس (`price_per_sqm` يُقرأ «سعر وحدة القياس»). والخدمة بالوحدة بلا
            // شريحة تبقى بالسعر المرسَل كما كانت.
            $tier = PriceTiers::tierFor($branchService->price_tiers, $units);
            $submitted = round((float) ($line['unit_price'] ?? 0), 2);
            $unitPrice = match (true) {
                $submitted > 0 => $submitted,
                $tier !== null => (float) $tier['price'],
                $branchService->pricing_type?->isMeasured() === true => round((float) $branchService->price_per_sqm, 2),
                default => $submitted,
            };

            if ($priceCapApplies) {
                $this->assertPriceWithinCap($branchService, $unitPrice, $tier);
            }

            $lineSubtotal = round($units * $unitPrice * (1 - $discountPct / 100), 2);
            // أجوبة العميل (السؤال 5): مبلغٌ ثابت لكل وحدة يحلّ محلّ النسبة.
            $rate = $commissionRates->get($branchService->id);
            $commissionFixed = $rate?->commission_amount !== null ? (float) $rate->commission_amount : null;
            $commissionPct = $commissionFixed === null ? (float) ($rate?->commission_override_pct ?? 0) : 0.0;
            $commissionAmount = $commissionFixed === null
                ? round($lineSubtotal * $commissionPct / 100, 2)
                : round($commissionFixed * $qty, 2);

            // تكلفة الخامات: المواد التي استهلكها تنفيذ هذا السطر. القيمة تأتي من
            // تعريف الخدمة افتراضياً وتبقى قابلة للتعديل في نقطة البيع، وقد تُفعَّل
            // لخدمة بلا خامات معرّفة (خامات استثنائية) أو تُطفأ لخدمة تحملها.
            // المبلغ **للوحدة الواحدة** فيُضرب في الوحدات المُفوترة نفسها التي
            // ضُرب فيها السعر: عدد القطع لخدمة بالوحدة، ومجموع الأمتار المربعة
            // لخدمة بالمتر (تاسك 63).
            [$materialsCost, $materialsTotal] = $this->lineMaterials($line, $branchService, $units, $mayEditMaterials);

            // الأرضية تُفحص هنا لا مع السقف أعلاه: أحد حدَّيها تكلفةُ خامات
            // السطر، ولا تُعرف إلا بعد lineMaterials().
            if ($priceCapApplies) {
                $this->assertPriceAboveFloor($branchService, $unitPrice, $discountPct, $materialsCost, $vatPct, $tier);
            }

            // تاسك 251: لكل صاحب عمولة صفّه، على أساس السطر نفسه مستقلاً عن غيره —
            // 100 ريال بنسبة 10% لأحدهم و5 ثابتة لآخر = 10 و5. ولا يتكرّر في السطر.
            $agentEntries = array_values((array) ($line['agents'] ?? []));
            $agentIds = array_column($agentEntries, 'agent_id');

            if (count($agentIds) !== count(array_unique($agentIds))) {
                throw ValidationException::withMessages([
                    'lines' => 'لا يتكرّر صاحب العمولة في السطر نفسه.',
                ]);
            }

            $lineAgentRows = array_map(fn (array $entry) => $this->lineAgentCommission(
                $entry, $branchService, $lineAgents, $lineSubtotal, $qty,
                $units, $vatPct, $branchId, $materialsTotal,
                $lockedAgentTerms->get(((int) ($entry['agent_id'] ?? 0)).'-'.$branchService->id),
            ), $agentEntries);

            $subtotal += $lineSubtotal;

            $lines[] = [
                'branch_service_id' => $branchService->id,
                'service_name' => $branchService->serviceTemplate->name ?? 'خدمة',
                // Free-text detail typed at the POS; carried through untouched.
                'notes' => $this->normalizeNotes($line['notes'] ?? null),
                'qty' => $qty,
                'unit_price' => $unitPrice,
                'width_cm' => $widthCm,
                'height_cm' => $heightCm,
                // ما يقيسه unit_price في هذا السطر: سعر متر أم سعر وحدة.
                'unit_price_basis' => $branchService->pricing_type ?? ServicePricingTypeEnum::Unit,
                'discount_pct' => $discountPct,
                'subtotal' => $lineSubtotal,
                'commission_pct' => $commissionPct,
                'commission_fixed' => $commissionFixed,
                'commission_amount' => $commissionAmount,
                'materials_cost' => $materialsCost,
                'materials_total' => $materialsTotal,
                // تاسك 77: تكلفةٌ كتبها الموظف بنفسه على خدمة «مفتوحة التكلفة».
                // مفتاحٌ للسجلّ لا للجدول — `writeLines()` يكتب مفاتيح مسمّاة.
                'materials_cost_authored' => ! $mayEditMaterials && self::materialsCostIsOpen($branchService),
                'is_tahazir' => $branchService->is_tahazir,
                'agents' => $lineAgentRows,
            ];
        }

        $subtotal = round($subtotal, 2);

        $customer = $customerId !== null ? Customer::find($customerId) : null;
        // نقاطه ومستواه ومندوبه من حسابه في فرع الفاتورة.
        $account = $customer?->accountFor($branchId);
        $config = LoyaltyConfig::forBranch($branchId);

        $agents = $this->resolveAgents->handle(
            isset($data['agent_ids']) && is_array($data['agent_ids']) ? $data['agent_ids'] : null,
            $branchId,
        );

        // Loyalty benefits (tier discount, redemption) apply only to eligible
        // customers: individual, not agent-linked, on a non-agent invoice —
        // B2B sales are settled via agent terms instead.
        $loyaltyEligible = $agents === []
            && $customer !== null
            && $customer->customer_type === CustomerTypeEnum::Individual
            && $account?->agent_id === null;

        // Discount pipeline: subtotal → tier → coupon → agent → points → VAT.
        [$tierPct, $tierDiscount] = $this->loyalty->tierDiscount($account, $loyaltyEligible, $config, $subtotal);
        $afterTier = round($subtotal - $tierDiscount, 2);

        [$coupon, $couponDiscount] = $this->resolveCoupon($data, $branchId, $afterTier);
        $afterCoupon = round($afterTier - $couponDiscount, 2);

        // discount mode reduces the taxable base; rebate is recorded per agent
        // after the total but never deducted from it. With several agents the
        // per-agent discount amounts are summed (capped at the base), each rate
        // read as a percentage or a flat SAR amount per the agent's type.
        $agentRows = [];
        $agentDiscount = 0.0;

        foreach ($agents as $agent) {
            $discount = $agent['mode'] === AgentDiscountModeEnum::Discount
                ? $this->agentAmount($agent['type'], $agent['rate'], $afterCoupon)
                : 0.0;

            $agentDiscount += $discount;

            $agentRows[] = [
                'agent_id' => $agent['agentId'],
                'discount_mode' => $agent['mode'],
                'discount_type' => $agent['type'],
                'rate' => $agent['rate'],
                'discount_amount' => round($discount, 2),
                'rebate_amount' => 0.0, // filled once the total is known
                'line_commission_amount' => 0.0, // filled from the line commissions below
            ];
        }

        $agentDiscount = round(min($agentDiscount, $afterCoupon), 2);
        $afterAgent = round($afterCoupon - $agentDiscount, 2);

        $requestedPoints = (int) ($data['redeem_points'] ?? 0);

        // الرصيد المتاح لا المسجَّل: النقاط المحجوزة على فواتير هذا العميل التي لم
        // تُعتمد بعد ليست له أن يستبدلها مرة أخرى.
        $available = $customer !== null ? $this->availablePoints->handle($customer, $branchId, $editing) : null;

        [$pointsRedeemed, $pointsDiscount] = $this->loyalty->redemption($account, $loyaltyEligible, $config, $requestedPoints, $afterAgent, $available);

        // الأسعار المُدخلة في نقطة البيع شاملة لضريبة القيمة المضافة: ما يبقى بعد
        // كامل سلسلة الخصومات هو ما يدفعه العميل بالضبط، والضريبة تُستخرج من
        // داخله لا تُضاف فوقه. الضريبة تُحسب بالطرح (الإجمالي − الصافي) لا بالضرب
        // في الصافي، حتى يبقى net + vat = total بالقرش مهما كان التقريب.
        $afterPoints = round($afterAgent - $pointsDiscount, 2);

        // الخصم الإضافي (ApplyInvoiceDiscountAction) يُحفظ عند تعديل الفاتورة —
        // وإلا محاه التعديل بصمت — ولا يتجاوز ما بقي بعد بقية الخصومات.
        $manualDiscount = round(min((float) ($editing?->manual_discount ?? 0), $afterPoints), 2);
        $servicesTotal = round($afterPoints - $manualDiscount, 2);

        // تاسك 93 — وعاءان لا وعاء واحد، وهذا جوهر البند كلّه:
        //
        //   `$servicesNet`  = مال الخدمات صافياً من الضريبة → أساس كل عمولة ونقطة.
        //   `$netBeforeVat` = الإجمالي كلّه صافياً من الضريبة → الضريبة ورمز ZATCA.
        //
        // العميل شدّد بالأحمر: «احتساب العمولات بعد خصم قيمة التوصيل». ورسمُ
        // الشحن يُضاف **بعد** كامل سلسلة الخصومات، فلا يخصمه كوبونٌ ولا فئةٌ ولا
        // نقاط: العميل يدفعه كاملاً مهما بلغ خصمُ خدماته.
        //
        // الشحن صفرٌ في كل فاتورة قائمة، فالوعاءان متطابقان تماماً وكلُّ رقمٍ
        // منشورٍ اليوم يبقى بالحرف — لا هجرة بيانات ولا إعادة حساب.
        // تاسك 170: عدّة طلبات، ورسم الفاتورة مجموعها.
        $shipments = $this->resolveShipments($data, $branchId, $customerId);
        $shippingFee = round(array_sum(array_column($shipments, 'fee')), 2);

        $servicesNet = round($servicesTotal / (1 + $vatPct / 100), 2);

        $total = round($servicesTotal + $shippingFee, 2);
        $netBeforeVat = round($total / (1 + $vatPct / 100), 2);
        $vatAmount = round($total - $netBeforeVat, 2);

        // Rebate is computed on that net value, independently per agent —
        // وعلى **مال الخدمات وحده**: ريبيتٌ على أجرة السائق ليس عمولةَ مندوب.
        foreach ($agents as $i => $agent) {
            if ($agent['mode'] === AgentDiscountModeEnum::Rebate) {
                $agentRows[$i]['rebate_amount'] = $this->agentAmount($agent['type'], $agent['rate'], $servicesNet);
            }
        }

        // Per-line commission owners accrue onto the same pivot rows: an agent
        // already attached at invoice level keeps their row (merged), one picked
        // only on lines gets a row with no invoice-level discount/rebate effect.
        // Like rebates, the amount never touches the customer's total and is
        // settled with agent payments once the invoice is paid.
        $lineCommissions = [];

        foreach ($lines as $line) {
            foreach ($line['agents'] as $entry) {
                if ($entry['commission_amount'] > 0) {
                    $lineCommissions[$entry['agent_id']] = round(
                        ($lineCommissions[$entry['agent_id']] ?? 0.0) + $entry['commission_amount'],
                        2,
                    );
                }
            }
        }

        foreach ($agentRows as $i => $row) {
            if (isset($lineCommissions[$row['agent_id']])) {
                $agentRows[$i]['line_commission_amount'] = $lineCommissions[$row['agent_id']];
                unset($lineCommissions[$row['agent_id']]);
            }
        }

        foreach ($lineCommissions as $agentId => $amount) {
            $profile = $lineAgents->get($agentId)?->agentProfile;

            $agentRows[] = [
                'agent_id' => $agentId,
                'discount_mode' => $profile->discount_mode ?? AgentDiscountModeEnum::Rebate,
                'discount_type' => $profile->discount_type ?? AgentDiscountTypeEnum::Percentage,
                'rate' => (float) ($profile->rate ?? 0),
                'discount_amount' => 0.0,
                'rebate_amount' => 0.0,
                'line_commission_amount' => $amount,
            ];
        }

        // Employee commission is earned on the net service value the customer
        // actually pays — after every invoice-level deduction (tier, coupon,
        // agent discount, points), after VAT is stripped out, and after the cost
        // of the materials the centre consumed is taken off: that cost is not
        // profit, so no commission is owed on it. Each line takes its share of
        // the net value proportionally to its gross subtotal, subtracts its own
        // materials, and only then applies the employee's rate. The results are
        // what get persisted to the lines and the immutable commission ledger, so
        // the employee is actually paid the reduced figure. Agent rebate and the
        // per-line commission owner sit outside this base and are untouched.
        //
        // Materials are deliberately NOT scaled by the ratio: they are a real SAR
        // cost that does not shrink because the customer was given a discount. A
        // heavily discounted line can therefore have its whole base eaten — the
        // clamp stops it at zero rather than letting commission go negative.
        //
        // تاسك 93: النسبة تُقاس على `$servicesNet` لا على إجمالي الفاتورة —
        // رسم التوصيل خارج أساس العمولة بنصّ العميل، فرفعُه لا يزيد ريالاً
        // واحداً لأحد.
        $helpers = $this->resolveHelpers($data, $user, $branchId);
        $commissions = $this->commissions($lines, $helpers, $servicesNet, $subtotal, $vatPct);

        foreach ($commissions['lines'] as $i => $commission) {
            $lines[$i]['commission_amount'] = $commission;
        }

        foreach ($commissions['helpers'] as $i => $amounts) {
            $helpers[$i] = [...$helpers[$i], ...$amounts];
        }

        $totalCommission = round(array_sum(array_column($lines, 'commission_amount')), 2);

        return [
            'attributes' => [
                'customer_id' => $customerId,
                'coupon_id' => $coupon?->id,
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'subtotal' => $subtotal,
                'tier_discount_pct' => $tierPct,
                'tier_discount_amount' => $tierDiscount,
                'coupon_discount' => $couponDiscount,
                'agent_discount' => $agentDiscount,
                'points_redeemed' => $pointsRedeemed,
                'points_discount' => $pointsDiscount,
                'manual_discount' => $manualDiscount,
                'vat_pct' => $vatPct,
                'vat_amount' => $vatAmount,
                'total_amount' => $total,
                'employee_commission' => $totalCommission,
                // تاسك 93 — التوصيل. الرسم داخلٌ في `total_amount` أعلاه،
                // وخارجٌ عن كل أساس عمولة ونقطة.
                'shipping_fee' => $shippingFee,
                // Invoice-level remark for the customer — carried through
                // untouched, like the per-line detail.
                'notes' => $this->normalizeNotes($data['notes'] ?? null),
                // تاسك 100: «ملاحظات داخلية» لم تعد عموداً — ينشرها فعلا
                // الإنشاء والتعديل رسالةً في المحادثة الداخلية.
                // موعد تسليم العمل، بدقّة الدقيقة كما اختاره الكاشير.
                'delivery_at' => $this->normalizeDeliveryAt($data['delivery_at'] ?? null),
            ],
            'lines' => $lines,
            'helpers' => $helpers,
            'shipments' => $shipments,
            'agents' => $agentRows,
            'coupon' => $coupon,
            'pointsRedeemed' => $pointsRedeemed,
        ];
    }

    /**
     * Each line's employee commission once the invoice's net service value is
     * known: the line takes its share of `$servicesNet` by gross subtotal, sheds
     * its own materials (never scaled — clamped at zero), and only then the
     * employee's rate applies. Shared with ApplyInvoiceDiscountAction, which
     * re-runs it on the stored lines when a discount moves the net.
     *
     * المساعدون: حصّة كلٍّ منهم صافيةً من الضريبة — مبلغٌ شاملٌ يُقسم على (1 + ض)،
     * أو نسبةٌ من مال الخدمات الصافي — تُقتطع من أساس صاحب الفاتورة **بعد**
     * الخامات، فتنكمش أسس أسطره كلها بالنسبة نفسها، ويأخذ المساعد نسبته هو على
     * حصّته. فالفاتورة بـ60 وعارف بـ20: صاحبها على 40 وعارف على 20 — والحصة تُقتطع
     * وإن كانت نسبة المساعد صفراً (قرار العميل). ولا تتجاوز الحصص ذلك الأساس.
     * بلا مساعدين لا يتغيّر رقمٌ واحد.
     *
     * العمولة الثابتة (commission_fixed للوحدة): المبلغ × الكمية بلا خصم خامات
     * ولا أثر لصافي الفاتورة، وتنكمش بحصص المساعدين كغيرها.
     *
     * @param  iterable<int, array{subtotal: float|string, materials_total: float|string, commission_pct: float|string}|\ArrayAccess<string, mixed>>  $lines
     * @param  iterable<int, array{share_type: string, share_value: float|string, commission_pct: float|string}|\ArrayAccess<string, mixed>>  $helpers
     * @return array{lines: array<int, float>, helpers: array<int, array{share_net: float, commission_amount: float}>} keyed as the inputs
     */
    public function commissions(iterable $lines, iterable $helpers, float $servicesNet, float $subtotal, float $vatPct): array
    {
        $ratio = $subtotal > 0 ? $servicesNet / $subtotal : 0.0;
        $bases = [];
        $rates = [];
        $fixed = [];

        foreach ($lines as $i => $line) {
            $lineNet = round((float) $line['subtotal'] * $ratio, 2);
            $materials = min((float) $line['materials_total'], $lineNet);
            $bases[$i] = round($lineNet - $materials, 2);
            $rates[$i] = (float) $line['commission_pct'];
            $fixed[$i] = ($line['commission_fixed'] ?? null) !== null ? (float) $line['commission_fixed'] * (float) $line['qty'] : null;
        }

        $pool = round(array_sum($bases), 2);
        $helperAmounts = [];

        foreach ($helpers as $i => $helper) {
            $share = $helper['share_type'] === 'percentage'
                ? round($servicesNet * (float) $helper['share_value'] / 100, 2)
                : round((float) $helper['share_value'] / (1 + $vatPct / 100), 2);

            $helperAmounts[$i] = [
                'share_net' => $share,
                'commission_amount' => round($share * (float) $helper['commission_pct'] / 100, 2),
            ];
        }

        $shared = round(array_sum(array_column($helperAmounts, 'share_net')), 2);

        if ($shared > $pool) {
            throw ValidationException::withMessages([
                'helpers' => 'مجموع حصص المساعدين ('.number_format($shared, 2).' ر.س صافية من الضريبة) يتجاوز صافي الفاتورة بعد الضريبة والخامات ('.number_format($pool, 2).' ر.س).',
            ]);
        }

        // أساسٌ صفريّ لا حصص فيه (رُفض أعلاه)، فلا ينكمش الثابت.
        $kept = $pool > 0 ? ($pool - $shared) / $pool : 1.0;
        $lineAmounts = [];

        foreach ($bases as $i => $base) {
            $lineAmounts[$i] = $fixed[$i] === null
                ? round(round($base * $kept, 2) * $rates[$i] / 100, 2)
                : round($fixed[$i] * $kept, 2);
        }

        return ['lines' => $lineAmounts, 'helpers' => $helperAmounts];
    }

    /**
     * المساعدون كما أُرسلوا، محسومةً هويّاتهم ونسبهم: موظفٌ نشطٌ في الفرع غير
     * صاحب الفاتورة، على خدمةٍ من خدمات الفرع — وإن لم تكن في الفاتورة. ونسبته
     * نسبته هو على تلك الخدمة (user_services)، وبلا نسبةٍ صفر: تُسجَّل مساعدته ولا
     * عمولة له، كالموظف نفسه.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{user_id: int, branch_service_id: int, service_name: string, share_type: string, share_value: float, commission_pct: float, is_tahazir: bool}>
     */
    private function resolveHelpers(array $data, User $owner, int $branchId): array
    {
        $rows = array_values((array) ($data['helpers'] ?? []));

        if ($rows === []) {
            return [];
        }

        $userIds = array_map(fn ($row) => (int) $row['user_id'], $rows);
        $serviceIds = array_map(fn ($row) => (int) $row['branch_service_id'], $rows);

        $users = User::query()
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('name', Roles::EMPLOYEE->value))
            ->whereKey($userIds)
            ->pluck('id')
            ->flip();

        $services = BranchService::query()
            ->where('branch_id', $branchId)
            ->whereKey($serviceIds)
            ->sellable()
            ->with('serviceTemplate:id,name')
            ->get()
            ->keyBy('id');

        $rates = UserService::query()
            ->whereIn('user_id', $userIds)
            ->whereIn('branch_service_id', $serviceIds)
            ->get()
            ->mapWithKeys(fn (UserService $r) => [$r->user_id.'-'.$r->branch_service_id => (float) $r->commission_override_pct]);

        return array_map(function (array $row) use ($owner, $users, $services, $rates) {
            $userId = (int) $row['user_id'];
            $service = $services->get((int) $row['branch_service_id']);
            $value = round((float) $row['share_value'], 2);

            if ($userId === (int) $owner->id || ! $users->has($userId)) {
                throw ValidationException::withMessages([
                    'helpers' => 'المساعد يجب أن يكون موظفاً نشطاً في الفرع غير صاحب الفاتورة.',
                ]);
            }

            if (! $service) {
                throw ValidationException::withMessages([
                    'helpers' => 'خدمة المساعد غير متاحة في هذا الفرع.',
                ]);
            }

            if ($row['share_type'] === 'percentage' && $value > 100) {
                throw ValidationException::withMessages([
                    'helpers' => 'نسبة مساعدة الموظف يجب ألا تتجاوز 100%.',
                ]);
            }

            return [
                'user_id' => $userId,
                'branch_service_id' => $service->id,
                'service_name' => $service->serviceTemplate->name ?? 'خدمة',
                'share_type' => $row['share_type'],
                'share_value' => $value,
                'commission_pct' => $rates[$userId.'-'.$service->id] ?? 0.0,
                'is_tahazir' => (bool) $service->is_tahazir,
            ];
        }, $rows);
    }

    /**
     * Load the active branch agents referenced by the lines' commission owners,
     * keyed by id, with their profiles for the pivot-row snapshot.
     *
     * @param  array<string, mixed>  $data
     * @return Collection<int, Agent>
     */
    private function resolveLineAgents(array $data, int $branchId): Collection
    {
        $ids = collect((array) $data['lines'])
            // تاسك 258: لا تُمرَّر intval اسماً إلى map — المجموعة تمرّر المفتاح أساساً لها، ونقطة البيع
            // ترسل FormData فالمعرّف نصّ: intval("58", 1) = 0 فيسقط كل مندوبٍ بعد الأول.
            ->pluck('agents')->collapse()->pluck('agent_id')->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return new Collection;
        }

        return Agent::query()
            ->forBranch($branchId)
            // Terms come along: lineAgentCommission() reads deduct_materials
            // off them for every line (تاسك 69).
            ->withBranchTerms($branchId)
            ->where('is_active', true)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');
    }

    /**
     * تاسك 170 — طلبات التوصيل، كلٌّ بسائقه وعنوانه وشريحته وقيمته. الطلب الذي لا
     * مزوّد له ولا شريحة يسقط: لا توصيل فيه.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{id: ?int, fee: float, provider_id: ?int, zone_id: ?int, distance_km: ?float, customer_address_id: ?int, address: ?string, save_address: bool, address_label: ?string, location_url: ?string}>
     */
    private function resolveShipments(array $data, int $branchId, ?int $customerId): array
    {
        return collect(array_values((array) ($data['shipments'] ?? [])))
            ->map(fn ($shipment, $i) => $this->resolveShipment((array) $shipment, "shipments.{$i}", $branchId, $customerId))
            ->filter()->values()->all();
    }

    /**
     * تاسك 93 — يحلّ طلب توصيلٍ واحد ويحسم قيمته.
     *
     * **الشريحة هي مصدر السعر لا الواجهة.** ما يرسله العميل من قيمة يُقبل فقط
     * ممّن يملك تعديلها يدوياً — سوبر أدمن أو مدير فرع أو محاسب — وإلا أُخذ سعر
     * الشريحة كما هو. فموظفٌ يكتب رسماً أقلّ لا يُخفّض على العميل شيئاً.
     *
     * والقرار يُقرأ من **المستخدم الفاعل** لا من صاحب الفاتورة، على منوال
     * `actorMayEditMaterials()` و`actorBoundByPriceCap()`: تعديل المحاسب لفاتورة
     * موظف لا يرث قيد الموظف، وتعديل الموظف لفاتورته لا يرث حرّية المحاسب.
     *
     * التوصيل المجّاني مسموح: قيمة صفر مع بقاء المزوّد مسجّلاً، فلا يُشترط رسمٌ
     * موجب لوجود سائق.
     *
     * @param  array<string, mixed>  $data
     * @return array{id: ?int, fee: float, provider_id: ?int, zone_id: ?int, distance_km: ?float, customer_address_id: ?int, address: ?string, save_address: bool, address_label: ?string, location_url: ?string}|null
     */
    public function resolveShipment(array $data, string $key, int $branchId, ?int $customerId): ?array
    {
        $providerId = (int) ($data['provider_id'] ?? 0) ?: null;
        $zoneId = (int) ($data['zone_id'] ?? 0) ?: null;
        $addressId = (int) ($data['customer_address_id'] ?? 0) ?: null;

        // لا مزوّد ولا شريحة = لا توصيل في هذا الطلب.
        if ($providerId === null && $zoneId === null) {
            return null;
        }

        if ($providerId !== null) {
            $provider = DeliveryProvider::query()
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->find($providerId);

            if (! $provider) {
                throw ValidationException::withMessages([
                    "{$key}.provider_id" => 'مزوّد التوصيل المحدد غير متاح في هذا الفرع.',
                ]);
            }
        }

        $zone = null;

        if ($zoneId !== null) {
            $zone = DeliveryZone::query()
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->find($zoneId);

            if (! $zone) {
                throw ValidationException::withMessages([
                    "{$key}.zone_id" => 'شريحة التوصيل المحددة غير متاحة في هذا الفرع.',
                ]);
            }
        }

        $submitted = isset($data['fee']) && $data['fee'] !== ''
            ? round((float) $data['fee'], 2)
            : null;

        if ($submitted !== null && $submitted < 0) {
            throw ValidationException::withMessages([
                "{$key}.fee" => 'قيمة التوصيل لا تقبل رقماً سالباً.',
            ]);
        }

        if ($this->actorMayEditShippingFee()) {
            // المراجع يكتب ما يرى؛ وإن لم يكتب شيئاً فسعر الشريحة.
            $fee = $submitted ?? ($zone !== null ? (float) $zone->price : 0.0);
        } else {
            // الموظف: سعر الشريحة وحده. وبلا شريحة لا رسم — لا يخترع رقماً.
            $fee = $zone !== null ? (float) $zone->price : 0.0;
        }

        // العنوان لقطةٌ نصّية: يُقرأ من الدفتر إن اختير منه، وإلا فما كُتب في
        // نقطة البيع — والعميل العابر بلا بطاقة يمرّ من هنا بلا صفٍّ في الدفتر.
        $address = $this->normalizeNotes($data['address'] ?? null);

        if ($addressId !== null) {
            $saved = CustomerAddress::query()
                // بلا عميل لا دفتر عناوين، فأيّ رقم عنوانٍ هنا لعميلٍ آخر.
                ->where('customer_id', $customerId)
                ->where('branch_id', $branchId)
                ->find($addressId);

            if (! $saved) {
                throw ValidationException::withMessages([
                    "{$key}.customer_address_id" => 'العنوان المحدد لا يخصّ هذا العميل.',
                ]);
            }

            $address ??= $saved->address;
        }

        return [
            'id' => (int) ($data['id'] ?? 0) ?: null,
            'fee' => round($fee, 2),
            'provider_id' => $providerId,
            'zone_id' => $zoneId,
            'distance_km' => isset($data['distance_km']) && $data['distance_km'] !== ''
                ? round((float) $data['distance_km'], 2)
                : null,
            'customer_address_id' => $addressId,
            'address' => $address,
            // تُستهلك عند الحفظ (SyncsServiceInvoiceShipments) لا في الحساب.
            'save_address' => (bool) ($data['save_address'] ?? false),
            'address_label' => $data['address_label'] ?? null,
            'location_url' => $data['location_url'] ?? null,
        ];
    }

    /**
     * من يملك تعديل قيمة التوصيل يدوياً؟ العميل حسمها: مدير النظام ومدير الفرع
     * والمحاسب — «الإدارة» — لا الموظف. والمنع في صميم الحساب لا في الشاشة، فلا
     * يُلتفّ عليه بطلبٍ مباشر.
     */
    private function actorMayEditShippingFee(): bool
    {
        return ! (auth()->user()?->roleName?->isEmployee() ?? false);
    }

    /**
     * Whether the acting user may price a line's materials. Employees may not
     * (تاسك 54): the amount comes off their own commission base, so letting them
     * type it would let them pay themselves more. Everyone else who reaches the
     * service POS — branch admin, super admin — writes it freely, and the
     * accountant sets the default on the service itself.
     *
     * The check reads the *actor*, deliberately not the User the calculator was
     * handed: the edit path passes the invoice's owning employee. With no
     * authenticated actor (console, seeders) the payload is trusted as before.
     */
    private function actorMayEditMaterials(): bool
    {
        return ! (auth()->user()?->roleName?->isEmployee() ?? false);
    }

    /**
     * هل يخضع المستخدم الفاعل لسقف سعر البيع؟ الموظف وحده يخضع له — وهو نفسه
     * المستخدم الذي يُمنع من تحرير الخامات.
     */
    private function actorBoundByPriceCap(): bool
    {
        return auth()->user()?->roleName?->isEmployee() ?? false;
    }

    /**
     * يمنع البيع بأعلى من سقف الخدمة. السقف اختياري: خدمة بلا سقف (null) سعرها
     * مفتوح كما كان دائماً، وكذلك سقف صفر أو أقل — لا يُقرأ «صفر» أمراً بالمجانية.
     *
     * السقف يقيس السعر المكتوب نفسه لا إجمالي السطر: سعر الوحدة لخدمة بالوحدة،
     * وسعر المتر لخدمة بالمتر المربع — وكلاهما هو unit_price بعد أن صار سعرُ سطر
     * المتر سعرَ مترٍ لا سعرَ قطعة. فمهما كبر المقاس لا يتجاوز السطر سقفه، لأن
     * السقف على المتر لا على المجموع. المقارنة على منزلتين — نفس دقّة العمود
     * المخزَّن — كي لا يُرفض سعرٌ يطابق السقف لفارقٍ في الفاصلة العائمة.
     */
    private function assertPriceWithinCap(BranchService $branchService, float $unitPrice, ?array $tier = null): void
    {
        // تاسك 241: «أعلى سعر» للشريحة إن كُتب، وإلا سقف الخدمة.
        $cap = $tier['max_price'] ?? ($branchService->max_selling_price !== null ? (float) $branchService->max_selling_price : null);

        if ($cap === null || $cap <= 0) {
            return;
        }

        if (round($unitPrice, 2) <= round($cap, 2)) {
            return;
        }

        $name = $branchService->serviceTemplate?->name;
        // تاسك 80: الحدّ يقيس سعر وحدة القياس لكل تسعير مقاسيّ — المربع والطولي.
        $isMeasured = $branchService->pricing_type?->isMeasured() === true;

        throw ValidationException::withMessages([
            'lines' => ($isMeasured ? "سعر المتر على \"{$name}\"" : "سعر \"{$name}\"")
                .' يتجاوز الحد الأعلى المسموح ('.number_format($cap, 2).' ر.س'.($isMeasured ? ' للمتر' : '').').',
        ]);
    }

    /**
     * يمنع البيع بأقل من أرضية السطر (تاسك 65). الأرضية حدَّان يُؤخذ **أعلاهما**:
     *
     * - `min_selling_price` — رقمٌ يكتبه مدير الفرع على الخدمة (تاسك 64).
     * - **تكلفة خامات السطر** — «لا يمكن التسعير أقل من تكلفة الخامة» بنصّ العميل.
     *   وهي للوحدة نفسها التي يقيسها السعر بعد التاسك 63 (للمتر في خدمة المتر،
     *   وللقطعة في خدمة الوحدة)، فالطرفان متناظران بلا قسمة على المساحة.
     *
     * وأي حدٍّ فارغ أو صفر يُسقَط من المقارنة، كما يُقرأ السقف الصفري «مفتوحاً».
     *
     * **ما يُقاس هو المقبوض لا المكتوب**، وهذا يخالف السقف عن قصد ولا يُوحَّدان:
     * السقف يحمي **العميل** من سعرٍ مرتفع فيقيس السعر المكتوب قبل الخصم، والأرضية
     * تحمي **المركز** من خسارة فتقيس ما يدخل الصندوق فعلاً — أي بعد خصم السطر،
     * وإلا مرّ سعرٌ فوق التكلفة ثم أنزله خصمُ 50% تحتها.
     *
     * **والمقارنة كلها شاملة الضريبة**، لأن الرقم الذي يكتبه الكاشير شاملٌ لها
     * منذ التاسك 37 فلا يُقارَن برقمٍ بلغةٍ أخرى. ولكلٍّ من الحدَّين طبيعته:
     *
     * - `min_selling_price` **سعرٌ** يكتبه المدير، والأسعار في هذا النظام شاملة
     *   الضريبة، فيُقارَن كما هو بلا قسمة ولا ضرب.
     * - **تكلفة الخامة** مبلغُ **تكلفة** صافٍ (وتبقى صافيةً في كل مكان آخر —
     *   خصمُها من أساس العمولة لم يتغيّر)، فتُرفع بالضريبة هنا وحدها لتُقاس
     *   بلغة السعر: خامةٌ بـ20 تعني «اكتب 23.00 فأكثر»، وهو رقمٌ يراه الموظف
     *   في الرسالة فيعرف ما يكتب بدل أن يجرّب.
     *
     * والنتيجة الحسابية لطرف الخامات هي نفسها قبل التعديل (السعر ÷ 1.15 مقابل
     * التكلفة = السعر مقابل التكلفة × 1.15)؛ المتغيّر لغةُ العرض وقراءةُ
     * `min_selling_price` وحدها.
     */
    public function assertPriceAboveFloor(
        BranchService $branchService,
        float $unitPrice,
        float $discountPct,
        float $materialsCost,
        float $vatPct,
        ?array $tier = null,
    ): void {
        // تاسك 241: «أقل سعر» للشريحة إن كُتب، وإلا أرضية الخدمة.
        $configured = (float) ($tier['min_price'] ?? $branchService->min_selling_price ?? 0);
        // التكلفة الصافية تُرفع بالضريبة لتُقاس بلغة السعر المكتوب.
        $materialsGross = round($materialsCost * (1 + $vatPct / 100), 2);

        $floor = max($configured, $materialsGross);

        if ($floor <= 0) {
            return;
        }

        $effective = round($unitPrice * (1 - $discountPct / 100), 2);

        if ($effective >= round($floor, 2)) {
            return;
        }

        $name = $branchService->serviceTemplate?->name;
        $isMeasured = $branchService->pricing_type?->isMeasured() === true;
        $unit = $isMeasured ? ' للمتر' : '';
        // يُسمّى الحدّ الذي لُمس، وإلا بحث الموظف عن رقمٍ لا يراه في أي شاشة.
        // وطرف الخامات يذكر أصله الصافي أيضاً، وإلا بحث عن الـ23 في شاشة كُتب
        // فيها 20.
        $reason = $materialsGross > $configured
            ? 'تكلفة الخامات شاملةً الضريبة ('.number_format($materialsGross, 2).' ر.س'.$unit
                .' = '.number_format($materialsCost, 2).' + ضريبة)'
            : 'أقل سعر للبيع ('.number_format($configured, 2).' ر.س'.$unit.')';

        throw ValidationException::withMessages([
            'lines' => ($isMeasured ? "سعر المتر على \"{$name}\"" : "سعر \"{$name}\"")
                .' بعد الخصم ('.number_format($effective, 2).' ر.س'.$unit.' شاملة الضريبة)'
                ." يقلّ عن {$reason}.",
        ]);
    }

    /**
     * Resolve a line's materials cost. The POS toggle decides whether the line
     * carries materials at all and is independent of the service definition: it
     * is merely prefilled from it, so a service with no materials can still be
     * charged an exceptional one and a service that normally has them can be
     * cleared. The submitted amount wins whenever the toggle is on; the service
     * default only fills in when the POS sent nothing.
     *
     * For an employee ($mayEdit false) both halves are read off the service
     * definition instead — the toggle too, since switching materials off raises
     * the commission just as surely as zeroing the amount.
     *
     * تاسك 63: الوحدة التي يقيسها `materials_cost` تتبع تسعير الخدمة، فيُضرب في
     * **الوحدات المُفوترة** ($units) لا في عدد القطع: خدمةٌ بالمتر المربع تكلفة
     * خامتها للمتر — استكر 100×70 سم بخامة 10 ر.س يُحمَّل 7 لا 10 — وخدمةٌ
     * بالوحدة تكلفتها للقطعة كما كانت. وهو نفس ما يفعله خصمُ المخزون منذ تاسك 50
     * (`ServiceInvoiceLine::billableQty()`)، فالرقمان المحاسبي والعيني يقيسان
     * الآن الشيء نفسه.
     *
     * @param  array<string, mixed>  $line
     * @param  float  $units  الوحدات المُفوترة في السطر — القطع أو الأمتار المربعة
     * @return array{0: float, 1: float} per-unit cost, line total
     */
    private function lineMaterials(array $line, BranchService $branchService, float $units, bool $mayEdit): array
    {
        if (! $mayEdit) {
            // الخدمة بلا خامات تبقى مغلقة تماماً: الموظف لا يفعّل خامات لخدمة
            // لم تُعرَّف بها (تاسك 54، ولم يوسَّعه تاسك 77).
            if (! $branchService->has_materials) {
                return [0.0, 0.0];
            }

            // تاسك 77: صفرٌ في تعريف الخدمة معناه «تُحدَّد وقت البيع» — ثغرة
            // مضبوطة في منع تاسك 54، ولها وحدها يُقرأ ما أرسله الموظف. وما عدا
            // ذلك يبقى الرقم من تعريف الخدمة والمرسَل مُهمَل حرفياً.
            $cost = self::materialsCostIsOpen($branchService)
                ? (float) ($line['materials_cost'] ?? 0)
                : (float) $branchService->materials_cost;

            $cost = round(max(0.0, $cost), 2);

            return [$cost, round($cost * $units, 2)];
        }

        $hasMaterials = array_key_exists('has_materials', $line)
            ? (bool) $line['has_materials']
            : (bool) $branchService->has_materials;

        if (! $hasMaterials) {
            return [0.0, 0.0];
        }

        $cost = isset($line['materials_cost']) && $line['materials_cost'] !== ''
            ? (float) $line['materials_cost']
            : (float) $branchService->materials_cost;

        $cost = round(max(0.0, $cost), 2);

        return [$cost, round($cost * $units, 2)];
    }

    /**
     * تاسك 77: خدمةٌ «لها خامات» وتكلفتها صفر معناها أن التكلفة تُحدَّد لكل
     * فاتورة، فيكتبها الموظف في السطر. الشرط مقروءٌ من مكانٍ واحد: الحساب
     * والتحقّق والواجهة كلها تسأل السؤال نفسه.
     */
    public static function materialsCostIsOpen(BranchService $branchService): bool
    {
        return (bool) $branchService->has_materials && (float) $branchService->materials_cost === 0.0;
    }

    /**
     * Resolve a line's commission-owner terms and compute the amount. The value
     * is whatever the cashier submitted (prefill is a client-side convenience);
     * the amount is always derived here: percentage of the line subtotal net of
     * VAT (post line-discount, never scaled by the invoice-level cascade), a
     * fixed SAR amount per piece, or a per-sqm rate over the line's total area.
     *
     * Only the percentage case divides out VAT — a fixed or per-sqm rate is an
     * agreed SAR figure with no tax inside it to strip.
     *
     * تاسك 69: and only the percentage case can have the line's materials cost
     * taken off its base first, when this branch's terms with the owner say so
     * — mirroring what تاسك 7 already does to the employee's own base. A fixed
     * or per-sqm rate is an agreed amount, not a share of a base, so there is
     * nothing to deduct from.
     *
     * @param  array<string, mixed>  $entry  صفّ صاحب عمولة من السطر: agent_id, commission_type, commission_value
     * @param  Collection<int, Agent>  $lineAgents
     * @return array{agent_id: int, commission_type: LineAgentCommissionTypeEnum, commission_value: float, commission_amount: float}
     */
    private function lineAgentCommission(
        array $entry,
        BranchService $branchService,
        Collection $lineAgents,
        float $lineSubtotal,
        int $qty,
        float $units,
        float $vatPct,
        int $branchId,
        float $materialsTotal,
        ?AgentService $lockedTerm = null,
    ): array {
        $agentId = (int) ($entry['agent_id'] ?? 0);

        // Presence in the collection already means the agent is linked to this
        // branch — resolveLineAgents() filters on that link.
        $agent = $lineAgents->get($agentId);

        if (! $agent) {
            throw ValidationException::withMessages([
                'lines' => 'أحد أصحاب العمولة المحددين غير صالح لهذا الفرع.',
            ]);
        }

        // تاسك 153: إعداد الإدارة يحلّ محلّ ما أرسله الموظف؛ ولا إعداد = ما أرسله.
        $type = $lockedTerm?->commission_type
            ?? LineAgentCommissionTypeEnum::tryFrom((string) ($entry['commission_type'] ?? ''));

        if ($type === null) {
            throw ValidationException::withMessages([
                'lines' => 'نوع عمولة صاحب العمولة غير صالح.',
            ]);
        }

        $value = (float) ($lockedTerm?->commission_value ?? $entry['commission_value'] ?? 0);

        if ($type === LineAgentCommissionTypeEnum::Percentage && $value > 100) {
            throw ValidationException::withMessages([
                'lines' => 'نسبة عمولة صاحب العمولة يجب ألا تتجاوز 100%.',
            ]);
        }

        // تاسك 80: عمولة وحدة القياس تسري على كل تسعير مقاسيّ — المربع والطولي
        // معاً — فلا تبقى خدمة الطولي بلا عمولة متر. والخدمة بالوحدة لا تقيس شيئاً.
        if ($type === LineAgentCommissionTypeEnum::PerSqm
            && $branchService->pricing_type?->isMeasured() !== true) {
            throw ValidationException::withMessages([
                'lines' => 'عمولة وحدة القياس متاحة فقط للخدمات المسعّرة بالمتر المربع أو الطولي.',
            ]);
        }

        $lineNetBeforeVat = round($lineSubtotal / (1 + $vatPct / 100), 2);

        // The employee's base and the owner's are two separate pots paid to two
        // separate people, so charging the materials to both is not a double
        // deduction — it is each pot bearing its own share of the same cost.
        // The floor is zero: materials dearer than the line leave no commission,
        // never a negative one.
        $percentageBase = $agent->termsForBranch($branchId)?->deduct_materials
            ? max(0.0, round($lineNetBeforeVat - $materialsTotal, 2))
            : $lineNetBeforeVat;

        $amount = match ($type) {
            LineAgentCommissionTypeEnum::Percentage => round($percentageBase * $value / 100, 2),
            LineAgentCommissionTypeEnum::Fixed => round($value * $qty, 2),
            // المضروب فيه هو نفس الوحدات المشتقّة أعلاه: أمتارٌ مربعة للمربع
            // وأمتارٌ طولية للطولي، وكلتاهما تحمل الكمية بداخلها.
            LineAgentCommissionTypeEnum::PerSqm => round($units * $value, 2),
        };

        return ['agent_id' => $agentId, 'commission_type' => $type, 'commission_value' => $value, 'commission_amount' => $amount];
    }

    /**
     * Agent discount/rebate amount for a base: a percentage of the base, or a
     * flat SAR amount capped at the base. Mirrors the coupon fixed/percentage
     * rule so the two behave the same.
     */
    public function agentAmount(AgentDiscountTypeEnum $type, float $rate, float $base): float
    {
        $amount = $type === AgentDiscountTypeEnum::Fixed
            ? $rate
            : $base * $rate / 100;

        return round(min($amount, $base), 2);
    }

    /**
     * Trim a free-text field (a line's detail or the invoice's own remark),
     * collapsing a blank field to null so an untouched box never persists an
     * empty string.
     */
    private function normalizeNotes(mixed $notes): ?string
    {
        if (! is_string($notes)) {
            return null;
        }

        $trimmed = trim($notes);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * موعد التسليم كما وصل من الواجهة («YYYY-MM-DD HH:MM») إلى تاريخ بدقّة
     * الدقيقة (الثواني مصفّرة)، أو null لصندوق فارغ. الصيغة تحقّقت في الـ Request.
     */
    private function normalizeDeliveryAt(mixed $deliveryAt): ?CarbonImmutable
    {
        if (! is_string($deliveryAt) || trim($deliveryAt) === '') {
            return null;
        }

        return CarbonImmutable::parse($deliveryAt)->startOfMinute();
    }

    /**
     * Resolve the customer for the invoice: an explicit customer, a walk-in
     * (found-or-created from name/phone), or none (cash customer).
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveCustomerId(array $data, int $branchId, ?ServiceInvoice $editing = null): ?int
    {
        if (! empty($data['customer_id'])) {
            $id = (int) $data['customer_id'];

            // الطلب يتحقّق من وجود العميل فقط؛ الفرع يُحسم هنا. عميل الفاتورة
            // الحالي يُقبل كما هو، فلا تُقفل فاتورة قديمة عن التعديل.
            if ($id !== (int) $editing?->customer_id
                && ! Customer::query()->inBranch($branchId)->whereKey($id)->exists()) {
                throw ValidationException::withMessages([
                    'customer_id' => 'العميل المحدد لا يتبع فرع هذه الفاتورة.',
                ]);
            }

            return $id;
        }

        $name = trim((string) ($data['walkin_name'] ?? ''));
        $phone = trim((string) ($data['walkin_phone'] ?? ''));
        $taxNumber = trim((string) ($data['walkin_tax_number'] ?? ''));

        if ($name === '' && $phone === '') {
            return null;
        }

        return Customer::resolveWalkIn($branchId, $name, $phone ?: null, $taxNumber ?: null)->id;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: ?Coupon, 1: float}
     */
    private function resolveCoupon(array $data, int $branchId, float $base): array
    {
        $code = trim((string) ($data['coupon_code'] ?? ''));

        if ($code === '') {
            return [null, 0.0];
        }

        $coupon = Coupon::query()
            ->where('branch_id', $branchId)
            ->whereRaw('LOWER(code) = ?', [mb_strtolower($code)])
            ->first();

        if (! $coupon
            || ! $coupon->is_active
            || ($coupon->expires_at !== null && $coupon->expires_at->isPast())
            || ($coupon->capacity !== null && $coupon->used_count >= $coupon->capacity)
        ) {
            throw ValidationException::withMessages([
                'coupon_code' => 'الكوبون غير صالح أو منتهي الصلاحية.',
            ]);
        }

        $discount = $coupon->discount_type === CouponDiscountTypeEnum::Percentage
            ? $base * (float) $coupon->discount_value / 100
            : (float) $coupon->discount_value;

        return [$coupon, round(min($discount, $base), 2)];
    }
}
