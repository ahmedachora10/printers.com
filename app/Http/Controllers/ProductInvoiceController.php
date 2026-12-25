<?php

namespace App\Http\Controllers;

use App\Actions\Agent\ListBranchAgentsAction;
use App\Actions\Loyalty\ResolveAvailablePointsAction;
use App\Actions\Product\ResolveReservedStockAction;
use App\Actions\ProductInvoice\CreateProductInvoiceAction;
use App\Actions\ProductInvoice\UpdateProductInvoiceAction;
use App\Enums\InvoiceStatusEnum;
use App\Enums\InvoiceTypeEnum;
use App\Http\Requests\ProductInvoice\StoreProductInvoiceRequest;
use App\Http\Requests\ProductInvoice\UpdateProductInvoiceRequest;
use App\Models\Branch;
use App\Models\Coupon;
use App\Models\LoyaltyConfig;
use App\Models\Product;
use App\Models\ProductInvoice;
use App\Models\Quotation;
use App\Notifications\DueInvoiceNotification;
use App\Support\BranchNotifiables;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Inertia\Response;

class ProductInvoiceController extends Controller
{
    public function create(ListBranchAgentsAction $listBranchAgents): Response
    {
        Gate::authorize('create', ProductInvoice::class);

        return Inertia::render('pos/product/index', $this->posFormData(Auth::user()->branchId, $listBranchAgents));
    }

    /**
     * The POS screen itself, opened on an existing invoice. Built from the **invoice's** branch
     * rather than the editor's (a super admin has none), with the invoice's own quantities added to
     * the stock available to it.
     */
    public function edit(ProductInvoice $invoice, ListBranchAgentsAction $listBranchAgents, ResolveAvailablePointsAction $availablePoints): Response
    {
        Gate::authorize('update', $invoice);

        $invoice->load(['lines', 'customer']);

        $branchId = (int) $invoice->branch_id;
        $heldQty = $invoice->lines->whereNotNull('product_id')->groupBy('product_id')
            ->map(fn ($lines) => round((float) $lines->sum('qty'), 2))
            ->all();

        $form = $this->posFormData($branchId, $listBranchAgents, $heldQty, (int) $invoice->user_id);

        return Inertia::render('pos/product/index', [
            ...$form,
            // The VAT recorded on the invoice, not the branch's current rate.
            'vatPct' => (float) $invoice->vat_pct,
            'invoice' => $this->formInvoice($invoice, $form, $heldQty, $availablePoints),
        ]);
    }

    /**
     * Quotations on the POS screen itself: creating a new one, editing it, or converting it to an
     * invoice (`?convert=1`) that is saved through the ordinary invoice route.
     */
    public function quotation(Request $request, ListBranchAgentsAction $listBranchAgents, ResolveAvailablePointsAction $availablePoints, ?Quotation $quotation = null): Response
    {
        if (! $quotation) {
            Gate::authorize('create', [Quotation::class, InvoiceTypeEnum::PRODUCT]);

            return Inertia::render('pos/product/index', [
                ...$this->posFormData(Auth::user()->branchId, $listBranchAgents),
                'quotation' => ['id' => null, 'number' => null, 'mode' => 'edit'],
            ]);
        }

        abort_unless($quotation->type === InvoiceTypeEnum::PRODUCT, 404);
        $convert = $request->boolean('convert');
        Gate::authorize($convert ? 'convert' : 'update', $quotation);

        $invoice = $quotation->load('customer')->toInvoice();
        // Converting makes an invoice in the branch of whoever converts it; editing stays in the
        // quotation's branch.
        $form = $this->posFormData($convert ? Auth::user()->branchId : $quotation->branch_id, $listBranchAgents);

        return Inertia::render('pos/product/index', [
            ...$form,
            'invoice' => [...$this->formInvoice($invoice, $form, [], $availablePoints), 'id' => null],
            'quotation' => ['id' => $quotation->id, 'number' => $quotation->quotation_number, 'mode' => $convert ? 'convert' : 'edit'],
        ]);
    }

    /**
     * The invoice as the POS screen is seeded with it — from a saved invoice or a quotation.
     *
     * @param  array<string, mixed>  $form
     * @param  array<int, float>  $heldQty
     * @return array<string, mixed>
     */
    private function formInvoice(ProductInvoice $invoice, array $form, array $heldQty, ResolveAvailablePointsAction $availablePoints): array
    {
        $stock = $form['products']->pluck('currentStock', 'id');
        $loyalty = LoyaltyConfig::forBranch((int) $invoice->branch_id);
        $coupon = $invoice->coupon_id ? Coupon::find($invoice->coupon_id) : null;

        return [
            'id' => $invoice->id,
            'invoiceNumber' => $invoice->invoice_number,
            // The invoice's own reservation is not subtracted from its customer's balance, and what
            // was actually deducted on it is added back: an edit returns it before deducting again.
            'customer' => $invoice->customer?->toPosArray(
                (int) $invoice->branch_id,
                $loyalty,
                (bool) $loyalty->is_active,
                $availablePoints->reserved((int) $invoice->customer_id, (int) $invoice->branch_id, $invoice)
                    - ($invoice->points_redeemed_at !== null ? (int) $invoice->points_redeemed : 0),
            ),
            'agentId' => $invoice->agent_id,
            'coupon' => $coupon ? [
                'code' => $coupon->code,
                'type' => $coupon->discount_type->value,
                'value' => (float) $coupon->discount_value,
            ] : null,
            'pointsRedeemed' => (int) $invoice->points_redeemed,
            'manualDiscount' => (float) $invoice->manual_discount,
            'paymentMethodId' => $invoice->payment_method_id,
            'hasReceipt' => $invoice->hasReceipt(),
            'notes' => $invoice->notes,
            'internalNotes' => $invoice->internal_notes,
            'lines' => $invoice->lines->map(fn ($line, $i) => [
                'key' => 'l-'.($line->id ?? "q{$i}"),
                'productId' => $line->product_id,
                'name' => $line->product_name,
                'sku' => $line->sku ?? '',
                'unitPrice' => (float) $line->unit_price,
                'qty' => (float) $line->qty,
                'discountPct' => (float) $line->discount_pct,
                'maxStock' => $line->product_id ? ($stock[$line->product_id] ?? $heldQty[$line->product_id] ?? null) : null,
                'unitName' => null,
                'isManual' => false,
                // A line with two dimensions is square, and with a length alone linear — as typed
                // at the sale.
                'pricingType' => $line->width_cm === null ? 'unit' : ($line->height_cm === null ? 'linear' : 'sqm'),
                'widthCm' => $line->width_cm !== null ? (float) $line->width_cm : null,
                'heightCm' => $line->height_cm !== null ? (float) $line->height_cm : null,
                'pieces' => (int) ($line->pieces ?? 1),
            ])->values(),
        ];
    }

    public function store(StoreProductInvoiceRequest $request, CreateProductInvoiceAction $action): RedirectResponse
    {
        Gate::authorize('create', ProductInvoice::class);

        if ($quotationId = $request->validated('quotation_id')) {
            Gate::authorize('convert', Quotation::findOrFail($quotationId));
        }

        $invoice = $action->handle($request->validated(), $request->file('receipts', []));

        if ($invoice->status === InvoiceStatusEnum::DUE) {
            Notification::send(
                BranchNotifiables::forBranch($invoice->branch_id, ['branch-admin', 'accountant']),
                new DueInvoiceNotification($invoice->invoice_number, $invoice->id, InvoiceTypeEnum::PRODUCT, (float) $invoice->total_amount),
            );
        }

        if ($request->boolean('print')) {
            return to_route('pos.product.print', $invoice)
                ->with('success', "تم حفظ الفاتورة {$invoice->invoice_number} بنجاح");
        }

        if ($quotationId) {
            return to_route('invoices.show', ['type' => InvoiceTypeEnum::PRODUCT->value, 'id' => $invoice->id])
                ->with('success', "تم تحويل عرض السعر إلى الفاتورة {$invoice->invoice_number}");
        }

        return to_route('pos.product.create')
            ->with('success', "تم حفظ الفاتورة {$invoice->invoice_number} بنجاح");
    }

    public function update(UpdateProductInvoiceRequest $request, ProductInvoice $invoice, UpdateProductInvoiceAction $action): RedirectResponse
    {
        Gate::authorize('update', $invoice);

        $action->handle($invoice, $request->validated(), $request->user(), $request->file('receipts', []));

        $redirect = $request->boolean('print')
            ? to_route('pos.product.print', $invoice)
            : to_route('invoices.show', ['type' => InvoiceTypeEnum::PRODUCT->value, 'id' => $invoice->id]);

        return $redirect->with('success', "تم تحديث الفاتورة {$invoice->invoice_number} بنجاح");
    }

    public function print(ProductInvoice $invoice): Response
    {
        Gate::authorize('view', $invoice);

        $invoice->load(['lines', 'user:id,name', 'customer:id,full_name,phone,tax_number', 'paymentMethod:id,name', 'branch:id,name,phone,address,tax_number']);

        return Inertia::render('pos/product/print', $this->printProps($invoice));
    }

    /** The quotation sheet — the same sheet, titled as a quotation and without a tax number. */
    public function quotationPrint(Quotation $quotation, Request $request): Response
    {
        abort_unless($quotation->type === InvoiceTypeEnum::PRODUCT, 404);
        Gate::authorize('print', $quotation);

        $props = $this->printProps($quotation->load('customer', 'user:id,name', 'branch')->toInvoice());

        return Inertia::render('invoices/print', $quotation->printPage($props['invoice'], $request->input('format')));
    }

    /**
     * @return array{invoice: array<string, mixed>, branch: array<string, mixed>}
     */
    private function printProps(ProductInvoice $invoice): array
    {
        // Before approval the sheet is not a tax invoice — so it does not carry the branch's tax
        // number.
        $isQuotation = $invoice->status !== InvoiceStatusEnum::PAID;

        return [
            'invoice' => [
                'invoiceNumber' => $invoice->invoice_number,
                'createdAt' => $invoice->created_at?->toIso8601String(),
                'status' => $invoice->status->value,
                'statusLabel' => $invoice->status->label(),
                'subtotal' => (float) $invoice->subtotal,
                'tierDiscountAmount' => (float) $invoice->tier_discount_amount,
                'couponDiscount' => (float) $invoice->coupon_discount,
                'agentDiscount' => (float) $invoice->agent_discount,
                'pointsDiscount' => (float) $invoice->points_discount,
                'manualDiscount' => (float) $invoice->manual_discount,
                'vatPct' => (float) $invoice->vat_pct,
                'vatAmount' => (float) $invoice->vat_amount,
                'totalAmount' => (float) $invoice->total_amount,
                // The employee owning the invoice — whoever created it, not whoever prints it.
                'userName' => $invoice->user?->name,
                'customerName' => $invoice->customer?->full_name,
                'customerPhone' => $invoice->customer?->phone,
                'customerTaxNumber' => $invoice->customer?->tax_number,
                'paymentMethod' => $invoice->paymentMethod?->name,
                'notes' => $invoice->notes,
                'lines' => $invoice->lines->map(fn ($line) => [
                    'name' => $line->product_name,
                    'sku' => $line->sku,
                    'qty' => $line->qty,
                    'unitPrice' => (float) $line->unit_price,
                    'discountPct' => (float) $line->discount_pct,
                    'subtotal' => (float) $line->subtotal,
                ])->values(),
            ],
            'branch' => $isQuotation
                ? [...Branch::printIdentity($invoice->branch), 'taxNumber' => null]
                : Branch::printIdentity($invoice->branch),
        ];
    }

    /**
     * What the POS screen needs from a branch. `$heldQty` is the edited invoice's quantity per
     * product, added to the stock available to it.
     *
     * @param  array<int, float>  $heldQty
     * @return array<string, mixed>
     */
    private function posFormData(?int $branchId, ListBranchAgentsAction $listBranchAgents, array $heldQty = [], ?int $ownerId = null): array
    {
        $branch = Branch::find($branchId);

        $products = Product::query()
            // Task 291: the card's picture on the invoice line.
            ->with(['unit:id,name', 'master:id', 'master.media'])
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'product_master_id', 'name', 'sku', 'barcode', 'selling_price', 'price_tiers', 'current_stock', 'unit_id', 'pricing_type']);

        // Task 276: what the branch's unpaid service invoices reserve — an alert, not a block
        // (answers 17/12).
        $reserved = app(ResolveReservedStockAction::class)->handle($products->modelKeys());

        $products = $products
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'barcode' => $product->barcode,
                'imageUrl' => $product->master?->getFirstMediaUrl('images') ?: null,
                'sellingPrice' => (float) $product->selling_price,
                // Task 241: price tiers by quantity.
                'priceTiers' => $product->price_tiers ?? [],
                'currentStock' => round((float) $product->current_stock + ($heldQty[$product->id] ?? 0), 2),
                'reservedStock' => $reserved->get($product->id, 0.0),
                'unitName' => $product->unit?->name,
                // A square- or linear-meter product: the price above is per meter, and the cashier
                // enters the dimensions.
                'pricingType' => $product->pricing_type->value,
            ]);

        $loyalty = $branchId ? LoyaltyConfig::forBranch($branchId) : null;

        $paymentMethods = $branch
            ? $branch->enabledPaymentMethods()->map(fn ($method) => [
                'id' => $method->id,
                'name' => $method->name,
                'requiresAttachment' => (bool) $method->requires_attachment,
            ])->values()
            : collect();

        return [
            'products' => $products,
            'agents' => $listBranchAgents->handle($branchId, $ownerId ?? Auth::id()),
            'paymentMethods' => $paymentMethods,
            'vatPct' => (float) ($branch->vat_rate_override ?? 15),
            'loyalty' => [
                'active' => (bool) ($loyalty?->is_active),
                'redemptionRate' => (float) ($loyalty?->redemption_rate ?? 0),
                'minRedemptionPoints' => (int) ($loyalty?->min_redemption_points ?? 0),
            ],
        ];
    }
}
