<?php

use App\Http\Controllers\AccountReconciliationController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AgentCommissionReportController;
use App\Http\Controllers\AgentController;
use App\Http\Controllers\AgentPaymentController;
use App\Http\Controllers\AgentPortalController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AppSettingController;
use App\Http\Controllers\BankAccountController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\BranchServiceController;
use App\Http\Controllers\CardTypeController;
use App\Http\Controllers\CatalogCategoryController;
use App\Http\Controllers\CatalogPriceController;
use App\Http\Controllers\CatalogSubcategoryController;
use App\Http\Controllers\CatalogueController;
use App\Http\Controllers\CityController;
use App\Http\Controllers\CommissionController;
use App\Http\Controllers\CommissionReportController;
use App\Http\Controllers\CouponController;
use App\Http\Controllers\CustomerActivityController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DailyReportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeliveryLogController;
use App\Http\Controllers\DeliveryProviderController;
use App\Http\Controllers\DeliverySettlementController;
use App\Http\Controllers\DeliveryZoneController;
use App\Http\Controllers\DeployController;
use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\DeploymentTaskController;
use App\Http\Controllers\EmployeeDeductionController;
use App\Http\Controllers\ExpenseCategoryController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\ExpenseReportController;
use App\Http\Controllers\FavoriteServiceController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\IncentiveController;
use App\Http\Controllers\IncentiveReportController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\InvoiceMessageController;
use App\Http\Controllers\InvoicePaymentController;
use App\Http\Controllers\InvoicePaymentMethodController;
use App\Http\Controllers\InvoiceReceiptController;
use App\Http\Controllers\InvoiceReturnRequestController;
use App\Http\Controllers\LoyaltyController;
use App\Http\Controllers\MaterialsReportController;
use App\Http\Controllers\MediaZipController;
use App\Http\Controllers\MyIncentiveController;
use App\Http\Controllers\NetworkDeviceController;
use App\Http\Controllers\NetworkReportController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PaymentMethodController;
use App\Http\Controllers\ProductCategoryController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductInvoiceController;
use App\Http\Controllers\ProductMasterController;
use App\Http\Controllers\ProductUnitController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\PurchaseRequestController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\RefundController;
use App\Http\Controllers\SalesReportController;
use App\Http\Controllers\ServiceInvoiceController;
use App\Http\Controllers\ServicePriceListController;
use App\Http\Controllers\ServiceTemplateController;
use App\Http\Controllers\SettlementFileController;
use App\Http\Controllers\ShipmentRequestController;
use App\Http\Controllers\ShippingController;
use App\Http\Controllers\StockMovementController;
use App\Http\Controllers\StockReconciliationController;
use App\Http\Controllers\StockTransferController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\TableColumnsController;
use App\Http\Controllers\UserAttachmentController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\EnsureDeployUiEnabled;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::match(['get', 'post'], 'deploy', DeployController::class)
    ->withoutMiddleware([ValidateCsrfToken::class])
    ->middleware('throttle:5,1')
    ->name('deploy');

// The deployment screen — deliberately outside the login gate: opened by the super admin by their
// role, or by a DEPLOY_TOKEN holder with their key even without any account (DeployAccess). It
// stays 404 for everyone unless DEPLOY_UI_ENABLED is raised.
Route::middleware(EnsureDeployUiEnabled::class)->group(function () {
    Route::get('deployment', [DeploymentController::class, 'index'])->name('deployment.index');
    Route::post('deployment/unlock', [DeploymentController::class, 'unlock'])
        ->middleware('throttle:5,1')
        ->name('deployment.unlock');
    Route::delete('deployment/unlock', [DeploymentController::class, 'lock'])->name('deployment.lock');

    // The single commands — a closed list in DeployTasks, sharing the lock with the deployment.
    Route::get('deployment/commands', [DeploymentTaskController::class, 'index'])->name('deployment.commands');
    Route::post('deployment/commands/run', [DeploymentTaskController::class, 'run'])->name('deployment.commands.run');

    // It streams its output, so it is called with fetch from the screen, not by an Inertia visit.
    Route::post('deployment/run', [DeploymentController::class, 'run'])->name('deployment.run');
});

// M19 — Public service catalogue (no auth).
Route::get('catalogue', [CatalogueController::class, 'index'])->name('catalogue.index');

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Task 275: the user's own table columns setting.
    Route::post('table-columns', TableColumnsController::class)->name('table-columns.save');

    // In-app notifications (available to every authenticated role).
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::patch('notifications/read-all', [NotificationController::class, 'markAllAsRead'])->name('notifications.read-all');
    Route::patch('notifications/{id}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::delete('notifications/{id}', [NotificationController::class, 'destroy'])->name('notifications.destroy');

    // Stop impersonating — must stay outside any role gate so the impersonated
    // (non-admin) user can return to the original admin account.
    Route::delete('impersonate/leave', [ImpersonationController::class, 'leave'])->name('impersonate.leave');

    // Read-only self-service portal for B2B agents.
    Route::middleware('role:agent')->group(function () {
        Route::get('agent-portal', [AgentPortalController::class, 'index'])->name('agent-portal.index');
    });

    Route::middleware('role:super-admin')->group(function () {
        // Measuring units are general for every branch — managed by the super admin from a dialog
        // on the products screen.
        Route::resource('product-units', ProductUnitController::class)
            ->only(['store', 'update', 'destroy'])
            ->parameters(['product-units' => 'productUnit']);

        // Task 244: adding is for the branch manager too — in the branch-admin|super-admin group
        // below.
        Route::resource('cities', CityController::class)->except('store');
        Route::patch('cities/{city}/toggle-status', [CityController::class, 'toggleStatus'])
            ->name('cities.toggle-status');

        Route::resource('branches', BranchController::class)
            ->except(['create', 'edit']);
        Route::patch('branches/{branch}/toggle-status', [BranchController::class, 'toggleStatus'])
            ->name('branches.toggle-status');

        Route::post('service-templates/reorder', [ServiceTemplateController::class, 'reorder'])
            ->name('service-templates.reorder');

        Route::post('service-templates/{serviceTemplate}/duplicate', [ServiceTemplateController::class, 'duplicate'])
            ->name('service-templates.duplicate');

        // Linking/editing/unlinking the template on several branches at once.
        Route::post('service-templates/{serviceTemplate}/branches/bulk', [BranchServiceController::class, 'bulkUpsert'])
            ->name('service-templates.branches.bulk-upsert');
        Route::delete('service-templates/{serviceTemplate}/branches/bulk', [BranchServiceController::class, 'bulkDestroy'])
            ->name('service-templates.branches.bulk-destroy');

        Route::resource('service-templates', ServiceTemplateController::class)
            ->except(['create', 'edit', 'store']);
    });

    // M20 + Task 47 — every branch builds its own catalogue. The whole module is open to the branch
    // admin, and ownership (not the route) is what confines them: the policies let them touch only
    // the rows their branch wrote, and the Form Requests pin `branch_id` to their branch so a
    // hand-rolled request cannot reach into the shared catalogue or another branch.
    Route::middleware('role:branch-admin|super-admin')->group(function () {

        // Task 244: the branch manager adds a missing city from the branch data tab
        // (CityPolicy::create).
        Route::post('cities', [CityController::class, 'store'])->name('cities.store');

        Route::resource('payment-methods', PaymentMethodController::class)
            ->parameters(['payment-methods' => 'paymentMethod'])
            ->only(['store', 'update', 'destroy']);
        Route::patch('payment-methods/{paymentMethod}/toggle-status', [PaymentMethodController::class, 'toggleStatus'])
            ->name('payment-methods.toggle-status');

        // Task 187 — the company's bank accounts per branch.
        Route::resource('bank-accounts', BankAccountController::class)
            ->parameters(['bank-accounts' => 'bankAccount'])
            ->only(['store', 'update', 'destroy']);

        // Task 146 — network devices (a branch manager for their branch); and card types — Task
        // 243: a branch manager for their branch (CardTypePolicy), with the general and shared ones
        // for the super admin.
        Route::resource('network-devices', NetworkDeviceController::class)
            ->parameters(['network-devices' => 'networkDevice'])
            ->only(['store', 'update', 'destroy']);
        Route::resource('card-types', CardTypeController::class)
            ->parameters(['card-types' => 'cardType'])
            ->only(['store', 'update', 'destroy']);

        Route::prefix('admin/catalogue')->name('admin.catalogue.')->group(function () {
            // Full-catalogue Excel export / import (categories + subcategories + prices)

            Route::controller(CatalogCategoryController::class)
                ->group(function () {
                    Route::get('export', 'export')->name('export');
                    Route::get('import/template', 'importTemplate')->name('import.template');
                    Route::post('import/preview', 'importPreview')->name('import.preview');
                    Route::post('import', 'import')->name('import');
                    Route::post('copy', 'copy')->name('copy');

                    // Categories
                    Route::get('/', 'index')->name('categories.index');
                    Route::post('categories', 'store')->name('categories.store');
                    Route::post('categories/{category}', 'update')->name('categories.update');
                    Route::delete('categories/{category}', 'destroy')->name('categories.destroy');
                    Route::patch('categories/{category}/toggle-status', 'toggleStatus')->name('categories.toggle-status');
                });

            // Subcategories (listed per category)
            Route::get('categories/{category}/subcategories', [CatalogSubcategoryController::class, 'index'])->name('subcategories.index');
            Route::post('subcategories', [CatalogSubcategoryController::class, 'store'])->name('subcategories.store');
            Route::post('subcategories/{subcategory}', [CatalogSubcategoryController::class, 'update'])->name('subcategories.update');
            Route::delete('subcategories/{subcategory}', [CatalogSubcategoryController::class, 'destroy'])->name('subcategories.destroy');
            Route::patch('subcategories/{subcategory}/toggle-status', [CatalogSubcategoryController::class, 'toggleStatus'])->name('subcategories.toggle-status');

            // Prices (listed per subcategory)
            Route::get('subcategories/{subcategory}/prices', [CatalogPriceController::class, 'index'])->name('prices.index');
            Route::get('subcategories/{subcategory}/prices/export', [CatalogPriceController::class, 'export'])->name('prices.export');
            Route::get('subcategories/{subcategory}/prices/import/template', [CatalogPriceController::class, 'importTemplate'])->name('prices.import.template');
            Route::post('subcategories/{subcategory}/prices/import/preview', [CatalogPriceController::class, 'importPreview'])->name('prices.import.preview');
            Route::post('subcategories/{subcategory}/prices/import', [CatalogPriceController::class, 'import'])->name('prices.import');
            Route::post('prices', [CatalogPriceController::class, 'store'])->name('prices.store');
            Route::put('prices/{price}', [CatalogPriceController::class, 'update'])->name('prices.update');
            Route::delete('prices/{price}', [CatalogPriceController::class, 'destroy'])->name('prices.destroy');
            Route::patch('prices/{price}/toggle-status', [CatalogPriceController::class, 'toggleStatus'])->name('prices.toggle-status');
        });
    });

    // Task 125 — the "auditor": views and does not touch. Their screens are here alone, separated
    // from their original groups, which are mixed with exporting, printing and approving — so
    // whatever was not moved to these two groups is forbidden to them by the middleware, with no
    // exception in any controller.
    Route::middleware('role:branch-admin|super-admin|accountant|employee|auditor')->group(function () {
        // Read-only in-app price list over the same catalogue tree as the
        // public M19 page — staff reference it while quoting a customer.
        Route::get('services/price-list', [ServicePriceListController::class, 'index'])
            ->name('services.price-list');

        Route::get('invoices', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('invoices/{type}/{id}', [InvoiceController::class, 'show'])
            ->whereIn('type', ['product', 'service'])->whereNumber('id')->name('invoices.show');

        // Task 254: and the employee owning the invoice opens its expenses' attachments — the
        // policy (viewAttachment) confines them.
        Route::get('expenses/{expense}/attachment/{media}', [ExpenseController::class, 'attachment'])->name('expenses.attachment');
    });

    // Employee commission report (M18): managers see their branch; employees see only their own
    // rows — scoping is enforced in the controller. Task 189: the accountant is outside it at the
    // client's request.
    Route::get('reports/commissions', [CommissionReportController::class, 'index'])
        ->middleware('role:branch-admin|super-admin|employee|auditor')
        ->name('reports.commissions');

    Route::middleware('role:branch-admin|super-admin|accountant|auditor')->group(function () {
        Route::get('refunds', [RefundController::class, 'index'])->name('refunds.index');
        // Task 135 — employees' return requests (a tab in refunds).
        Route::get('refunds/requests', [InvoiceReturnRequestController::class, 'index'])->name('refunds.requests.index');
        Route::get('refunds/{refund}/receipt', [RefundController::class, 'receipt'])->whereNumber('refund')->name('refunds.receipt');

        // Task 93 — today's deliveries statement: read-only operational follow-up. Task 127: with
        // the accountant included, and the policy (`viewDeliveries`) is the actual guard.
        Route::get('shipping/deliveries', [DeliveryLogController::class, 'index'])
            ->name('shipping.deliveries');

        // Sales report (M17) and its siblings: realized revenue over paid
        // invoices, scoped to own branch (super-admin picks freely). Exports
        // stay in the group below, out of the auditor's reach.
        Route::get('reports/sales', [SalesReportController::class, 'index'])->name('reports.sales');
        Route::get('reports/daily', [DailyReportController::class, 'index'])->name('reports.daily');
        Route::get('reports/expenses', [ExpenseReportController::class, 'index'])->name('reports.expenses');
        Route::get('reports/materials', [MaterialsReportController::class, 'index'])->name('reports.materials');
        Route::get('reports/network', [NetworkReportController::class, 'index'])->name('reports.network');

        // Advanced analytics (M25): Recharts dashboards over paid invoices and
        // loyalty activity, same audience and scoping as the sales report.
        Route::get('analytics', [AnalyticsController::class, 'index'])->name('analytics.index');
    });

    // The incentives and deductions report: the incentives screen's own audience — management — not
    // the accountant: salary figures are none of their business. The auditor may view it (Task
    // 125).
    Route::middleware('role:branch-admin|super-admin|auditor')->group(function () {
        Route::get('reports/incentives', [IncentiveReportController::class, 'index'])
            ->name('reports.incentives');
        // Task 189: agent commissions as well — the accountant is outside them at the client's
        // request.
        Route::get('reports/agent-commissions', [AgentCommissionReportController::class, 'index'])
            ->name('reports.agent-commissions');
    });

    Route::middleware('role:branch-admin|super-admin|accountant')->group(function () {
        // Task 111 — settling the driver's wage per delivery. Task 152: with the accountant
        // included, and the policy (`settle`) confines it to their branch. Task 170: per delivery,
        // not per invoice.
        Route::post('shipping/deliveries/{shipment}/settle', [DeliverySettlementController::class, 'store'])
            ->name('shipping.deliveries.settle');
        Route::delete('shipping/settlements/{expense}', [DeliverySettlementController::class, 'destroy'])
            ->name('shipping.settlements.destroy');

        Route::prefix('pos')->name('pos.')->group(function () {
            Route::get('product', [ProductInvoiceController::class, 'create'])->name('product.create');
            Route::post('product', [ProductInvoiceController::class, 'store'])->name('product.store');
            Route::get('product/{invoice}/print', [ProductInvoiceController::class, 'print'])->name('product.print');
        });

        Route::get('refunds/lookup', [RefundController::class, 'lookup'])->name('refunds.lookup');
        Route::post('refunds', [RefundController::class, 'store'])->name('refunds.store');
        // Urgent — editing or undoing a refund (RefundPolicy::revise: the super admin and the
        // branch manager).
        Route::patch('refunds/{refund}', [RefundController::class, 'update'])->whereNumber('refund')->name('refunds.update');
        Route::delete('refunds/{refund}', [RefundController::class, 'destroy'])->whereNumber('refund')->name('refunds.destroy');
        Route::post('refunds/requests/{returnRequest}/approve', [InvoiceReturnRequestController::class, 'approve'])->name('refunds.requests.approve');
        Route::post('refunds/requests/{returnRequest}/reject', [InvoiceReturnRequestController::class, 'reject'])->name('refunds.requests.reject');

        Route::get('expenses/invoice-options', [ExpenseController::class, 'invoiceOptions'])->name('expenses.invoice-options');
        Route::get('expenses/attachments', [ExpenseController::class, 'attachments'])->name('expenses.attachments');
        Route::post('expenses/approve-all', [ExpenseController::class, 'approveAll'])->name('expenses.approve-all');
        Route::post('expenses/{expense}/approve', [ExpenseController::class, 'approve'])->name('expenses.approve');
        Route::post('expenses/{expense}/unapprove', [ExpenseController::class, 'unapprove'])->name('expenses.unapprove');
        Route::post('expenses/{expense}/accept', [ExpenseController::class, 'accept'])->name('expenses.accept');
        Route::post('expenses/{expense}/reject', [ExpenseController::class, 'reject'])->name('expenses.reject');
        Route::resource('expenses', ExpenseController::class)
            ->only(['index', 'store', 'update', 'destroy']);

        // Task 121 — account reconciliation.
        Route::get('finance/reconciliation', [AccountReconciliationController::class, 'index'])->name('finance.reconciliation.index');
        Route::post('finance/reconciliation', [AccountReconciliationController::class, 'store'])->name('finance.reconciliation.store');
        Route::post('finance/reconciliation/{reconciliation}/approve', [AccountReconciliationController::class, 'approve'])->name('finance.reconciliation.approve');
        Route::post('finance/reconciliation/{reconciliation}/unapprove', [AccountReconciliationController::class, 'unapprove'])->name('finance.reconciliation.unapprove');
    });

    Route::middleware('role:branch-admin|super-admin|employee')->group(function () {
        Route::prefix('pos')->name('pos.')->group(function () {
            Route::get('service', [ServiceInvoiceController::class, 'create'])->name('service.create');
            Route::post('service', [ServiceInvoiceController::class, 'store'])->name('service.store');
            // Task 118: the quick invoice — sent to service.store itself.
            Route::get('service/quick', [ServiceInvoiceController::class, 'quick'])->name('service.quick');
            Route::post('service/quick/default/{branchService}', [FavoriteServiceController::class, 'toggleQuickDefault'])
                ->name('service.quick.default');
            Route::get('service/{invoice}/print', [ServiceInvoiceController::class, 'print'])->name('service.print');
            // Return (DUE or PAID) is the owning employee's alone — an accountant
            // cancels or refunds instead — and ServiceInvoicePolicy says so per invoice.
            Route::post('service/{invoice}/return', [ServiceInvoiceController::class, 'returnInvoice'])->name('service.return');

            // Task 76: toggling a service favorite — for the current user alone, and the branch is
            // checked in the controller, not the route.
            Route::post('service/favorites/{branchService}', [FavoriteServiceController::class, 'toggle'])
                ->name('service.favorites.toggle');
        });
    });

    // Quotations — independent of invoices, entering neither sales nor commission. Entry and
    // printing are on the POS's own two screens; the precise guard is in QuotationPolicy.
    Route::get('quotations', [QuotationController::class, 'index'])
        ->middleware('role:super-admin|branch-admin|accountant|employee|auditor')
        ->name('quotations.index');

    Route::middleware('role:super-admin|branch-admin|accountant|employee')->group(function () {
        Route::controller(QuotationController::class)->prefix('quotations')->name('quotations.')->group(function () {
            Route::post('{type}', 'store')->whereIn('type', ['service', 'product'])->name('store');
            Route::put('{quotation}', 'update')->whereNumber('quotation')->name('update');
            Route::post('{quotation}/send', 'send')->name('send');
            Route::post('{quotation}/accept', 'accept')->name('accept');
            Route::post('{quotation}/reject', 'reject')->name('reject');
        });

        Route::prefix('pos')->name('pos.')->group(function () {
            Route::get('service/quotation/{quotation?}', [ServiceInvoiceController::class, 'quotation'])
                ->whereNumber('quotation')->name('service.quotation');
            Route::get('service/quotation/{quotation}/print', [ServiceInvoiceController::class, 'quotationPrint'])
                ->name('service.quotation.print');
            Route::get('product/quotation/{quotation?}', [ProductInvoiceController::class, 'quotation'])
                ->whereNumber('quotation')->name('product.quotation');
            Route::get('product/quotation/{quotation}/print', [ProductInvoiceController::class, 'quotationPrint'])
                ->name('product.quotation.print');
        });
    });

    // Editing a product invoice — the branch manager and the super admin; the full guard is in
    // ProductInvoicePolicy::update.
    Route::middleware('role:branch-admin|super-admin')->group(function () {
        Route::prefix('pos')->name('pos.')->group(function () {
            Route::get('product/{invoice}/edit', [ProductInvoiceController::class, 'edit'])->name('product.edit');
            Route::put('product/{invoice}', [ProductInvoiceController::class, 'update'])->name('product.update');
        });
    });

    // Task 70: editing a pending service invoice — its owning employee, or a branch manager
    // correcting the materials cost before approval. The accountant is outside this door: they
    // correct the customer's data and set the payment method from their two routes alone, neither a
    // service nor a price. The final permission stays with ServiceInvoicePolicy::update, not the
    // middleware.
    Route::middleware('role:branch-admin|super-admin|employee')->group(function () {
        Route::prefix('pos')->name('pos.')->group(function () {
            Route::get('service/{invoice}/edit', [ServiceInvoiceController::class, 'edit'])->name('service.edit');
            Route::put('service/{invoice}', [ServiceInvoiceController::class, 'update'])->name('service.update');
        });
    });

    // Settling the due service-invoice review queue (the page itself is in the
    // auditor-inclusive group above).
    Route::middleware('role:branch-admin|super-admin|accountant')->group(function () {
        Route::prefix('invoices/service')->name('invoices.service.')->group(function () {
            Route::patch('{invoice}/pay', [ServiceInvoiceController::class, 'markPaid'])->name('pay');
            Route::patch('{invoice}/cancel', [ServiceInvoiceController::class, 'cancel'])->name('cancel');
            Route::post('{invoice}/receipt', [InvoiceReceiptController::class, 'store'])->name('receipt');
            Route::patch('{invoice}/shipment-requests/{pendingShipment}/approve', [ShipmentRequestController::class, 'approve'])
                ->scopeBindings()->name('shipment-requests.approve');
            Route::delete('{invoice}/shipment-requests/{pendingShipment}', [ShipmentRequestController::class, 'reject'])
                ->scopeBindings()->name('shipment-requests.reject');
        });

        // The payment method — on the invoice or on one of its payments, for both types, before
        // approval and after (Task 99). Who may change it is decided per invoice in
        // changePaymentMethod.
        Route::patch('invoices/{type}/{id}/payment-method', [InvoicePaymentMethodController::class, 'update'])
            ->whereIn('type', ['product', 'service'])->whereNumber('id')
            ->name('invoices.update-payment-method');
        Route::patch('invoice-payments/{payment}/payment-method', [InvoicePaymentMethodController::class, 'update'])
            ->name('invoice-payments.update-payment-method');

        // Invoice payments (a deposit + later payments) — for both invoice types. Whoever approves
        // the invoice is who records its collection; the final check is in
        // InvoicePaymentController.
        Route::post('invoices/{type}/{id}/payments', [InvoicePaymentController::class, 'store'])
            ->whereIn('type', ['product', 'service'])->whereNumber('id')
            ->name('invoices.payments.store');
    });

    // An extra discount on an invoice whose settlement is not complete: whoever collects, and the
    // employee on their own invoice — the actual check is in the policy's discount().
    Route::post('invoices/{type}/{id}/discount', [InvoicePaymentController::class, 'discount'])
        ->middleware('role:branch-admin|super-admin|accountant|employee')
        ->whereIn('type', ['product', 'service'])->whereNumber('id')
        ->name('invoices.discount.store');

    // Customer details of a service invoice — shared by the accountant's review
    // queue and the owning employee's POS edit screen. Who may touch which
    // invoice is decided per-invoice by ServiceInvoicePolicy::updateCustomer.
    Route::middleware('role:branch-admin|super-admin|accountant|employee')->group(function () {
        Route::patch('invoices/service/{invoice}/customer', [ServiceInvoiceController::class, 'updateCustomer'])
            ->name('invoices.service.update-customer');

        // "Work delivered" (Task 31): stamped by whoever hands the work to the customer at the
        // counter — the invoice owner, the branch manager or the accountant. The decision is per
        // invoice in ServiceInvoicePolicy::deliver, not on the middleware alone.
        Route::post('invoices/service/{invoice}/deliver', [ServiceInvoiceController::class, 'deliver'])
            ->name('invoices.service.deliver');

        // Delivery after the invoice is approved: requested by everyone, and approved by the
        // accountant (the group below).
        Route::post('invoices/service/{invoice}/shipment-requests', [ShipmentRequestController::class, 'store'])
            ->name('invoices.service.shipment-requests.store');
    });

    // ⚠️ These two stay within the accountant's reach after Task 40: the product POS needs to
    // search for a customer and read their balance to link them to a due invoice. They must come
    // before the Route::resource below, or customers/{customer} would capture the fixed route and
    // try to bind it as an id.
    Route::middleware('role:branch-admin|super-admin|accountant|employee')->group(function () {
        Route::get('pos/customers/search', [CustomerController::class, 'posSearch'])
            ->name('pos.customers.search');
        Route::get('customers/outstanding-balance', [CustomerController::class, 'outstandingBalance'])
            ->name('customers.outstanding-balance');
    });

    // "My incentives and deductions": the employee's side of the incentives screen that is closed
    // to all but management. Reading their own rows alone — the controller does not read an id from
    // the request at all.
    Route::middleware('role:employee')->group(function () {
        // Task 157: an expense request from the invoice page, accepted by the accountant.
        Route::post('expenses/request', [ExpenseController::class, 'request'])->name('expenses.request');
        Route::get('my-incentives', [MyIncentiveController::class, 'index'])
            ->name('my-incentives.index');
    });

    // The customer registry: the branch manager, the super admin and the employee (the employee
    // registers their invoice's customer). The accountant is outside it by the client's decision
    // (Task 40) — they still search for a customer inside the POS, and see their name on the
    // invoice they collect.
    Route::middleware('role:branch-admin|super-admin|employee')->group(function () {
        Route::get('customers/export', [CustomerController::class, 'export'])
            ->name('customers.export');
        Route::resource('customers', CustomerController::class);
        Route::post('customers/{customer}/merge', [CustomerController::class, 'merge'])
            ->name('customers.merge');
        Route::patch('customers/{customer}/toggle-status', [CustomerController::class, 'toggleStatus'])
            ->name('customers.toggle-status');
        // The manual loyalty tier downgrade: the engine upgrades and does not downgrade, so this is
        // its only outlet.
        Route::patch('customers/{customer}/tier', [CustomerController::class, 'overrideTier'])
            ->name('customers.override-tier');

        // CRM & customer analytics (M23): unified activity timeline + purchase
        // analytics; visible to whoever can view the customer profile.
        Route::get('customers/{customer}/activity', [CustomerActivityController::class, 'show'])
            ->name('customers.activity');
    });

    Route::middleware('role:branch-admin|super-admin|accountant|employee')->group(function () {
        Route::prefix('invoices')->name('invoices.')->group(function () {
            Route::get('{type}/{id}/print', [InvoiceController::class, 'print'])
                ->whereIn('type', ['product', 'service'])->whereNumber('id')->name('print');
            // Task 150 — a refund note for each refund row (partial ones in particular: they have
            // no other sheet).
            Route::get('{type}/{id}/refunds/{refund}/print', [InvoiceController::class, 'printRefund'])
                ->whereIn('type', ['product', 'service'])->whereNumber('id')->whereNumber('refund')->name('refund-print');
            Route::get('{type}/{id}/receipt', [InvoiceReceiptController::class, 'show'])
                ->whereIn('type', ['product', 'service'])->whereNumber('id')->name('receipt');

            // Task 93 — the delivery note: the driver's sheet. On service invoices alone (no
            // shipping on products at this stage), and in this group rather than the POS group so
            // the accountant can reach it too. Task 170: a note per delivery, with the delivery
            // from the invoice itself.
            Route::get('service/{invoice}/delivery-note/{shipment}', [ServiceInvoiceController::class, 'deliveryNote'])
                ->whereNumber(['invoice', 'shipment'])->scopeBindings()->name('service.delivery-note');

            // Task 95: the internal note is corrected after approval — execution instructions, not
            // a financial figure. Who may edit it is decided in the controller per invoice. Service
            // invoices left it for the internal thread (Task 100).
            Route::patch('{type}/{id}/internal-notes', [InvoiceController::class, 'updateInternalNotes'])
                ->whereIn('type', ['product'])->whereNumber('id')->name('internal-notes');

            // Task 100 — the internal thread on a service invoice. The permissions are in
            // ServiceInvoicePolicy (viewMessages / postMessage / moderateMessages). Task 209 — the
            // notes alone, from all invoices, in a single list.
            Route::get('messages', [InvoiceMessageController::class, 'index'])->name('messages.index');
            Route::post('service/{invoice}/messages', [InvoiceMessageController::class, 'store'])
                ->whereNumber('invoice')->name('messages.store');
            Route::patch('service/{invoice}/messages/close', [InvoiceMessageController::class, 'toggleClosed'])
                ->whereNumber('invoice')->name('messages.toggle-closed');
            Route::patch('messages/{message}', [InvoiceMessageController::class, 'update'])->name('messages.update');
            Route::delete('messages/{message}', [InvoiceMessageController::class, 'destroy'])->name('messages.destroy');
            Route::patch('messages/{message}/actioned', [InvoiceMessageController::class, 'toggleActioned'])
                ->name('messages.toggle-actioned');
            Route::get('messages/{message}/attachments/{media}', [InvoiceMessageController::class, 'attachment'])
                ->name('messages.attachment');

            // A specific payment's receipt — the permission is taken from the parent invoice inside
            // the controller.
            Route::get('payments/{payment}/receipt', [InvoiceReceiptController::class, 'payment'])
                ->name('payments.receipt');
            // Task 229: deleting a specific receipt (invoice/payment/refund) — the role and
            // permission are in the controller.
            Route::delete('receipts/{media}', [InvoiceReceiptController::class, 'destroy'])
                ->whereNumber('media')->name('receipts.destroy');
        });

        Route::get('reports/commissions/export', [CommissionReportController::class, 'export'])
            ->middleware('role:branch-admin|super-admin|employee') // Task 189: without the accountant.
            ->name('reports.commissions.export');

        // Internal purchase requests: employees and accountants raise them, the
        // branch admin decides and may turn an approved one into an M29
        // purchase order. Visibility is narrowed by PurchaseRequest::visibleTo
        // and each action by PurchaseRequestPolicy.
        Route::prefix('purchase-requests')->name('purchase-requests.')->group(function () {
            Route::get('/', [PurchaseRequestController::class, 'index'])->name('index');
            Route::post('/', [PurchaseRequestController::class, 'store'])->name('store');
            Route::patch('{purchase_request}/approve', [PurchaseRequestController::class, 'approve'])
                ->name('approve');
            Route::patch('{purchase_request}/reject', [PurchaseRequestController::class, 'reject'])
                ->name('reject');
            Route::post('{purchase_request}/convert', [PurchaseRequestController::class, 'convert'])
                ->name('convert');
        });
    });

    // Report exports, the receipts ZIP and the network settlement file — the
    // report pages themselves sit in the auditor-inclusive group above.
    Route::middleware('role:branch-admin|super-admin|accountant')->group(function () {
        Route::get('reports/sales/export', [SalesReportController::class, 'export'])
            ->name('reports.sales.export');
        Route::get('reports/sales/receipts', [SalesReportController::class, 'receipts'])
            ->name('reports.sales.receipts');
        // A large ZIP built in the queue (sales receipts or expense attachments).
        Route::get('downloads/zips/{uuid}', [MediaZipController::class, 'show'])
            ->whereUuid('uuid')
            ->name('media-zips.show');
        // Task 122: the network balancing file for a day and branch.
        Route::post('reports/sales/settlement-file', [SettlementFileController::class, 'store'])
            ->name('reports.sales.settlement-file.store');
        Route::get('reports/sales/settlement-file/{reconciliation}', [SettlementFileController::class, 'show'])
            ->name('reports.sales.settlement-file.show');

        Route::get('reports/daily/export', [DailyReportController::class, 'export'])
            ->name('reports.daily.export');
        Route::get('reports/expenses/export', [ExpenseReportController::class, 'export'])
            ->name('reports.expenses.export');
        Route::get('reports/materials/export', [MaterialsReportController::class, 'export'])
            ->name('reports.materials.export');
        Route::get('reports/network/export', [NetworkReportController::class, 'export'])
            ->name('reports.network.export');
    });

    // Paying agent commissions — the accountant is the one who pays (Task 41), while the agent's
    // own data is entirely outside their scope (Task 40). The final check for each agent happens in
    // the controller through AgentPolicy::pay, not on the middleware alone.
    Route::middleware('role:branch-admin|super-admin|accountant')->group(function () {
        Route::resource('agent-payments', AgentPaymentController::class)
            ->only(['index', 'store']);
    });

    // Task 86: the employee file's attachments. Deliberately outside the roles gate — the employee
    // reads their own file's attachments — and the whole permission is in UserPolicy: whoever
    // manages them uploads and deletes, and they only view.
    Route::prefix('users/{user}/attachments')->name('users.attachments.')->group(function () {
        Route::get('/', [UserAttachmentController::class, 'index'])->name('index');
        Route::post('/', [UserAttachmentController::class, 'store'])->name('store');
        Route::get('{media}/download', [UserAttachmentController::class, 'download'])->name('download');
        Route::delete('{media}', [UserAttachmentController::class, 'destroy'])->name('destroy');
    });

    Route::middleware('role:branch-admin|super-admin')->group(function () {
        // Agent data is for the branch manager alone — taken from the accountant in Task 40.
        Route::resource('agents', AgentController::class)
            ->only(['index', 'store', 'update', 'destroy']);

        Route::patch('users/{user}/toggle-status', [UserController::class, 'toggleStatus'])
            ->name('users.toggle-status');
        Route::get('users/{user}/service-commissions', [UserController::class, 'showServiceCommissions'])
            ->name('users.service-commissions.show');
        Route::put('users/{user}/service-commissions', [UserController::class, 'updateServiceCommissions'])
            ->name('users.service-commissions.update');
        Route::get('users/{user}/agent-commissions', [UserController::class, 'showAgentCommissions'])
            ->name('users.agent-commissions.show');
        Route::put('users/{user}/agent-commissions', [UserController::class, 'updateAgentCommissions'])
            ->name('users.agent-commissions.update');
        Route::resource('users', UserController::class)
            ->only(['index', 'show', 'store', 'update', 'destroy']);

        Route::post('users/{user}/impersonate', [ImpersonationController::class, 'start'])
            ->name('users.impersonate');

        // Task 115: the operations log — a general table and a timeline for a single user.
        Route::get('activity-log', [ActivityLogController::class, 'index'])->name('activity-log.index');
        Route::get('users/{user}/activity', [ActivityLogController::class, 'forUser'])->name('users.activity');

        Route::get('app-settings', [AppSettingController::class, 'index'])->name('app-settings.index');
        Route::put('app-settings/general', [AppSettingController::class, 'updateGeneral'])->name('app-settings.update-general');
        Route::put('app-settings/branch-profile', [AppSettingController::class, 'updateBranchProfile'])->name('app-settings.update-branch-profile');
        Route::put('app-settings/inventory-alerts', [AppSettingController::class, 'updateInventoryAlerts'])->name('app-settings.update-inventory-alerts');
        Route::put('app-settings/payment-methods', [AppSettingController::class, 'updatePaymentMethods'])->name('app-settings.update-payment-methods');
        Route::put('app-settings/loyalty', [AppSettingController::class, 'updateLoyalty'])->name('app-settings.update-loyalty');

        // Task 45: the branch manager creates a new service (owned by their branch) from the branch
        // services screen without going back to the admin; and the super admin reaches it from
        // their screen and creates a general one with it.
        Route::post('service-templates', [ServiceTemplateController::class, 'store'])
            ->name('service-templates.store');

        Route::put('branch-services/{branchService}/employee-commissions', [BranchServiceController::class, 'updateEmployeeCommissions'])
            ->name('branch-services.employee-commissions.update');
        Route::put('branch-services/{branchService}/agent-commissions', [BranchServiceController::class, 'updateAgentCommissions'])
            ->name('branch-services.agent-commissions.update');

        // Task 50: the stock materials the service consumes — deducted when the invoice is
        // approved.
        Route::put('branch-services/{branchService}/materials', [BranchServiceController::class, 'updateMaterials'])
            ->name('branch-services.materials.update');
        // Exporting/importing branch services (two sheets: services and employee commissions).
        // Registered before the resource, following Task 72, so no later resource route swallows
        // theirs.
        Route::controller(BranchServiceController::class)->group(function () {
            Route::get('branch-services/export', 'export')->name('branch-services.export');
            Route::get('branch-services/import/template', 'importTemplate')->name('branch-services.import.template');
            Route::post('branch-services/import/preview', 'importPreview')->name('branch-services.import.preview');
            Route::post('branch-services/import', 'import')->name('branch-services.import');
            Route::post('branch-services/bulk', 'bulk')->name('branch-services.bulk');
            Route::patch('branch-services/{branchService}/toggle-status', 'toggleStatus')->name('branch-services.toggle-status');
            // "Convert to products" — a row per service, and the row itself becomes the linked
            // product.
            Route::post('branch-services/convert-to-products', 'convertToProducts')->name('branch-services.convert-to-products');
            // The linked product's sale settings from the products screen (price limits, maximum
            // discount, note examples).
            Route::patch('branch-services/{branchService}/sale-settings', 'updateSaleSettings')->name('branch-services.sale-settings.update');
        });

        Route::resource('branch-services', BranchServiceController::class)
            ->only(['index', 'store', 'update', 'destroy']);

        Route::patch('expense-categories/{expenseCategory}/toggle-status', [ExpenseCategoryController::class, 'toggleStatus'])
            ->name('expense-categories.toggle-status');
        Route::resource('expense-categories', ExpenseCategoryController::class)
            ->parameters(['expense-categories' => 'expenseCategory'])
            ->only(['index', 'store', 'update', 'destroy']);

        // Task 93 — delivery: a single screen with two tabs, and two resources each writing to its
        // table. `toggle-status` comes before the resource, or `{id}` would capture it.
        Route::get('shipping', [ShippingController::class, 'index'])->name('shipping.index');

        Route::patch('delivery-providers/{deliveryProvider}/toggle-status', [DeliveryProviderController::class, 'toggleStatus'])
            ->name('delivery-providers.toggle-status');
        Route::resource('delivery-providers', DeliveryProviderController::class)
            ->parameters(['delivery-providers' => 'deliveryProvider'])
            ->only(['store', 'update', 'destroy']);

        Route::patch('delivery-zones/{deliveryZone}/toggle-status', [DeliveryZoneController::class, 'toggleStatus'])
            ->name('delivery-zones.toggle-status');
        Route::resource('delivery-zones', DeliveryZoneController::class)
            ->parameters(['delivery-zones' => 'deliveryZone'])
            ->only(['store', 'update', 'destroy']);

        Route::patch('coupons/{coupon}/toggle-status', [CouponController::class, 'toggleStatus'])
            ->name('coupons.toggle-status');
        Route::resource('coupons', CouponController::class)
            ->only(['index', 'store', 'update', 'destroy']);

        Route::get('commissions', [CommissionController::class, 'index'])->name('commissions.index');
        Route::post('commissions/pay', [CommissionController::class, 'pay'])->name('commissions.pay');

        Route::get('loyalty', [LoyaltyController::class, 'index'])->name('loyalty.index');

        Route::get('incentives', [IncentiveController::class, 'index'])->name('incentives.index');
        Route::post('incentives', [IncentiveController::class, 'store'])->name('incentives.store');
        Route::post('incentives/recalculate', [IncentiveController::class, 'recalculate'])->name('incentives.recalculate');
        Route::put('incentives/{incentive_plan}', [IncentiveController::class, 'update'])->name('incentives.update');
        Route::delete('incentives/{incentive_plan}', [IncentiveController::class, 'destroy'])->name('incentives.destroy');
        Route::post('incentives/{incentive_plan}/pay', [IncentiveController::class, 'pay'])->name('incentives.pay');

        // Task 74: employee deductions — a separate item below incentives, in the same group:
        // "management has the permission to apply a deduction" is fulfilled by
        // role:branch-admin|super-admin.
        Route::post('employee-deductions', [EmployeeDeductionController::class, 'store'])
            ->name('employee-deductions.store');
        // Task 253: "+ new reason" in the deduction dialog.
        Route::post('deduction-reasons', [EmployeeDeductionController::class, 'storeReason'])
            ->name('deduction-reasons.store');
        // Task 126 — "add an edit button when recording a deduction".
        Route::patch('employee-deductions/{employee_deduction}', [EmployeeDeductionController::class, 'update'])
            ->name('employee-deductions.update');
        Route::delete('employee-deductions/{employee_deduction}', [EmployeeDeductionController::class, 'destroy'])
            ->name('employee-deductions.destroy');

        // The incentives and deductions report — its export is for management alone, and its page
        // is above.
        Route::get('reports/incentives/export', [IncentiveReportController::class, 'export'])
            ->name('reports.incentives.export');
        Route::get('reports/agent-commissions/export', [AgentCommissionReportController::class, 'export'])
            ->name('reports.agent-commissions.export');

        Route::prefix('inventory')->name('inventory.')->group(function () {
            // Task 72: Excel export/import — before the resource for the same reason as categories.
            Route::controller(ProductController::class)->group(function () {
                Route::get('products/export', 'export')->name('products.export');
                Route::get('products/import/template', 'importTemplate')->name('products.import.template');
                Route::post('products/import/preview', 'importPreview')->name('products.import.preview');
                Route::post('products/import', 'import')->name('products.import');
                Route::post('products/bulk', 'bulk')->name('products.bulk');
                Route::put('products/barcode-templates', 'saveBarcodeTemplates')->name('products.barcode-templates');
            });

            Route::post('products/{product}/suggest-transfer/{branch}', [ProductController::class, 'suggestTransfer'])
                ->name('products.suggest-transfer');
            Route::post('products/{product}/sell-as-service', [ProductController::class, 'sellAsService'])
                ->name('products.sell-as-service');
            Route::delete('products/{product}/sell-as-service', [ProductController::class, 'stopSellingAsService'])
                ->name('products.stop-selling-as-service');
            Route::delete('products/{product}', [ProductController::class, 'destroy'])->name('products.destroy');

            // Master cards — created through products.store.
            Route::controller(ProductMasterController::class)->prefix('product-masters')->name('product-masters.')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('bulk-link', 'bulkLink')->name('bulk-link');
                Route::put('{productMaster}', 'update')->name('update');
                Route::delete('{productMaster}', 'destroy')->name('destroy');
                Route::patch('{productMaster}/deactivate', 'deactivate')->name('deactivate');
                Route::post('{productMaster}/branches', 'link')->name('link');
                Route::post('{productMaster}/variants', 'storeVariants')->name('variants.store');
                Route::post('{productMaster}/images', 'storeImages')->name('images.store');
                Route::delete('{productMaster}/images/{media}', 'destroyImage')->name('images.destroy');
            });

        });
    });

    // Task 312: the screens a products manager shares with the managers (and, for viewing, with the
    // accountant). Which of them each one enters is decided by the policies, on the permissions the
    // super admin granted. After the group above, so `products/{product}` swallows none of its routes.
    Route::middleware('role:branch-admin|super-admin|accountant|products-manager')->group(function () {
        Route::get('inventory/stock-movements', [StockMovementController::class, 'index'])
            ->name('inventory.stock-movements.index');

        // Transfers between branches — each party's branch manager and accountant, and the super
        // admin may view (StockTransferPolicy).
        Route::controller(StockTransferController::class)->prefix('inventory/stock-transfers')->name('inventory.stock-transfers.')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::post('{stockTransfer}/ship', 'ship')->name('ship');
            Route::post('{stockTransfer}/reject', 'reject')->name('reject');
            Route::post('{stockTransfer}/receive', 'receive')->name('receive');
            Route::post('{stockTransfer}/cancel', 'cancel')->name('cancel');
        });

        // Read-only procurement views are open to accountants for audit; all
        // mutations live in the branch-admin/super-admin group below.
        Route::get('inventory/suppliers', [SupplierController::class, 'index'])
            ->name('inventory.suppliers.index');
        Route::get('inventory/purchase-orders', [PurchaseOrderController::class, 'index'])
            ->name('inventory.purchase-orders.index');
        Route::get('inventory/purchase-orders/{purchase_order}', [PurchaseOrderController::class, 'show'])
            ->whereNumber('purchase_order')
            ->name('inventory.purchase-orders.show');
        Route::get('inventory/stock-reconciliations', [StockReconciliationController::class, 'index'])
            ->name('inventory.stock-reconciliations.index');
        Route::get('inventory/stock-reconciliations/{stock_reconciliation}', [StockReconciliationController::class, 'show'])
            ->whereNumber('stock_reconciliation')
            ->name('inventory.stock-reconciliations.show');
    });

    Route::middleware('role:branch-admin|super-admin|products-manager')->group(function () {
        // Task 72: Excel export/import — registered before the resource so
        // `product-categories/{productCategory}` does not swallow its routes.
        Route::controller(ProductCategoryController::class)->group(function () {
            Route::get('product-categories/export', 'export')->name('product-categories.export');
            Route::get('product-categories/import/template', 'importTemplate')->name('product-categories.import.template');
            Route::post('product-categories/import/preview', 'importPreview')->name('product-categories.import.preview');
            Route::post('product-categories/import', 'import')->name('product-categories.import');
            Route::post('product-categories/merge', 'merge')->name('product-categories.merge');
        });

        Route::patch('product-categories/{productCategory}/toggle-status', [ProductCategoryController::class, 'toggleStatus'])
            ->name('product-categories.toggle-status');
        Route::resource('product-categories', ProductCategoryController::class)
            ->parameters(['product-categories' => 'productCategory'])
            ->only(['index', 'store', 'update', 'destroy']);

        Route::prefix('inventory')->name('inventory.')->group(function () {
            Route::get('products/barcodes', [ProductController::class, 'barcodes'])->name('products.barcodes');
            Route::patch('products/{product}/toggle-status', [ProductController::class, 'toggleStatus'])
                ->name('products.toggle-status');
            Route::resource('products', ProductController::class)
                ->only(['index', 'store', 'update']);

            Route::post('stock-movements', [StockMovementController::class, 'store'])
                ->name('stock-movements.store');

            Route::patch('suppliers/{supplier}/toggle-status', [SupplierController::class, 'toggleStatus'])
                ->name('suppliers.toggle-status');
            Route::resource('suppliers', SupplierController::class)
                ->only(['store', 'update', 'destroy']);

            Route::resource('purchase-orders', PurchaseOrderController::class)
                ->only(['store', 'update', 'destroy']);
            Route::patch('purchase-orders/{purchase_order}/sent', [PurchaseOrderController::class, 'markSent'])
                ->name('purchase-orders.sent');
            Route::post('purchase-orders/{purchase_order}/receive', [PurchaseOrderController::class, 'receive'])
                ->name('purchase-orders.receive');
            Route::patch('purchase-orders/{purchase_order}/cancel', [PurchaseOrderController::class, 'cancel'])
                ->name('purchase-orders.cancel');

            Route::post('stock-reconciliations', [StockReconciliationController::class, 'store'])
                ->name('stock-reconciliations.store');
            Route::put('stock-reconciliations/{stock_reconciliation}/counts', [StockReconciliationController::class, 'updateCounts'])
                ->name('stock-reconciliations.counts');
            Route::post('stock-reconciliations/{stock_reconciliation}/complete', [StockReconciliationController::class, 'complete'])
                ->name('stock-reconciliations.complete');
            Route::delete('stock-reconciliations/{stock_reconciliation}', [StockReconciliationController::class, 'destroy'])
                ->name('stock-reconciliations.destroy');
        });
    });

    Route::get('coupons/validate', [CouponController::class, 'validateCoupon'])
        ->name('coupons.validate');

});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';

// An unknown address throws from the router itself, before the web middleware, so the 404 page
// would arrive without session or shared props. From here it is thrown inside a normal web request,
// and bootstrap/app.php renders it.
Route::fallback(fn () => abort(404));
