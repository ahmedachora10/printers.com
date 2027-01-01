<?php

namespace App\Http\Controllers;

use App\Actions\Agent\ListBranchAgentsAction;
use App\Actions\Customer\UpdateCustomerAction;
use App\Actions\InvoiceReturnRequest\CreateInvoiceReturnRequestAction;
use App\Actions\Loyalty\ResolveAvailablePointsAction;
use App\Actions\Product\ResolveReservedStockAction;
use App\Actions\ServiceInvoice\AttachServiceInvoiceCustomerAction;
use App\Actions\ServiceInvoice\CalculateServiceInvoiceAction;
use App\Actions\ServiceInvoice\CancelServiceInvoiceAction;
use App\Actions\ServiceInvoice\CreateServiceInvoiceAction;
use App\Actions\ServiceInvoice\MarkServiceInvoiceDeliveredAction;
use App\Actions\ServiceInvoice\MarkServiceInvoicePaidAction;
use App\Actions\ServiceInvoice\ReturnServiceInvoiceAction;
use App\Actions\ServiceInvoice\UpdateServiceInvoiceAction;
use App\Enums\InvoiceStatusEnum;
use App\Enums\InvoiceTypeEnum;
use App\Enums\Roles;
use App\Enums\ServicePricingTypeEnum;
use App\Http\Requests\ServiceInvoice\CancelServiceInvoiceRequest;
use App\Http\Requests\ServiceInvoice\ReturnServiceInvoiceRequest;
use App\Http\Requests\ServiceInvoice\StoreServiceInvoiceRequest;
use App\Http\Requests\ServiceInvoice\UpdateInvoiceCustomerRequest;
use App\Http\Requests\ServiceInvoice\UpdateServiceInvoiceRequest;
use App\Models\AgentService;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\BranchServiceMaterial;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\DeliveryProvider;
use App\Models\DeliveryZone;
use App\Models\LoyaltyConfig;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\ServiceInvoice;
use App\Models\ServiceInvoiceLine;
use App\Models\ServiceInvoiceShipment;
use App\Models\User;
use App\Models\UserFavoriteService;
use App\Models\UserService;
use App\Notifications\DueInvoiceNotification;
use App\Notifications\ReturnRequestNotification;
use App\Notifications\ServiceInvoiceReviewedNotification;
use App\Support\BranchNotifiables;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ServiceInvoiceController extends Controller
{
    public function create(ListBranchAgentsAction $listBranchAgents): Response
    {
        Gate::authorize('create', ServiceInvoice::class);

        return Inertia::render('pos/service/index', $this->posFormData(Auth::user(), $listBranchAgents));
    }

    /**
     * Task 118: the "create quick invoice" screen — an amount, a service and Enter. For employees
     * only: their invoice is pending with no payment method, whereas those above them must pick
     * one, and there is no place for it here.
     *
     * The default first, then the employee's favourites alone (up to 12). Without favourites: eight
     * services from the best sellers in their branch over the last 30 days, then template order —
     * so the screen is not empty for a new employee. Services priced by the meter or with an open
     * materials cost are left out: they need what the screen does not ask for.
     */
    public function quick(): Response
    {
        Gate::authorize('create', ServiceInvoice::class);

        $user = Auth::user();
        abort_unless($user->roleName->isEmployee(), 403);

        // Why a service is excluded from the quick screen — null = it is suitable.
        $all = $this->branchServiceOptions($user->branchId, $user->id, $user->id)
            ->map(fn (array $s) => [...$s, 'disabledReason' => match (true) {
                $s['pricingType'] !== ServicePricingTypeEnum::Unit->value => 'مسعّرة بالمتر — من شاشة فاتورة الخدمة',
                $s['materialsCostIsOpen'] => 'تكلفة الخامات تُحدَّد وقت البيع — من شاشة فاتورة الخدمة',
                default => null,
            }]);
        $services = $all->whereNull('disabledReason')->keyBy('id');

        $bestSellers = ServiceInvoiceLine::query()
            ->join('service_invoices', 'service_invoices.id', '=', 'service_invoice_lines.invoice_id')
            ->where('service_invoices.branch_id', $user->branchId)
            ->where('service_invoices.created_at', '>=', now()->subDays(30))
            ->where('service_invoices.status', '!=', InvoiceStatusEnum::CANCELLED->value)
            ->groupBy('service_invoice_lines.branch_service_id')
            ->orderByRaw('COUNT(*) DESC')
            ->pluck('service_invoice_lines.branch_service_id');

        $defaultId = $user->quick_service_id && $services->has($user->quick_service_id) ? (int) $user->quick_service_id : null;

        // Whoever picked favourites sees them alone, up to 12 (F1–F12); otherwise the automatic
        // selection.
        $favorites = $services->where('isFavorite', true)->keys();
        $ids = collect([$defaultId])
            ->merge($favorites->isNotEmpty() ? $favorites : $bestSellers->merge($services->keys()))
            ->filter(fn ($id) => $services->has($id))
            ->unique()
            ->take($favorites->isNotEmpty() ? 12 : 8);

        return Inertia::render('pos/quick', [
            'services' => $ids->map(fn ($id) => [
                'id' => $id,
                'name' => $services[$id]['name'],
            ])->values(),
            // The "choose services" list: all of the branch's services — suitable ones first, the
            // rest disabled with their reason so the employee does not think they are missing.
            'eligibleServices' => $all->sortBy(fn (array $s) => $s['disabledReason'] !== null)->map(fn (array $s) => [
                'id' => $s['id'],
                'name' => $s['name'],
                'isFavorite' => $s['isFavorite'],
                'disabledReason' => $s['disabledReason'],
            ])->values(),
            'defaultServiceId' => $defaultId,
            'printInvoiceId' => session('quickPrintInvoiceId'),
        ]);
    }

    /**
     * Re-open an invoice in the POS form: a DUE one for its owning employee or a reviewer in its
     * branch correcting it — the materials cost above all, which the employee may not touch (Task
     * 70) — and an approved one for the branch admin or super admin (ServiceInvoicePolicy::update).
     * The form is seeded from the invoice.
     */
    public function edit(ServiceInvoice $invoice, ListBranchAgentsAction $listBranchAgents, ResolveAvailablePointsAction $availablePoints): Response
    {
        Gate::authorize('update', $invoice);

        $invoice->load(['lines.lineAgents', 'helpers', 'shipments', 'user:id,name', 'customer:id,full_name,phone,tax_number,customer_type', 'customer.addresses', 'customer.accounts', 'invoiceAgents:id,service_invoice_id,agent_id,discount_amount,rebate_amount,line_commission_amount']);

        return Inertia::render('pos/service/index', [
            ...$this->posFormData(Auth::user(), $listBranchAgents, $invoice),
            'invoice' => $this->formInvoice($invoice, $availablePoints),
        ]);
    }

    /**
     * Quotations on the POS screen itself: creating a new one, editing it, or converting it to an
     * invoice (`?convert=1`) — the latter opens a new invoice filled from the quotation, saved
     * through the ordinary invoice route.
     */
    public function quotation(Request $request, ListBranchAgentsAction $listBranchAgents, ResolveAvailablePointsAction $availablePoints, ?Quotation $quotation = null): Response
    {
        $user = Auth::user();

        if (! $quotation) {
            Gate::authorize('create', [Quotation::class, InvoiceTypeEnum::SERVICE]);

            return Inertia::render('pos/service/index', [
                ...$this->posFormData($user, $listBranchAgents),
                'quotation' => ['id' => null, 'number' => null, 'mode' => 'edit'],
            ]);
        }

        abort_unless($quotation->type === InvoiceTypeEnum::SERVICE, 404);
        $convert = $request->boolean('convert');
        Gate::authorize($convert ? 'convert' : 'update', $quotation);

        $invoice = $quotation->load('customer.addresses', 'user:id,name', 'branch')->toInvoice();

        return Inertia::render('pos/service/index', [
            // Converting makes a new invoice in the name of whoever converts it; editing keeps the
            // quotation's owner.
            ...$this->posFormData($user, $listBranchAgents, $convert ? null : $invoice),
            'invoice' => [...$this->formInvoice($invoice, $availablePoints), 'id' => null],
            'quotation' => ['id' => $quotation->id, 'number' => $quotation->quotation_number, 'mode' => $convert ? 'convert' : 'edit'],
        ]);
    }

    /**
     * The invoice as the POS screen is seeded with it — from a saved invoice or a quotation
     * (`Quotation::toInvoice()`).
     *
     * @return array<string, mixed>
     */
    private function formInvoice(ServiceInvoice $invoice, ResolveAvailablePointsAction $availablePoints): array
    {
        $user = Auth::user();
        $branchId = (int) $invoice->branch_id;

        $loyalty = LoyaltyConfig::forBranch($branchId);
        $loyaltyActive = (bool) $loyalty->is_active;

        // Commissions are read for the **invoice's employee**, not whoever edits it: a reviewer has
        // no user_services rows at all, so reading with theirs would show every rate as zero on
        // screen while the server computes the employee's real commission on save.
        $servicesById = $this->branchServiceOptions($branchId, (int) $invoice->user_id, $user->id)->keyBy('id');

        $coupon = $invoice->coupon_id ? Coupon::find($invoice->coupon_id) : null;

        return [
            'id' => $invoice->id,
            'invoiceNumber' => $invoice->invoice_number,
            // The invoice owner — shown by the banner when someone else opens it (Task 70).
            'employeeName' => $invoice->user?->name,
            'isOwn' => $user->id === (int) $invoice->user_id,
            'statusLabel' => $invoice->status->label(),
            // This invoice's own reservation is not subtracted from its customer's balance here:
            // its points are its own, so resubmitting the same number is not refused and the
            // balance does not look reduced twice.
            'customer' => $invoice->customer?->toPosArray(
                (int) $invoice->branch_id,
                $loyalty,
                $loyaltyActive,
                $invoice->customer_id !== null ? $availablePoints->reserved((int) $invoice->customer_id, (int) $invoice->branch_id, $invoice) : 0,
            ),
            // A row created by a line commission alone is not an invoice agent: if it came back
            // here, its mode (discount) would be applied to the whole invoice on edit. A line's
            // agent is kept on its line.
            'agentIds' => $invoice->invoiceAgents
                ->reject(fn ($a) => (float) $a->discount_amount == 0 && (float) $a->rebate_amount == 0 && (float) $a->line_commission_amount > 0)
                ->pluck('agent_id')->values(),
            'coupon' => $coupon ? [
                'code' => $coupon->code,
                'type' => $coupon->discount_type->value,
                'value' => (float) $coupon->discount_value,
            ] : null,
            'pointsRedeemed' => (int) $invoice->points_redeemed,
            'manualDiscount' => (float) $invoice->manual_discount,
            'paymentMethodId' => $invoice->savedPaymentMethodId(),
            'hasReceipt' => $invoice->hasSavedReceipt(),
            'notes' => $invoice->notes,
            // Task 100: no internal note is returned — the edit field starts empty, and what is
            // typed in it is a new thread message rather than a replacement. "YYYY-MM-DD HH:MM" —
            // the format the date picker in the UI reads.
            'deliveryAt' => $invoice->delivery_at?->format('Y-m-d H:i'),
            // Task 93 — delivery returns to the screen as saved, so saving again drops neither
            // driver nor address. Task 170: with each delivery's id, so its settlement stays.
            'shipments' => $invoice->shipments->map(fn ($shipment) => [
                'id' => $shipment->id,
                'providerId' => $shipment->provider_id,
                'zoneId' => $shipment->zone_id,
                'fee' => (float) $shipment->fee,
                'distanceKm' => $shipment->distance_km !== null ? (float) $shipment->distance_km : null,
                'customerAddressId' => $shipment->customer_address_id,
                'address' => $shipment->address,
            ])->values(),
            'helpers' => $invoice->helpers->map(fn ($helper) => [
                'userId' => $helper->user_id,
                'branchServiceId' => $helper->branch_service_id,
                'shareType' => $helper->share_type,
                'shareValue' => (float) $helper->share_value,
            ])->values(),
            'lines' => $invoice->lines->map(function ($line) use ($servicesById, $invoice) {
                $service = $servicesById->get($line->branch_service_id);

                return [
                    'branchServiceId' => $line->branch_service_id,
                    'name' => $line->service_name,
                    'notes' => $line->notes,
                    'qty' => $line->qty,
                    // A line priced by dimensions — square or linear (Task 80) — returns to the POS
                    // at its unit price, and an old line saved at a piece price is first divided by
                    // its measure so its total does not change just by saving it again.
                    'unitPrice' => ServicePricingTypeEnum::tryFrom($service['pricingType'] ?? 'unit')?->isMeasured()
                        ? $line->unitPricePerSqm()
                        : (float) $line->unit_price,
                    'discountPct' => (float) $line->discount_pct,
                    'maxDiscountPct' => (float) ($service['maxDiscountPct'] ?? 0),
                    'maxSellingPrice' => $service['maxSellingPrice'] ?? null,
                    'minSellingPrice' => $service['minSellingPrice'] ?? null,
                    'baseCommissionPct' => (float) ($service['baseCommissionPct'] ?? $line->commission_pct),
                    'commissionFixed' => $service !== null ? ($service['commissionFixed'] ?? null) : ($line->commission_fixed !== null ? (float) $line->commission_fixed : null),
                    'pricingType' => $service['pricingType'] ?? 'unit',
                    'pricePerSqm' => (float) ($service['pricePerSqm'] ?? 0),
                    'priceTiers' => $service['priceTiers'] ?? [],
                    'agentCommissionPerSqm' => (float) ($service['agentCommissionPerSqm'] ?? 0),
                    'noteExamples' => $service['noteExamples'] ?? [],
                    // Materials come from the saved line, not the service: the snapshot is the
                    // truth on edit, since the amount was adjusted at invoicing time.
                    'hasMaterials' => (float) $line->materials_cost > 0,
                    'materialsCost' => (float) $line->materials_cost,
                    // A quotation becomes a new invoice, so it takes the product's choice of today.
                    'deductMaterials' => $invoice->exists ? $line->deduct_materials : ($service['deductMaterials'] ?? true),
                    'materialsCostIsOpen' => (bool) ($service['materialsCostIsOpen'] ?? false),
                    'widthCm' => $line->width_cm !== null ? (float) $line->width_cm : null,
                    'heightCm' => $line->height_cm !== null ? (float) $line->height_cm : null,
                    'agents' => $line->lineAgents->map(fn ($a) => [
                        'agentId' => (int) $a->agent_id,
                        'type' => $a->commission_type->value,
                        'value' => (float) $a->commission_value,
                    ]),
                ];
            })->values(),
        ];
    }

    public function store(StoreServiceInvoiceRequest $request, CreateServiceInvoiceAction $action): RedirectResponse
    {
        Gate::authorize('create', ServiceInvoice::class);

        if ($quotationId = $request->validated('quotation_id')) {
            Gate::authorize('convert', Quotation::findOrFail($quotationId));
        }

        $invoice = $action->handle($request->validated(), $request->file('receipts', []));

        if ($invoice->status === InvoiceStatusEnum::DUE) {
            Notification::send(
                BranchNotifiables::forBranch($invoice->branch_id, [Roles::BRANCH_ADMIN->value, Roles::ACCOUNTANT->value]),
                new DueInvoiceNotification($invoice->invoice_number, $invoice->id, InvoiceTypeEnum::SERVICE, (float) $invoice->total_amount),
            );
        }

        // Task 118: the quick screen is never left — it returns to itself, and receives the number
        // of what to print so it prints it in a hidden frame.
        if ($request->boolean('quick')) {
            return to_route('pos.service.quick')
                ->with('success', "تم حفظ الفاتورة {$invoice->invoice_number} بنجاح")
                ->with('quickPrintInvoiceId', $request->boolean('print') ? $invoice->id : null);
        }

        if ($request->boolean('print')) {
            return to_route('pos.service.print', $invoice)
                ->with('success', "تم حفظ الفاتورة {$invoice->invoice_number} بنجاح");
        }

        if ($quotationId) {
            return to_route('invoices.show', ['type' => InvoiceTypeEnum::SERVICE->value, 'id' => $invoice->id])
                ->with('success', "تم تحويل عرض السعر إلى الفاتورة {$invoice->invoice_number}");
        }

        return to_route('pos.service.create')
            ->with('success', "تم حفظ الفاتورة {$invoice->invoice_number} بنجاح");
    }

    /**
     * Persist an in-place edit — see edit() for who — then return to the
     * invoice viewer. Editing never moves the status (UpdateServiceInvoiceAction).
     */
    public function update(UpdateServiceInvoiceRequest $request, ServiceInvoice $invoice, UpdateServiceInvoiceAction $action): RedirectResponse
    {
        Gate::authorize('update', $invoice);

        $action->handle($invoice, $request->validated(), $request->file('receipts', []));

        return to_route('invoices.show', ['type' => InvoiceTypeEnum::SERVICE->value, 'id' => $invoice->id])
            ->with('success', "تم تحديث الفاتورة {$invoice->invoice_number} بنجاح");
    }

    /**
     * Return an employee's own invoice, before or after approval: the invoice keeps its row and
     * moves to RETURNED while its accruals are unwound and — for a settled invoice — an M14 refund
     * is booked. Only the invoice's owner may do this, never an accountant.
     */
    public function returnInvoice(
        ReturnServiceInvoiceRequest $request,
        ServiceInvoice $invoice,
        ReturnServiceInvoiceAction $action,
        CreateInvoiceReturnRequestAction $createRequest,
    ): RedirectResponse {
        Gate::authorize('returnInvoice', $invoice);

        // Task 135: an invoice with collected money is only refunded through a request approved by
        // the accountant or management; a due one with nothing collected is returned immediately,
        // as before.
        if ($action->refundableCollected($invoice) > 0) {
            $returnRequest = $createRequest->handle($invoice, Auth::user(), $request->validated('reason'));

            Notification::send(
                BranchNotifiables::forBranch($invoice->branch_id, [Roles::BRANCH_ADMIN->value, Roles::ACCOUNTANT->value]),
                new ReturnRequestNotification($returnRequest, $invoice->invoice_number),
            );

            return back(fallback: route('invoices.index'))
                ->with('success', "تم رفع طلب استرجاع الفاتورة {$invoice->invoice_number} — تحت المراجعة");
        }

        $action->handle($invoice, Auth::user(), $request->validated('reason'));

        return to_route('invoices.index')
            ->with('success', "تم استرجاع الفاتورة {$invoice->invoice_number} بنجاح");
    }

    /**
     * The "work delivered" stamp (Task 31) — the user stays where they are, since the button is
     * pressed from the invoice list as well as from the invoice page.
     */
    public function deliver(ServiceInvoice $invoice, MarkServiceInvoiceDeliveredAction $action): RedirectResponse
    {
        Gate::authorize('deliver', $invoice);

        $action->handle($invoice, Auth::user());

        return back(fallback: route('invoices.index'))
            ->with('success', "تم تسليم عمل الفاتورة {$invoice->invoice_number}");
    }

    public function markPaid(Request $request, ServiceInvoice $invoice, MarkServiceInvoicePaidAction $action): RedirectResponse
    {
        Gate::authorize('updateStatus', $invoice);

        // An invoice with a deposit is closed by recording the remaining payment, not by a blanket
        // approval — otherwise it would become "paid" with payments adding up to less than its
        // total.
        if ($invoice->status === InvoiceStatusEnum::PARTIALLY_PAID) {
            throw ValidationException::withMessages([
                'status' => 'الفاتورة مدفوعة جزئياً — سجّل دفعة بالمتبقي ('.number_format($invoice->remainingAmount(), 2).' ر.س) لإغلاقها.',
            ]);
        }

        $this->assertPaymentMethodChosen($invoice);
        $this->assertReceiptAttached($invoice);

        // A stock materials shortage stops approval once and shows what is missing; if the approver
        // acknowledges it they resubmit with this key and it passes, with the acknowledgement
        // recorded in the activity log.
        $action->handle($invoice, null, $request->boolean('confirm_materials_shortage'));

        Notification::send(
            $this->reviewNotifiables($invoice),
            new ServiceInvoiceReviewedNotification($invoice->invoice_number, $invoice->id, (float) $invoice->total_amount, InvoiceStatusEnum::PAID),
        );

        // Redirect back so approving from the invoice viewer returns to the
        // (now paid) invoice; from the review queue it falls back there too.
        return back()->with('success', "تم اعتماد دفع الفاتورة {$invoice->invoice_number}");
    }

    /**
     * Task 59 — no invoice is approved without a payment method.
     *
     * Invoices used to be approved with "—" as their method, leaving the sales report with an
     * amount attributed to neither cash, network nor transfer. The check is on the **server**
     * because disabling the button alone is bypassed by a direct request. The method must be among
     * the branch's enabled ones, or an invoice would be approved with a method the branch disabled
     * or that belongs to another branch.
     */
    private function assertPaymentMethodChosen(ServiceInvoice $invoice): void
    {
        if ($invoice->payment_method_id === null) {
            throw ValidationException::withMessages([
                'payment_method_id' => 'حدّد طريقة الدفع قبل اعتماد الفاتورة.',
            ]);
        }

        $allowed = $invoice->branch?->enabledPaymentMethods() ?? collect();

        if (! $allowed->contains('id', $invoice->payment_method_id)) {
            throw ValidationException::withMessages([
                'payment_method_id' => 'طريقة الدفع المحددة غير متاحة لهذا الفرع — اختر طريقة أخرى قبل الاعتماد.',
            ]);
        }
    }

    /**
     * A transfer invoice is not approved without proof of the transfer.
     *
     * The last safety net: the method edit form requires the receipt when it is chosen, but there
     * remain invoices created before the flag was set on the method, and requests that bypass the
     * UI. The approver attaches the receipt from the same screen, then approves.
     */
    private function assertReceiptAttached(ServiceInvoice $invoice): void
    {
        $method = $invoice->paymentMethod;

        if ($method?->requires_attachment && ! $invoice->hasReceipt()) {
            throw ValidationException::withMessages([
                'receipts' => "طريقة الدفع «{$method->name}» تستلزم إيصال التحويل — أرفقه قبل اعتماد الفاتورة.",
            ]);
        }
    }

    /**
     * Set the invoice's customer, from the accountant's review queue or from the
     * owning employee's POS edit screen. For a linked customer this corrects the
     * shared record's name/phone/tax number (affects the customer everywhere);
     * for a due invoice with no customer (walk-in), it registers/links one by phone.
     */
    public function updateCustomer(
        UpdateInvoiceCustomerRequest $request,
        ServiceInvoice $invoice,
        UpdateCustomerAction $updateAction,
        AttachServiceInvoiceCustomerAction $attachAction,
    ): RedirectResponse {
        Gate::authorize('updateCustomer', $invoice);

        $customer = $invoice->customer;

        if ($customer === null) {
            // From the invoice, not the customer records: the accountant registers the customer of
            // the invoice they are reviewing even though the customers screen is closed to them
            // (Task 40).
            Gate::authorize('createFromInvoice', Customer::class);

            $attachAction->handle($invoice, $request->validated());

            return redirect()->back(fallback: $this->customerEditFallback($invoice))
                ->with('success', "تم إضافة بيانات العميل للفاتورة {$invoice->invoice_number}");
        }

        // Reported inline rather than as a 403: the employee is editing a form,
        // and a full error page in place of a field message is no help to them.
        if (! Gate::allows('updateFromInvoice', $customer)) {
            throw ValidationException::withMessages([
                'full_name' => 'هذا العميل مرتبط بشركة أو مندوب — راجع مدير الفرع لتعديل بياناته.',
            ]);
        }

        $updateAction->handle($customer, $request->validated());

        return redirect()->back(fallback: $this->customerEditFallback($invoice))
            ->with('success', "تم تحديث بيانات العميل للفاتورة {$invoice->invoice_number}");
    }

    /** Where to land after a customer edit when the request carries no referer. */
    private function customerEditFallback(ServiceInvoice $invoice): string
    {
        return route('invoices.show', ['type' => 'service', 'id' => $invoice->id]);
    }

    public function cancel(CancelServiceInvoiceRequest $request, ServiceInvoice $invoice, CancelServiceInvoiceAction $action): RedirectResponse
    {
        Gate::authorize('updateStatus', $invoice);

        $reason = $request->validated()['reason'];
        $action->handle($invoice, $reason, Auth::user());

        Notification::send(
            $this->reviewNotifiables($invoice),
            new ServiceInvoiceReviewedNotification($invoice->invoice_number, $invoice->id, (float) $invoice->total_amount, InvoiceStatusEnum::CANCELLED, $reason),
        );

        return back(fallback: route('invoices.show', ['type' => 'service', 'id' => $invoice->id]))
            ->with('success', "تم إلغاء الفاتورة {$invoice->invoice_number}");
    }

    /**
     * Who to notify of a review decision: the employee who raised the invoice,
     * the branch admin, and super admins — excluding whoever made the decision.
     *
     * @return Collection<int, User>
     */
    private function reviewNotifiables(ServiceInvoice $invoice): Collection
    {
        $recipients = collect();

        if ($invoice->user) {
            $recipients->push($invoice->user);
        }

        $recipients = $recipients
            ->concat(BranchNotifiables::forBranch($invoice->branch_id, [Roles::BRANCH_ADMIN->value]))
            ->concat(User::query()->whereHas('roles', fn ($q) => $q->where('name', Roles::SUPER_ADMIN->value))->get());

        return $recipients->unique('id')->reject(fn (User $u) => $u->id === Auth::id())->values();
    }

    /**
     * Task 93 — the "delivery statement": the sheet handed to the driver.
     *
     * It carries what they need to get there and hand over — the customer, their phone and address,
     * the order number and lines, the driver's own name, and the delivery value — and **carries
     * neither line prices nor any commission**: the driver is an outside party who does not see
     * what the center sold for.
     *
     * A separate sheet with its own button, not printed automatically with the invoice, by the
     * client's decision.
     */
    public function deliveryNote(ServiceInvoice $invoice, ServiceInvoiceShipment $shipment): Response
    {
        Gate::authorize('view', $invoice);

        // A statement without a driver is meaningless — the whole sheet is addressed to them.
        abort_if($shipment->provider_id === null, 404, 'لا يوجد سائق على هذا الطلب.');

        $invoice->load([
            'lines',
            'customer:id,full_name,phone',
            'branch:id,name,phone,address',
        ]);
        $shipment->load(['provider:id,name,phone,type', 'zone:id,name']);

        return Inertia::render('invoices/delivery-note', [
            'note' => [
                'invoiceNumber' => $invoice->invoice_number,
                'createdAt' => $invoice->created_at?->toIso8601String(),
                // The work delivery date — useful to the driver when the order is tied to an
                // appointment.
                'deliveryAt' => $invoice->delivery_at?->toIso8601String(),
                'customerName' => $invoice->customer?->full_name,
                'customerPhone' => $invoice->customer?->phone,
                // The text snapshot, not the address book: what was typed at invoicing is what gets
                // printed.
                'address' => $shipment->address,
                'zoneName' => $shipment->zone?->name,
                'distanceKm' => $shipment->distance_km !== null ? (float) $shipment->distance_km : null,
                'providerName' => $shipment->provider?->name,
                'providerPhone' => $shipment->provider?->phone,
                // The value of this delivery alone — not the fees of the invoice's other
                // deliveries.
                'shippingFee' => (float) $shipment->fee,
                // The customer note helps the driver (floor, gate…); the internal one does not go
                // out.
                'notes' => $invoice->notes,
                // The lines by name and quantity only — no price and no total.
                'lines' => $invoice->lines->map(fn ($line) => [
                    'name' => $line->service_name,
                    'notes' => $line->notes,
                    'qty' => $line->qty,
                ])->values(),
            ],
            // An internal statement, not a tax invoice: no tax number and no ZATCA code.
            'branch' => [...Branch::printIdentity($invoice->branch), 'taxNumber' => null],
        ]);
    }

    public function print(ServiceInvoice $invoice): Response
    {
        Gate::authorize('view', $invoice);

        $invoice->load([
            'lines',
            'user:id,name',
            'customer:id,full_name,phone,tax_number',
            'paymentMethod:id,name',
            'branch:id,name,phone,address,tax_number',
            'payments',
            'shipments',
        ]);

        return Inertia::render('pos/service/print', $this->printProps($invoice));
    }

    /** The quotation sheet — the same sheet, titled as a quotation and without a tax number. */
    public function quotationPrint(Quotation $quotation, Request $request): Response
    {
        abort_unless($quotation->type === InvoiceTypeEnum::SERVICE, 404);
        Gate::authorize('print', $quotation);

        $props = $this->printProps($quotation->load('customer', 'user:id,name', 'branch')->toInvoice());

        return Inertia::render('invoices/print', $quotation->printPage($props['invoice'], $request->input('format')));
    }

    /**
     * @return array{invoice: array<string, mixed>, branch: array<string, mixed>}
     */
    private function printProps(ServiceInvoice $invoice): array
    {
        // With nothing received, the sheet is not a tax invoice — so it does not carry the branch's
        // tax number. A deposit is a payment, so a partially paid one is a tax invoice.
        $isQuotation = ! $invoice->status->isTaxDocument();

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
                // Task 93: the delivery row prints separately above the total — for an order with
                // delivery (Task 109).
                'shippingFee' => $invoice->hasShipping() ? (float) $invoice->shipping_fee : null,
                // The deposit and what the customer still owes — printed below the total once a
                // payment was received.
                'hasPayments' => $invoice->payments->isNotEmpty(),
                'paidAmount' => $invoice->paidAmount(),
                'paymentRemaining' => $invoice->remainingAmount(),
                // The employee owning the invoice — whoever created it, not whoever prints it.
                'userName' => $invoice->user?->name,
                'customerName' => $invoice->customer?->full_name,
                'customerPhone' => $invoice->customer?->phone,
                'customerTaxNumber' => $invoice->customer?->tax_number,
                'paymentMethod' => $invoice->paymentMethod?->name,
                'notes' => $invoice->notes,
                'deliveryAt' => $invoice->delivery_at?->toIso8601String(),
                'lines' => $invoice->lines->map(fn ($line) => [
                    'name' => $line->service_name,
                    'notes' => $line->notes,
                    'sku' => null,
                    'qty' => $line->qty,
                    'unitPrice' => (float) $line->unit_price,
                    'unitPriceBasis' => $line->isPricedPerSqm() ? $line->unit_price_basis?->value : null,
                    'widthCm' => $line->width_cm !== null ? (float) $line->width_cm : null,
                    'heightCm' => $line->height_cm !== null ? (float) $line->height_cm : null,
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
     * The shared POS form payload (services, agents, payment methods, VAT and
     * loyalty config) — identical for create and edit.
     *
     * On the edit path the payload belongs to the **invoice**, not to whoever
     * opened it: its branch fixes the services, agents, payment methods, VAT and
     * loyalty, and its owning employee fixes the commission rates. A reviewer
     * from another role would otherwise seed the form from their own branch —
     * and a super admin, who has none, from an empty one.
     *
     * @return array<string, mixed>
     */
    private function posFormData(User $user, ListBranchAgentsAction $listBranchAgents, ?ServiceInvoice $invoice = null): array
    {
        // Shared with the Inertia layout, which already resolved this branch —
        // workBranch() hands back that same row instead of querying again.
        $branch = $invoice ? Branch::find($invoice->branch_id) : $user->workBranch();
        $branchId = $invoice ? (int) $invoice->branch_id : $user->branchId;
        $commissionUserId = $invoice ? (int) $invoice->user_id : $user->id;

        $loyalty = $branchId ? LoyaltyConfig::forBranch($branchId) : null;

        $methods = $branch ? $branch->enabledPaymentMethods() : collect();
        // Task 249: the saved method stays as a selected button even if it was disabled for the
        // branch since — the server accepts it
        // (UpdateServiceInvoiceRequest::allowedPaymentMethodIds).
        $savedMethodId = $invoice?->savedPaymentMethodId();
        if ($savedMethodId !== null && ! $methods->contains('id', $savedMethodId)) {
            $methods = $methods->push(PaymentMethod::find($savedMethodId))->filter();
        }
        $paymentMethods = $methods->map(fn ($method) => [
            'id' => $method->id,
            'name' => $method->name,
            'requiresAttachment' => (bool) $method->requires_attachment,
        ])->values();

        return [
            // Commissions follow the invoice's employee, favourites whoever opens the screen: a
            // personal preference of whoever is selling now, not of the invoice owner (Task 76).
            'services' => $this->branchServiceOptions($branchId, $commissionUserId, $user->id),
            'agents' => $listBranchAgents->handle($branchId, $commissionUserId),
            'paymentMethods' => $paymentMethods,
            'vatPct' => (float) ($branch->vat_rate_override ?? 15),
            'loyalty' => [
                'active' => (bool) ($loyalty?->is_active),
                'redemptionRate' => (float) ($loyalty?->redemption_rate ?? 0),
                'minRedemptionPoints' => (int) ($loyalty?->min_redemption_points ?? 0),
            ],
            // Task 93 — delivery: two fixed queries beside the payment methods, not one per
            // service, so the screen's query count does not grow with the services.
            'shippingProviders' => DeliveryProvider::posOptions($branchId),
            'shippingZones' => DeliveryZone::posOptions($branchId),
            // Who may type the delivery value manually: management, not the employee. The UI locks
            // the field, and the server ignores what an employee sends anyway.
            'canEditShippingFee' => ! $user->roleName->isEmployee(),
            // Helpers: the branch's active employees (the "employee" role alone) except the invoice
            // owner.
            'helperOptions' => User::query()
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->whereKeyNot($commissionUserId)
                ->whereHas('roles', fn ($q) => $q->where('name', Roles::EMPLOYEE->value))
                ->orderBy('name')
                ->get(['id', 'name']),
        ];
    }

    /**
     * Active branch services shaped for the POS, each carrying the logged-in
     * employee's own commission rate (a service with no override earns 0%).
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function branchServiceOptions(?int $branchId, int $userId, ?int $favoriteUserId = null): Collection
    {
        $commissionRates = UserService::query()
            ->where('user_id', $userId)
            ->get(['branch_service_id', 'commission_override_pct', 'commission_amount'])
            ->keyBy('branch_service_id');

        // Task 76: the favourites of whoever opens the screen — one query, not one per service.
        $favorites = $favoriteUserId === null
            ? collect()
            : UserFavoriteService::query()
                ->where('user_id', $favoriteUserId)
                ->pluck('branch_service_id')
                ->flip();

        $services = BranchService::query()
            ->where('branch_services.branch_id', $branchId)
            // Task 116: the branch row is active and so is its template — disabling it by the super
            // admin hides it from every branch.
            ->sellable()
            ->with([
                'serviceTemplate:id,name,sort_order',
                // Stock materials and their availability — two fixed queries, not one per service.
                'materials.product:id,name,unit_id,pricing_type,current_stock',
                'materials.product.unit:id,name',
                'agentCommissions',
                // The category of a product sold as a service — groups its cards in the "products
                // as services" tab.
                'product:id,category_id,product_master_id,sku,barcode',
                'product.category:id,name',
                // Task 281: the product card's image on the invoice line.
                'product.master.media',
            ])
            // Task 82: the seller's order is the template order — an explicit join because the
            // order is on the templates table, not the branch services. An order the seller does
            // not see is worthless.
            ->join('service_templates', 'service_templates.id', '=', 'branch_services.service_template_id')
            ->orderBy('service_templates.sort_order')
            ->orderBy('service_templates.name')
            ->select('branch_services.*')
            ->get();

        // Task 282: the product card's quantities in other branches — quantities only, since prices
        // are for the super admin (client answers 17/12). One query for all cards.
        $otherBranchesStock = Product::query()
            ->join('branches', 'branches.id', '=', 'products.branch_id')
            ->whereNull('branches.deleted_at')
            ->whereIn('products.product_master_id', $services->pluck('product.product_master_id')->filter())
            ->where('products.branch_id', '!=', $branchId)
            ->where('products.is_active', true)
            ->orderBy('branches.name')
            ->get(['products.product_master_id', 'products.current_stock', 'branches.name as branch_name'])
            ->groupBy('product_master_id');

        // Task 276: what the branch's unpaid invoices reserve of each material — an alert, not a
        // block.
        $reserved = app(ResolveReservedStockAction::class)->handle($services->flatMap->materials->pluck('product_id'));

        return $services
            ->map(fn (BranchService $service) => [
                'id' => $service->id,
                'name' => $service->serviceTemplate?->name,
                'baseCommissionPct' => (float) ($commissionRates->get($service->id)?->commission_override_pct ?? 0),
                // A fixed amount per unit instead of the percentage (client answers — question 5).
                'commissionFixed' => ($fixed = $commissionRates->get($service->id)?->commission_amount) !== null ? (float) $fixed : null,
                'maxDiscountPct' => (float) $service->max_discount_pct,
                // The employee's two selling price limits (null = open on that side) — the POS is
                // bound by them.
                'maxSellingPrice' => $service->max_selling_price !== null ? (float) $service->max_selling_price : null,
                'minSellingPrice' => $service->min_selling_price !== null ? (float) $service->min_selling_price : null,
                'pricingType' => $service->pricing_type?->value ?? 'unit',
                'pricePerSqm' => (float) $service->price_per_sqm,
                // Task 241: price tiers by quantity.
                'priceTiers' => $service->price_tiers ?? [],
                'productId' => $service->product_id,
                // Task 288: the POS search by code.
                'sku' => $service->product?->sku,
                'barcode' => $service->product?->barcode,
                'productCategory' => $service->product?->category?->name,
                'imageUrl' => $service->product?->master?->getFirstMediaUrl('images') ?: null,
                'otherBranchesStock' => $otherBranchesStock->get($service->product?->product_master_id, collect())
                    ->map(fn (Product $p) => ['branchName' => $p->branch_name, 'stock' => (float) $p->current_stock])
                    ->all(),
                'agentCommissionPerSqm' => (float) $service->agent_commission_per_sqm,
                // Task 153: each agent's commission set for this service — filled in and locked for
                // the employee.
                'agentTerms' => $service->agentCommissions->mapWithKeys(fn (AgentService $t) => [
                    $t->agent_id => ['type' => $t->commission_type->value, 'value' => (float) $t->commission_value],
                ])->all(),
                // Ready-made detail phrases; the POS joins them into the
                // placeholder of the line's free-text detail box.
                'noteExamples' => array_values($service->note_examples ?? []),
                // A service this employee pinned to the top of their list (Task 76).
                'isFavorite' => $favorites->has($service->id),
                // The default materials cost — fills the line's field and stays editable.
                'hasMaterials' => $service->has_materials,
                'materialsCost' => (float) $service->materials_cost,
                'deductMaterials' => $service->deduct_materials,
                // Task 77: zero in the definition = "set at the sale", so the field opens for the
                // employee on this line alone.
                'materialsCostIsOpen' => CalculateServiceInvoiceAction::materialsCostIsOpen($service),
                // Stock materials that will be deducted when the invoice is approved, with each
                // one's availability at the moment the screen opens. Informative, not blocking: the
                // employee creates a due invoice, and the real deduction and check happen on the
                // server at approval.
                'materials' => $service->materials
                    ->filter(fn (BranchServiceMaterial $m) => $m->product !== null)
                    ->map(fn (BranchServiceMaterial $m) => [
                        'productId' => $m->product_id,
                        'name' => $m->product->name,
                        'unitName' => $m->product->is_sqm ? 'متر مربع' : $m->product->unit?->name,
                        'qtyPerUnit' => (float) $m->qty_per_unit,
                        'wastePct' => (float) $m->waste_pct,
                        'availableStock' => (float) $m->product->current_stock,
                        'reservedStock' => $reserved->get($m->product_id, 0.0),
                    ])
                    ->values()
                    ->all(),
            ])
            ->filter(fn ($service) => $service['name'] !== null)
            ->values();
    }
}
