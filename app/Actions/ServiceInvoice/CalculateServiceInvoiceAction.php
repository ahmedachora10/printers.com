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
     * @param  ServiceInvoice|null  $editing  The invoice being recalculated, if this is an edit:
     *                                        its reserved points are its own, so they do not count
     *                                        against it.
     * @param  array<int, bool>  $savedDeductions  branch_service_id => the edited invoice's own `deduct_materials`
     * @return array{attributes: array<string, mixed>, lines: list<CalculatedLine>, agents: list<array<string, mixed>>, coupon: ?Coupon, pointsRedeemed: int}
     */
    public function handle(array $data, User $user, int $branchId, float $vatPct, ?ServiceInvoice $editing = null, array $savedDeductions = []): array
    {
        $customerId = $this->resolveCustomerId($data, $branchId, $editing);

        // Load the branch services referenced by the lines so we can resolve
        // their name, commission rate, tahazir flag and discount ceiling.
        $branchServiceIds = collect((array) $data['lines'])->pluck('branch_service_id')->unique();

        // Task 116: unsellable ones are not loaded at all — so a line coming back with a service
        // the super admin disabled fails the `$branchService` condition below with the same
        // message.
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

        // Task 153: the agent commission set for the service is imposed on the employee only —
        // branch managers and super admins may override it. Decided by the acting user, like the
        // price cap.
        $lockedAgentTerms = $lineAgents->isNotEmpty() && $this->actorBoundByPriceCap()
            ? AgentService::query()
                ->whereIn('agent_id', $lineAgents->keys())
                ->whereIn('branch_service_id', $branchServiceIds)
                ->get()
                ->keyBy(fn (AgentService $t) => $t->agent_id.'-'.$t->branch_service_id)
            : collect();

        // Task 54: the materials cost comes off the employee's commission base (Task 7), so the
        // employee does not write it for themselves. Decided once here from the acting user — not
        // the invoice owner, since the edit path passes the invoice's employee rather than whoever
        // is editing it.
        $mayEditMaterials = $this->actorMayEditMaterials();

        // The selling price cap binds the employee only; the accountant and branch manager sell at
        // whatever they see fit. Like the materials decision, it is read from the acting user
        // rather than the invoice owner, so an accountant editing an employee's invoice does not
        // inherit the employee's restriction.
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

            // A service priced by the square meter: dimensions are required — they are part of the
            // order and the per-meter commission is computed from them — and the price coming from
            // the POS is the **meter price**, not the piece price: filled from the service price
            // and still overridable (Task 44), with line total = quantity × area × meter price. It
            // only falls back to the service price when no positive price arrives, so a meter is
            // never billed at zero because the field was left blank.
            $widthCm = isset($line['width_cm']) && $line['width_cm'] !== '' ? (float) $line['width_cm'] : null;
            $heightCm = isset($line['height_cm']) && $line['height_cm'] !== '' ? (float) $line['height_cm'] : null;

            if ($branchService->pricing_type === ServicePricingTypeEnum::Sqm) {
                if ($widthCm === null || $widthCm <= 0 || $heightCm === null || $heightCm <= 0) {
                    throw ValidationException::withMessages([
                        'lines' => "أدخل العرض والطول لخدمة \"{$branchService->serviceTemplate?->name}\" المسعّرة بالمتر المربع.",
                    ]);
                }

                // The area is not rounded — only the total is, and the UI does the same.
                $units = $qty * (($widthCm / 100) * ($heightCm / 100));
            } elseif ($branchService->pricing_type === ServicePricingTypeEnum::Linear) {
                // Task 80: linear is one dimension, not two — stored in width_cm with height_cm
                // left empty, so everything built on dimensions (materials, per-unit commission,
                // print sheets) reads the same dimension without a third branch.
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

            // Task 241: the quantity tier — on this line's units only (pieces, or total meters). A
            // positive submitted price stands (Task 44); otherwise the tier price, then the unit
            // price for a measured service (`price_per_sqm` reads as "unit price"). A per-piece
            // service without a tier keeps the submitted price, as before.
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
            // Client answers (question 5): a fixed amount per unit replaces the percentage.
            $rate = $commissionRates->get($branchService->id);
            $commissionFixed = $rate?->commission_amount !== null ? (float) $rate->commission_amount : null;
            $commissionPct = $commissionFixed === null ? (float) ($rate?->commission_override_pct ?? 0) : 0.0;
            $commissionAmount = $commissionFixed === null
                ? round($lineSubtotal * $commissionPct / 100, 2)
                : round($commissionFixed * $qty, 2);

            // Materials cost: what carrying out this line consumed. The value defaults to the
            // service definition and stays editable in the POS, and it can be switched on for a
            // service with no defined materials (exceptional ones) or off for one that has them.
            // The amount is **per unit**, so it is multiplied by the same billed units as the
            // price: pieces for a per-piece service, total square meters for a per-meter one (Task
            // 63).
            [$materialsCost, $materialsTotal] = $this->lineMaterials($line, $branchService, $units, $mayEditMaterials);

            // The floor is checked here rather than with the cap above: one of its two bounds is
            // the line's materials cost, known only after lineMaterials().
            if ($priceCapApplies) {
                $this->assertPriceAboveFloor($branchService, $unitPrice, $discountPct, $materialsCost, $vatPct, $tier);
            }

            // Task 251: each commission owner has their own row, on the same line base
            // independently of the others — 100 SAR at 10% for one and a fixed 5 for another = 10
            // and 5. No owner repeats within a line.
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
                // What unit_price measures on this line: a meter price or a unit price.
                'unit_price_basis' => $branchService->pricing_type ?? ServicePricingTypeEnum::Unit,
                'discount_pct' => $discountPct,
                'subtotal' => $lineSubtotal,
                'commission_pct' => $commissionPct,
                'commission_fixed' => $commissionFixed,
                'commission_amount' => $commissionAmount,
                'materials_cost' => $materialsCost,
                'materials_total' => $materialsTotal,
                // An edited invoice keeps the choice it was saved under.
                'deduct_materials' => $savedDeductions[$branchService->id] ?? $branchService->deduct_materials,
                // Task 77: a cost the employee typed themselves on an "open cost" service. A key
                // for the log, not the table — `writeLines()` writes named keys.
                'materials_cost_authored' => ! $mayEditMaterials && self::materialsCostIsOpen($branchService),
                'is_tahazir' => $branchService->is_tahazir,
                'agents' => $lineAgentRows,
            ];
        }

        $subtotal = round($subtotal, 2);

        $customer = $customerId !== null ? Customer::find($customerId) : null;
        // Points, tier and agent come from the customer's account in the invoice's branch.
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

        // The available balance, not the recorded one: points reserved on this customer's
        // unapproved invoices may not be redeemed again.
        $available = $customer !== null ? $this->availablePoints->handle($customer, $branchId, $editing) : null;

        [$pointsRedeemed, $pointsDiscount] = $this->loyalty->redemption($account, $loyaltyEligible, $config, $requestedPoints, $afterAgent, $available);

        // Prices entered in the POS include VAT: what remains after the whole discount chain is
        // exactly what the customer pays, and VAT is extracted from inside it rather than added on
        // top. VAT is computed by subtraction (total − net), not by multiplying the net, so that
        // net + vat = total to the halala whatever the rounding.
        $afterPoints = round($afterAgent - $pointsDiscount, 2);

        // The extra discount (ApplyInvoiceDiscountAction) is preserved when the invoice is edited —
        // otherwise the edit would silently erase it — and never exceeds what remains after the
        // other discounts.
        $manualDiscount = round(min((float) ($editing?->manual_discount ?? 0), $afterPoints), 2);
        $servicesTotal = round($afterPoints - $manualDiscount, 2);

        // Task 93 — two pots, not one, and that is the essence of the whole item:
        //
        //   `$servicesNet`  = service money net of VAT → the base of every commission and point.
        //   `$netBeforeVat` = the whole total net of VAT → VAT and the ZATCA code.
        //
        // The client stressed in red: "commissions are computed after deducting the delivery
        // value". The shipping fee is added **after** the whole discount chain, so no coupon, tier
        // or points reduce it: the customer pays it in full however large the discount on their
        // services.
        //
        // Shipping is zero on every existing invoice, so the two pots are identical and every
        // figure published today stays exactly as is — no data migration and no recalculation. Task
        // 170: several deliveries, and the invoice fee is their sum.
        $shipments = $this->resolveShipments($data, $branchId, $customerId);
        $shippingFee = round(array_sum(array_column($shipments, 'fee')), 2);

        $servicesNet = round($servicesTotal / (1 + $vatPct / 100), 2);

        $total = round($servicesTotal + $shippingFee, 2);
        $netBeforeVat = round($total / (1 + $vatPct / 100), 2);
        $vatAmount = round($total - $netBeforeVat, 2);

        // Rebate is computed on that net value, independently per agent — and on **service money
        // only**: a rebate on the driver's wage is not an agent commission.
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

        // Employee commission is earned on the net service value the customer actually pays — after
        // every invoice-level deduction (tier, coupon, agent discount, points), after VAT is
        // stripped out, and after the cost of the materials the centre consumed is taken off: that
        // cost is not profit, so no commission is owed on it. Each line takes its share of the net
        // value proportionally to its gross subtotal, subtracts its own materials, and only then
        // applies the employee's rate. The results are what get persisted to the lines and the
        // immutable commission ledger, so the employee is actually paid the reduced figure. Agent
        // rebate and the per-line commission owner sit outside this base and are untouched.
        //
        // Materials are deliberately NOT scaled by the ratio: they are a real SAR cost that does
        // not shrink because the customer was given a discount. A heavily discounted line can
        // therefore have its whole base eaten — the clamp stops it at zero rather than letting
        // commission go negative.
        //
        // Task 93: the ratio is measured on `$servicesNet`, not the invoice total — the delivery
        // fee is outside the commission base in the client's own words, so raising it earns nobody
        // an extra riyal.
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
                // Task 93 — delivery. The fee is inside `total_amount` above, and outside every
                // commission and points base.
                'shipping_fee' => $shippingFee,
                // Invoice-level remark for the customer — carried through
                // untouched, like the per-line detail.
                'notes' => $this->normalizeNotes($data['notes'] ?? null),
                // Task 100: "internal notes" is no longer a column — the create and update actions
                // post it as a message in the internal thread. The work delivery date, to the
                // minute as the cashier chose it.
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
     * Each line's employee commission once the invoice's net service value is known: the line takes
     * its share of `$servicesNet` by gross subtotal, sheds its own materials (never scaled —
     * clamped at zero), and only then the employee's rate applies. Shared with
     * ApplyInvoiceDiscountAction, which re-runs it on the stored lines when a discount moves the
     * net.
     *
     * Helpers: each one's share net of VAT — an inclusive amount divided by (1 + VAT), or a
     * percentage of the net service money — is taken off the invoice owner's base **after**
     * materials, so the bases of all their lines shrink by the same ratio, and the helper earns
     * their own rate on their share. On an invoice of 60 with a helper at 20, the owner is on 40
     * and the helper on 20 — and the share is taken off even if the helper's rate is zero (client
     * decision). Shares never exceed that base. Without helpers not a single figure changes.
     *
     * A line with `deduct_materials` off keeps its whole net as the base — the product pays
     * commission on the full sale.
     *
     * Fixed commission (commission_fixed per unit): amount × quantity, with no materials deduction
     * and no effect from the invoice net, and it shrinks by the helpers' shares like the rest.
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
            $materials = ($line['deduct_materials'] ?? true) ? min((float) $line['materials_total'], $lineNet) : 0.0;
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

        // A zero base holds no shares (refused above), so the fixed amount does not shrink.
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
     * The submitted helpers with their identities and rates resolved: an active branch employee
     * other than the invoice owner, on one of the branch's services — even one not on the invoice.
     * The rate is the helper's own on that service (user_services), or zero without one: their help
     * is recorded with no commission, just like the employee themselves.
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
            // Task 258: intval through map takes the key as its base — with FormData the second one
            // becomes 0.
            ->pluck('agents')->collapse()->pluck('agent_id')->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return new Collection;
        }

        return Agent::query()
            ->forBranch($branchId)
            // Terms come along: lineAgentCommission() reads deduct_materials off them for every
            // line (Task 69).
            ->withBranchTerms($branchId)
            ->where('is_active', true)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');
    }

    /**
     * Task 170 — the deliveries, each with its driver, address, zone and value. One with neither
     * provider nor zone is dropped: there is no delivery in it.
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
     * Task 93 — resolves one delivery and settles its value.
     *
     * **The zone is the source of the price, not the UI.** A value sent by the client is accepted
     * only from someone allowed to override it — super admin, branch manager or accountant —
     * otherwise the zone price is taken as is. An employee typing a lower fee takes nothing off the
     * customer's price.
     *
     * The decision is read from the **acting user**, not the invoice owner, like
     * `actorMayEditMaterials()` and `actorBoundByPriceCap()`: an accountant editing an employee's
     * invoice does not inherit the employee's restriction, and an employee editing their own does
     * not inherit the accountant's freedom.
     *
     * Free delivery is allowed: a zero value with the provider still recorded, so a driver does not
     * require a positive fee.
     *
     * @param  array<string, mixed>  $data
     * @return array{id: ?int, fee: float, provider_id: ?int, zone_id: ?int, distance_km: ?float, customer_address_id: ?int, address: ?string, save_address: bool, address_label: ?string, location_url: ?string}|null
     */
    public function resolveShipment(array $data, string $key, int $branchId, ?int $customerId): ?array
    {
        $providerId = (int) ($data['provider_id'] ?? 0) ?: null;
        $zoneId = (int) ($data['zone_id'] ?? 0) ?: null;
        $addressId = (int) ($data['customer_address_id'] ?? 0) ?: null;

        // No provider and no zone = no delivery here.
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
            // A reviewer types whatever they see fit; if they type nothing, the zone price.
            $fee = $submitted ?? ($zone !== null ? (float) $zone->price : 0.0);
        } else {
            // The employee: the zone price only. Without a zone there is no fee — they do not make
            // up a number.
            $fee = $zone !== null ? (float) $zone->price : 0.0;
        }

        // The address is a text snapshot: read from the address book if picked from it, otherwise
        // what was typed in the POS — a walk-in customer without a card passes through here with no
        // row in the book.
        $address = $this->normalizeNotes($data['address'] ?? null);

        if ($addressId !== null) {
            $saved = CustomerAddress::query()
                // Without a customer there is no address book, so any address id here belongs to
                // another customer.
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
            // Consumed on save (SyncsServiceInvoiceShipments), not in the calculation.
            'save_address' => (bool) ($data['save_address'] ?? false),
            'address_label' => $data['address_label'] ?? null,
            'location_url' => $data['location_url'] ?? null,
        ];
    }

    /**
     * Who may change the delivery value manually? The client settled it: super admin, branch
     * manager and accountant — "management" — not the employee. The restriction is in the
     * calculation itself rather than the screen, so a direct request cannot bypass it.
     */
    private function actorMayEditShippingFee(): bool
    {
        return ! (auth()->user()?->roleName?->isEmployee() ?? false);
    }

    /**
     * Whether the acting user may price a line's materials. Employees may not (Task 54): the amount
     * comes off their own commission base, so letting them type it would let them pay themselves
     * more. Everyone else who reaches the service POS — branch admin, super admin — writes it
     * freely, and the accountant sets the default on the service itself.
     *
     * The check reads the *actor*, deliberately not the User the calculator was handed: the edit
     * path passes the invoice's owning employee. With no authenticated actor (console, seeders) the
     * payload is trusted as before.
     */
    private function actorMayEditMaterials(): bool
    {
        return ! (auth()->user()?->roleName?->isEmployee() ?? false);
    }

    /**
     * Is the acting user bound by the selling price cap? Only the employee is — the same user
     * barred from editing materials.
     */
    private function actorBoundByPriceCap(): bool
    {
        return auth()->user()?->roleName?->isEmployee() ?? false;
    }

    /**
     * Prevents selling above the service's cap. The cap is optional: a service without one (null)
     * has an open price as always, and so does a cap of zero or less — "zero" is not read as an
     * order to give it away.
     *
     * The cap measures the typed price itself, not the line total: the unit price for a per-piece
     * service and the meter price for a square-meter one — both are unit_price now that a meter
     * line's price is per meter rather than per piece. However large the dimensions, the line does
     * not exceed its cap, because the cap is on the meter, not the sum. The comparison uses two
     * decimals — the precision of the stored column — so a price equal to the cap is not refused
     * over a floating-point difference.
     */
    private function assertPriceWithinCap(BranchService $branchService, float $unitPrice, ?array $tier = null): void
    {
        // Task 241: the tier's "maximum price" if set, otherwise the service cap.
        $cap = $tier['max_price'] ?? ($branchService->max_selling_price !== null ? (float) $branchService->max_selling_price : null);

        if ($cap === null || $cap <= 0) {
            return;
        }

        if (round($unitPrice, 2) <= round($cap, 2)) {
            return;
        }

        $name = $branchService->serviceTemplate?->name;
        // Task 80: the limit measures the unit price for every dimensional pricing — square and
        // linear.
        $isMeasured = $branchService->pricing_type?->isMeasured() === true;

        throw ValidationException::withMessages([
            'lines' => ($isMeasured ? "سعر المتر على \"{$name}\"" : "سعر \"{$name}\"")
                .' يتجاوز الحد الأعلى المسموح ('.number_format($cap, 2).' ر.س'.($isMeasured ? ' للمتر' : '').').',
        ]);
    }

    /**
     * Prevents selling below the line's floor (Task 65). The floor is the **higher** of two bounds:
     *
     * - `min_selling_price` — a number the branch manager sets on the service (Task 64).
     * - **the line's materials cost** — "it cannot be priced below the material cost" in the
     *   client's words. Since Task 63 it is per the same unit the price measures (per meter for a
     *   meter service, per piece for a per-piece one), so both sides match without dividing by
     *   area.
     *
     * Any empty or zero bound drops out of the comparison, just as a zero cap reads as "open".
     *
     * **What is measured is what is received, not what is typed**, which deliberately differs from
     * the cap and must not be unified: the cap protects the **customer** from a high price, so it
     * measures the typed price before the discount; the floor protects the **center** from a loss,
     * so it measures what actually enters the drawer — after the line discount, or a price above
     * cost would pass and then be brought below it by a 50% discount.
     *
     * **The whole comparison includes VAT**, because the number the cashier types has included it
     * since Task 37 and must not be compared with one in another language. Each bound has its own
     * nature:
     *
     * - `min_selling_price` is a **price** set by the manager, and prices in this system include
     *   VAT, so it is compared as is with no division or multiplication.
     * - **The material cost** is a net **cost** (and stays net everywhere else — its deduction from
     *   the commission base has not changed), so it is raised by VAT here only, to be measured in
     *   the language of prices: a material at 20 means "type 23.00 or more", a number the employee
     *   sees in the message and knows what to type instead of guessing.
     *
     * The arithmetic on the materials side is the same as before the change (price ÷ 1.15 against
     * cost = price against cost × 1.15); what changed is only the language of display and how
     * `min_selling_price` is read.
     */
    public function assertPriceAboveFloor(
        BranchService $branchService,
        float $unitPrice,
        float $discountPct,
        float $materialsCost,
        float $vatPct,
        ?array $tier = null,
    ): void {
        // Task 241: the tier's "minimum price" if set, otherwise the service floor.
        $configured = (float) ($tier['min_price'] ?? $branchService->min_selling_price ?? 0);
        // The net cost is raised by VAT to be measured in the language of the typed price.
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
        // Name the bound that was hit, or the employee would look for a number they cannot see on
        // any screen. The materials side also mentions its net origin, or they would look for the
        // 23 on a screen where 20 was entered.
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
     * Resolve a line's materials cost. The POS toggle decides whether the line carries materials at
     * all and is independent of the service definition: it is merely prefilled from it, so a
     * service with no materials can still be charged an exceptional one and a service that normally
     * has them can be cleared. The submitted amount wins whenever the toggle is on; the service
     * default only fills in when the POS sent nothing.
     *
     * For an employee ($mayEdit false) both halves are read off the service definition instead —
     * the toggle too, since switching materials off raises the commission just as surely as zeroing
     * the amount.
     *
     * Task 63: the unit `materials_cost` measures follows the service's pricing, so it is
     * multiplied by the **billed units** ($units), not the piece count: a square-meter service has
     * its material cost per meter — a 100×70 cm sticker with a 10 SAR material is charged 7, not 10
     * — and a per-piece service has it per piece, as before. That is what the stock deduction has
     * done since Task 50 (`ServiceInvoiceLine::billableQty()`), so the accounting figure and the
     * physical one now measure the same thing.
     *
     * @param  array<string, mixed>  $line
     * @param  float  $units  The line's billed units — pieces or square meters
     * @return array{0: float, 1: float} per-unit cost, line total
     */
    private function lineMaterials(array $line, BranchService $branchService, float $units, bool $mayEdit): array
    {
        if (! $mayEdit) {
            // A service without materials stays fully closed: an employee does not switch materials
            // on for a service not defined with them (Task 54, not widened by Task 77).
            if (! $branchService->has_materials) {
                return [0.0, 0.0];
            }

            // Task 77: zero in the service definition means "set at the sale" — a controlled gap in
            // Task 54's restriction, and the only case where the employee's submission is read.
            // Otherwise the figure stays the service definition's and what was sent is ignored
            // outright.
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
     * Task 77: a service that "has materials" with a zero cost means the cost is set per invoice,
     * so the employee types it on the line. The condition is read from one place: calculation,
     * validation and UI all ask the same question.
     */
    public static function materialsCostIsOpen(BranchService $branchService): bool
    {
        return (bool) $branchService->has_materials && (float) $branchService->materials_cost === 0.0;
    }

    /**
     * Resolve a line's commission-owner terms and compute the amount. The value is whatever the
     * cashier submitted (prefill is a client-side convenience); the amount is always derived here:
     * percentage of the line subtotal net of VAT (post line-discount, never scaled by the
     * invoice-level cascade), a fixed SAR amount per piece, or a per-sqm rate over the line's total
     * area.
     *
     * Only the percentage case divides out VAT — a fixed or per-sqm rate is an agreed SAR figure
     * with no tax inside it to strip.
     *
     * Task 69: and only the percentage case can have the line's materials cost taken off its base
     * first, when this branch's terms with the owner say so — mirroring what Task 7 already does to
     * the employee's own base. A fixed or per-sqm rate is an agreed amount, not a share of a base,
     * so there is nothing to deduct from.
     *
     * @param  array<string, mixed>  $entry  A commission owner row of the line: agent_id, commission_type, commission_value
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

        // Task 153: management's setting replaces what the employee sent; no setting = what they
        // sent.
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

        // Task 80: the per-unit commission applies to every dimensional pricing — square and linear
        // alike — so a linear service is not left without a meter commission. A per-piece service
        // measures nothing.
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
            // The multiplier is the same units derived above: square meters for square, linear
            // meters for linear, both with the quantity inside them.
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
     * The delivery date as it arrived from the UI ("YYYY-MM-DD HH:MM") into a minute-precision date
     * (seconds zeroed), or null for an empty box. The format was validated in the Request.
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

            // The request only checks that the customer exists; the branch is settled here. The
            // invoice's current customer is accepted as is, so an old invoice is not locked out of
            // editing.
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
