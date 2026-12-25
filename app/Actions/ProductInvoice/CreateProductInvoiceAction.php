<?php

namespace App\Actions\ProductInvoice;

use App\Actions\Agent\ResolveInvoiceAgentAction;
use App\Actions\Agent\SyncAgentCommissionAction;
use App\Actions\Loyalty\ApplyLoyaltyDiscountsAction;
use App\Actions\Loyalty\EarnLoyaltyPointsAction;
use App\Actions\Loyalty\RedeemLoyaltyPointsAction;
use App\Actions\Loyalty\ResolveAvailablePointsAction;
use App\Actions\StockMovement\RecordStockMovementAction;
use App\Enums\AgentDiscountModeEnum;
use App\Enums\AgentDiscountTypeEnum;
use App\Enums\CouponDiscountTypeEnum;
use App\Enums\CustomerTypeEnum;
use App\Enums\InvoiceStatusEnum;
use App\Enums\ServicePricingTypeEnum;
use App\Enums\StockMovementTypeEnum;
use App\Models\Branch;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\LoyaltyConfig;
use App\Models\Product;
use App\Models\ProductInvoice;
use App\Models\Quotation;
use App\Support\PriceTiers;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateProductInvoiceAction
{
    public function __construct(
        private readonly RecordStockMovementAction $recordStockMovement,
        private readonly ResolveInvoiceAgentAction $resolveAgent,
        private readonly ApplyLoyaltyDiscountsAction $loyalty,
        private readonly RedeemLoyaltyPointsAction $redeemLoyaltyPoints,
        private readonly EarnLoyaltyPointsAction $earnLoyaltyPoints,
        private readonly ResolveAvailablePointsAction $availablePoints,
        private readonly SyncAgentCommissionAction $syncAgentCommission,
    ) {}

    /** @param array<string, mixed> $data */
    public function handle(array $data, array $receipts = []): ProductInvoice
    {
        $user = auth()->user();
        $branchId = $user->branchId;
        $branch = Branch::findOrFail($branchId);
        $vatPct = (float) $branch->vat_rate_override;

        return DB::transaction(function () use ($data, $user, $branchId, $vatPct, $receipts) {
            $calc = $this->calculate($data, $branchId, $vatPct);
            $status = InvoiceStatusEnum::from($data['status']);

            $invoice = ProductInvoice::create([
                'invoice_number' => $this->generateInvoiceNumber($branchId),
                'branch_id' => $branchId,
                'user_id' => $user->id,
                ...$calc['attributes'],
                'status' => $status,
                'paid_at' => $status === InvoiceStatusEnum::PAID ? now() : null,
            ]);

            $invoice->addReceipts($receipts);

            $this->writeLines($invoice, $calc['lines']);

            if (! empty($data['quotation_id'])) {
                Quotation::markConverted((int) $data['quotation_id'], $invoice);
            }

            foreach ($calc['lines'] as $line) {
                if (! $line['product']) {
                    continue;
                }

                $this->recordStockMovement->handle(
                    $line['product'],
                    StockMovementTypeEnum::SALE_OUT,
                    $line['qty'],
                    [
                        'unit_cost' => $line['product']->cost_price,
                        'reference_id' => $invoice->id,
                        'reference_type' => ProductInvoice::class,
                        'created_by' => $user->id,
                    ],
                );
            }

            if ($calc['coupon']) {
                $calc['coupon']->increment('used_count');
            }

            // Points are deducted from the customer's balance only on approval: a paid invoice has
            // its points deducted now, while a due one keeps them reserved until it is fully
            // settled. Earning comes next, and only happens on a paid invoice.
            if ($status === InvoiceStatusEnum::PAID) {
                $this->redeemLoyaltyPoints->handle($invoice);
                // Task 217: paid at the sale — the agent's full share on its date.
                $this->syncAgentCommission->handle($invoice, $invoice->paid_at);
            }

            $this->earnLoyaltyPoints->handle($invoice);

            return $invoice;
        });
    }

    /**
     * Prices a product invoice from the submitted form: lines, the discount
     * cascade and VAT. Shared by create and edit (UpdateProductInvoiceAction).
     * Call inside a transaction — it locks the products being sold.
     *
     * @param  array<string, mixed>  $data
     * @param  ?ProductInvoice  $invoice  the invoice being edited: its own points
     *                                    reservation and its coupon stay valid for it
     * @param  array<int, float>  $heldQty  product_id => qty the edited invoice already
     *                                      took out of stock, available to it again
     * @param  bool  $checkStock  false for a quotation: stock is checked when it becomes an invoice
     * @return array{attributes: array<string, mixed>, lines: list<array<string, mixed>>, coupon: ?Coupon}
     */
    public function calculate(array $data, int $branchId, float $vatPct, ?ProductInvoice $invoice = null, array $heldQty = [], bool $checkStock = true): array
    {
        $customerId = $this->resolveCustomerId($data, $branchId);

        // Lock the branch's products that are being sold to keep stock checks
        // and the sale movements consistent under concurrent sales.
        $productIds = collect((array) $data['lines'])
            ->pluck('product_id')
            ->filter()
            ->unique();

        $products = $productIds->isNotEmpty()
            ? Product::query()
                ->where('branch_id', $branchId)
                ->whereIn('id', $productIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id')
            : collect();

        $lines = [];
        $subtotal = 0.0;

        foreach ($data['lines'] as $line) {
            $unitPrice = (float) $line['unit_price'];
            $discountPct = (float) ($line['discount_pct'] ?? 0);

            // Manual line — no linked product, no stock movement, and no
            // dimensions: its quantity is whatever the cashier typed.
            if (empty($line['product_id'])) {
                $qty = round((float) $line['qty'], 2);
                $lineSubtotal = round($qty * $unitPrice * (1 - $discountPct / 100), 2);
                $subtotal += $lineSubtotal;

                $lines[] = [
                    'product' => null,
                    'product_name' => $line['name'],
                    'sku' => null,
                    'qty' => $qty,
                    'width_cm' => null,
                    'height_cm' => null,
                    'pieces' => null,
                    'unit_price' => $unitPrice,
                    'discount_pct' => $discountPct,
                    'subtotal' => $lineSubtotal,
                ];

                continue;
            }

            $product = $products->get($line['product_id']);

            if (! $product) {
                throw ValidationException::withMessages([
                    'lines' => 'أحد المنتجات غير موجود في هذا الفرع.',
                ]);
            }

            // Task 51: the quantity of a product priced by the square meter is derived here from
            // the dimensions and the piece count — not taken from what the UI sent, since both
            // price and stock rest on it. A piece product's quantity is the one submitted, as
            // before.
            [$qty, $widthCm, $heightCm, $pieces] = $this->resolveLineQuantity($line, $product);

            // Task 241: a price that was not sent takes the quantity tier — a suggestion, not a
            // constraint (the accountant is free).
            if ($unitPrice <= 0 && ($tier = PriceTiers::tierFor($product->price_tiers, $qty)) !== null) {
                $unitPrice = (float) $tier['price'];
            }

            $lineSubtotal = round($qty * $unitPrice * (1 - $discountPct / 100), 2);
            $subtotal += $lineSubtotal;

            $stockAvailable = (float) $product->current_stock + ($heldQty[$product->id] ?? 0);

            if ($checkStock && $qty > $stockAvailable) {
                $available = Quantity::format($stockAvailable);

                throw ValidationException::withMessages([
                    'lines' => "الكمية المطلوبة من \"{$product->name}\" تتجاوز المخزون المتاح ({$available}).",
                ]);
            }

            $lines[] = [
                'product' => $product,
                'product_name' => $product->name,
                'sku' => $product->sku,
                'qty' => $qty,
                'width_cm' => $widthCm,
                'height_cm' => $heightCm,
                'pieces' => $pieces,
                'unit_price' => $unitPrice,
                'discount_pct' => $discountPct,
                'subtotal' => $lineSubtotal,
            ];
        }

        $subtotal = round($subtotal, 2);

        $customer = $customerId !== null ? Customer::find($customerId) : null;
        // Points, tier and agent come from the customer's account in the invoice's branch.
        $account = $customer?->accountFor($branchId);
        $config = LoyaltyConfig::forBranch($branchId);

        [$agentId, $agentMode, $agentType, $agentRate] = $this->resolveAgent->handle(
            isset($data['agent_id']) ? (int) $data['agent_id'] : null,
            $branchId,
        );

        // Loyalty benefits (tier discount, redemption) apply only to
        // eligible customers: individual, not agent-linked, on a non-agent
        // invoice — B2B sales are settled via agent terms instead.
        $loyaltyEligible = $agentId === null
            && $customer !== null
            && $customer->customer_type === CustomerTypeEnum::Individual
            && $account?->agent_id === null;

        // Discount pipeline: subtotal → tier → coupon → agent → points → VAT.
        [$tierPct, $tierDiscount] = $this->loyalty->tierDiscount($account, $loyaltyEligible, $config, $subtotal);
        $afterTier = round($subtotal - $tierDiscount, 2);

        [$coupon, $couponDiscount] = $this->resolveCoupon($data, $branchId, $afterTier, $invoice);
        $afterCoupon = round($afterTier - $couponDiscount, 2);

        // discount mode reduces the taxable base; rebate is recorded on the
        // invoice after the total but never deducted from it. The rate is
        // read as a percentage or a flat SAR amount per the discount type.
        $agentDiscount = $agentMode === AgentDiscountModeEnum::Discount
            ? $this->agentAmount($agentType, $agentRate, $afterCoupon)
            : 0.0;
        $afterAgent = round($afterCoupon - $agentDiscount, 2);

        $requestedPoints = (int) ($data['redeem_points'] ?? 0);

        // The available balance, not the recorded one: what is reserved on this customer's
        // unapproved invoices may not be redeemed again.
        $available = $customer !== null ? $this->availablePoints->handle($customer, $branchId, $invoice) : null;

        [$pointsRedeemed, $pointsDiscount] = $this->loyalty->redemption($account, $loyaltyEligible, $config, $requestedPoints, $afterAgent, $available);

        // Prices entered in the POS include VAT: what remains after the whole discount chain is
        // exactly what the customer pays, and VAT is extracted from inside it by subtraction, not
        // multiplication. Identical to the service invoice.
        $afterPoints = round($afterAgent - $pointsDiscount, 2);

        // The extra discount (ApplyInvoiceDiscountAction) survives an edit.
        $manualDiscount = round(min((float) ($invoice?->manual_discount ?? 0), $afterPoints), 2);
        $total = round($afterPoints - $manualDiscount, 2);
        $netBeforeVat = round($total / (1 + $vatPct / 100), 2);
        $vatAmount = round($total - $netBeforeVat, 2);

        $agentRebate = $agentMode === AgentDiscountModeEnum::Rebate
            ? $this->agentAmount($agentType, $agentRate, $netBeforeVat)
            : 0.0;

        return [
            'coupon' => $coupon,
            'lines' => $lines,
            'attributes' => [
                'customer_id' => $customerId,
                'agent_id' => $agentId,
                'coupon_id' => $coupon?->id,
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'subtotal' => $subtotal,
                'tier_discount_pct' => $tierPct,
                'tier_discount_amount' => $tierDiscount,
                'coupon_discount' => $couponDiscount,
                'agent_discount' => $agentDiscount,
                'agent_rebate' => $agentRebate,
                'points_redeemed' => $pointsRedeemed,
                'points_discount' => $pointsDiscount,
                'manual_discount' => $manualDiscount,
                'vat_pct' => $vatPct,
                'vat_amount' => $vatAmount,
                'total_amount' => $total,
                // Invoice-level remark for the customer, printed under the lines.
                'notes' => $this->normalizeNotes($data['notes'] ?? null),
                // Task 95: an internal note, not printed for the customer.
                'internal_notes' => $this->normalizeNotes($data['internal_notes'] ?? null),
            ],
        ];
    }

    /** @param list<array<string, mixed>> $lines */
    public function writeLines(ProductInvoice $invoice, array $lines): void
    {
        foreach ($lines as $line) {
            $invoice->lines()->create([
                'product_id' => $line['product']?->id,
                'product_name' => $line['product_name'],
                'sku' => $line['sku'],
                'qty' => $line['qty'],
                'width_cm' => $line['width_cm'],
                'height_cm' => $line['height_cm'],
                'pieces' => $line['pieces'],
                'unit_price' => $line['unit_price'],
                'discount_pct' => $line['discount_pct'],
                'subtotal' => $line['subtotal'],
            ]);
        }
    }

    /**
     * A product line's billable quantity, plus the measurement snapshot that explains it.
     *
     * Square-meter product: dimensions and piece count are required, and quantity = (width/100) ×
     * (length/100) × pieces, in square meters. Linear-meter product: the length alone (in
     * `width_cm`, as on a linear service line) and quantity = (length/100) × pieces. In both cases
     * `selling_price` is per meter, not per piece. A piece product stays as it was: the quantity is
     * the one submitted, with no dimensions.
     *
     * @param  array<string, mixed>  $line
     * @return array{0: float, 1: ?float, 2: ?float, 3: ?int}
     */
    private function resolveLineQuantity(array $line, Product $product): array
    {
        if (! $product->pricing_type->isMeasured()) {
            return [round((float) $line['qty'], 2), null, null, null];
        }

        $linear = $product->pricing_type === ServicePricingTypeEnum::Linear;
        $widthCm = isset($line['width_cm']) && $line['width_cm'] !== '' ? (float) $line['width_cm'] : null;
        $heightCm = isset($line['height_cm']) && $line['height_cm'] !== '' ? (float) $line['height_cm'] : null;

        if ($widthCm === null || $widthCm <= 0 || (! $linear && ($heightCm === null || $heightCm <= 0))) {
            throw ValidationException::withMessages([
                'lines' => $linear
                    ? "أدخل الطول للمنتج \"{$product->name}\" المسعّر بالمتر الطولي."
                    : "أدخل العرض والطول للمنتج \"{$product->name}\" المسعّر بالمتر المربع.",
            ]);
        }

        $pieces = max(1, (int) ($line['pieces'] ?? 1));

        if ($linear) {
            return [round(($widthCm / 100) * $pieces, 2), $widthCm, null, $pieces];
        }

        return [
            round(($widthCm / 100) * ($heightCm / 100) * $pieces, 2),
            $widthCm,
            $heightCm,
            $pieces,
        ];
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
     * Trim the invoice's free-text remark, collapsing a blank field to null so
     * an untouched box never persists an empty string.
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
     * Resolve the customer for the invoice: an explicit customer, a walk-in
     * (found-or-created from name/phone), or none (cash customer).
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveCustomerId(array $data, int $branchId): ?int
    {
        if (! empty($data['customer_id'])) {
            // The request only checks that the customer exists; the branch is settled here.
            if (! Customer::query()->inBranch($branchId)->whereKey($data['customer_id'])->exists()) {
                throw ValidationException::withMessages([
                    'customer_id' => 'العميل المحدد لا يتبع فرع هذه الفاتورة.',
                ]);
            }

            return (int) $data['customer_id'];
        }

        $name = trim((string) ($data['walkin_name'] ?? ''));
        $phone = trim((string) ($data['walkin_phone'] ?? ''));

        if ($name === '' && $phone === '') {
            return null;
        }

        return Customer::resolveWalkIn($branchId, $name, $phone ?: null)->id;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: ?Coupon, 1: float}
     */
    private function resolveCoupon(array $data, int $branchId, float $base, ?ProductInvoice $invoice = null): array
    {
        $code = trim((string) ($data['coupon_code'] ?? ''));

        if ($code === '') {
            return [null, 0.0];
        }

        $coupon = Coupon::query()
            ->where('branch_id', $branchId)
            ->whereRaw('LOWER(code) = ?', [mb_strtolower($code)])
            ->first();

        // An edited invoice keeps its coupon even if it was disabled or expired after the sale.
        $isOwnCoupon = $coupon !== null && $invoice?->coupon_id === $coupon->id;

        if (! $coupon
            || (! $isOwnCoupon && ! $coupon->is_active)
            || (! $isOwnCoupon && $coupon->expires_at !== null && $coupon->expires_at->isPast())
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

    private function generateInvoiceNumber(int $branchId): string
    {
        $seq = ProductInvoice::withTrashed()
            ->where('branch_id', $branchId)
            ->lockForUpdate()
            ->count() + 1;

        return sprintf('INV-%03d-%05d', $branchId, $seq);
    }
}
