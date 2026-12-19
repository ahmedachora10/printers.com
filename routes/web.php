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

// شاشة النشر — خارج بوابة الدخول عمداً: يفتحها السوبر أدمن بدوره، أو حاملُ
// DEPLOY_TOKEN بمفتاحه ولو لم يكن له حسابٌ أصلاً (DeployAccess). وتبقى 404
// للجميع ما لم يُرفع DEPLOY_UI_ENABLED.
Route::middleware(EnsureDeployUiEnabled::class)->group(function () {
    Route::get('deployment', [DeploymentController::class, 'index'])->name('deployment.index');
    Route::post('deployment/unlock', [DeploymentController::class, 'unlock'])
        ->middleware('throttle:5,1')
        ->name('deployment.unlock');
    Route::delete('deployment/unlock', [DeploymentController::class, 'lock'])->name('deployment.lock');

    // الأوامر المفردة — قائمةٌ مغلقة في DeployTasks، تشترك مع النشر في القفل.
    Route::get('deployment/commands', [DeploymentTaskController::class, 'index'])->name('deployment.commands');
    Route::post('deployment/commands/run', [DeploymentTaskController::class, 'run'])->name('deployment.commands.run');

    // يُدفق مخرجاته، فيُستدعى بـ fetch من الشاشة لا بزيارة Inertia.
    Route::post('deployment/run', [DeploymentController::class, 'run'])->name('deployment.run');
});

// M19 — Public service catalogue (no auth).
Route::get('catalogue', [CatalogueController::class, 'index'])->name('catalogue.index');

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // تاسك 275: إعداد أعمدة الجداول للمستخدم نفسه.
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
        // وحدات القياس عامة لكل الفروع — يديرها السوبر أدمن من نافذة في شاشة المنتجات.
        Route::resource('product-units', ProductUnitController::class)
            ->only(['store', 'update', 'destroy'])
            ->parameters(['product-units' => 'productUnit']);

        // تاسك 244: الإضافة لمدير الفرع أيضاً — في مجموعة branch-admin|super-admin أدناه.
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

        // ربط/تعديل/فصل القالب على عدّة فروع دفعةً واحدة.
        Route::post('service-templates/{serviceTemplate}/branches/bulk', [BranchServiceController::class, 'bulkUpsert'])
            ->name('service-templates.branches.bulk-upsert');
        Route::delete('service-templates/{serviceTemplate}/branches/bulk', [BranchServiceController::class, 'bulkDestroy'])
            ->name('service-templates.branches.bulk-destroy');

        Route::resource('service-templates', ServiceTemplateController::class)
            ->except(['create', 'edit', 'store']);
    });

    // M20 + تاسك 47 — every branch builds its own catalogue. The whole module
    // is open to the branch admin, and ownership (not the route) is what
    // confines them: the policies let them touch only the rows their branch
    // wrote, and the Form Requests pin `branch_id` to their branch so a
    // hand-rolled request cannot reach into the shared catalogue or another
    // branch.
    Route::middleware('role:branch-admin|super-admin')->group(function () {

        // تاسك 244: مدير الفرع يضيف مدينةً ناقصة من «بيانات الفرع» (CityPolicy::create).
        Route::post('cities', [CityController::class, 'store'])->name('cities.store');

        Route::resource('payment-methods', PaymentMethodController::class)
            ->parameters(['payment-methods' => 'paymentMethod'])
            ->only(['store', 'update', 'destroy']);
        Route::patch('payment-methods/{paymentMethod}/toggle-status', [PaymentMethodController::class, 'toggleStatus'])
            ->name('payment-methods.toggle-status');

        // تاسك 187 — حسابات الشركة البنكية لكل فرع.
        Route::resource('bank-accounts', BankAccountController::class)
            ->parameters(['bank-accounts' => 'bankAccount'])
            ->only(['store', 'update', 'destroy']);

        // تاسك 146 — أجهزة الشبكة (مدير الفرع لفرعه)؛ وأنواع البطاقات — تاسك 243: مدير الفرع لفرعه
        // (CardTypePolicy)، والعامة والمشتركة للمدير العام.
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

    // تاسك 125 — «مراجع الحسابات»: يطّلع ولا يلمس. شاشاته هنا وحدها، مفصولةً عن
    // مجموعاتها الأصلية المختلطة بالتصدير والطباعة والاعتماد — فكل ما لم يُنقل
    // إلى هاتين المجموعتين ممنوعٌ عليه بالميدلوير دون استثناءٍ في أي متحكّم.
    Route::middleware('role:branch-admin|super-admin|accountant|employee|auditor')->group(function () {
        // Read-only in-app price list over the same catalogue tree as the
        // public M19 page — staff reference it while quoting a customer.
        Route::get('services/price-list', [ServicePriceListController::class, 'index'])
            ->name('services.price-list');

        Route::get('invoices', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('invoices/{type}/{id}', [InvoiceController::class, 'show'])
            ->whereIn('type', ['product', 'service'])->whereNumber('id')->name('invoices.show');

        // تاسك 254: والموظف صاحب الفاتورة يفتح مرفقات مصروفاتها — السياسة (viewAttachment) تحصره.
        Route::get('expenses/{expense}/attachment/{media}', [ExpenseController::class, 'attachment'])->name('expenses.attachment');
    });

    // Employee commission report (M18): managers see their branch; employees
    // see only their own rows — scoping is enforced in the controller.
    // تاسك 189: المحاسب خارجه بطلب العميل.
    Route::get('reports/commissions', [CommissionReportController::class, 'index'])
        ->middleware('role:branch-admin|super-admin|employee|auditor')
        ->name('reports.commissions');

    Route::middleware('role:branch-admin|super-admin|accountant|auditor')->group(function () {
        Route::get('refunds', [RefundController::class, 'index'])->name('refunds.index');
        // تاسك 135 — طلبات استرجاع الموظفين (تبويب في «المرتجعات»).
        Route::get('refunds/requests', [InvoiceReturnRequestController::class, 'index'])->name('refunds.requests.index');
        Route::get('refunds/{refund}/receipt', [RefundController::class, 'receipt'])->whereNumber('refund')->name('refunds.receipt');

        // تاسك 93 — كشف توصيلات اليوم: متابعةٌ تشغيلية قراءةً فقط.
        // تاسك 127: والمحاسب منها، والسياسة (`viewDeliveries`) هي الحارس الفعلي.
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

    // تقرير الحوافز والخصومات: جمهور شاشة الحوافز نفسها — الإدارة — لا المحاسب:
    // أرقام الرواتب ليست من شأنه. ومراجع الحسابات يطّلع عليه (تاسك 125).
    Route::middleware('role:branch-admin|super-admin|auditor')->group(function () {
        Route::get('reports/incentives', [IncentiveReportController::class, 'index'])
            ->name('reports.incentives');
        // تاسك 189: عمولات المناديب كذلك — المحاسب خارجها بطلب العميل.
        Route::get('reports/agent-commissions', [AgentCommissionReportController::class, 'index'])
            ->name('reports.agent-commissions');
    });

    Route::middleware('role:branch-admin|super-admin|accountant')->group(function () {
        // تاسك 111 — تسوية أجر السائق لكل طلب. تاسك 152: والمحاسب منها،
        // والسياسة (`settle`) تحصرها في فرعه.
        // تاسك 170: لكل طلب توصيل لا لكل فاتورة.
        Route::post('shipping/deliveries/{shipment}/settle', [DeliverySettlementController::class, 'store'])
            ->name('shipping.deliveries.settle');
        Route::delete('shipping/settlements/{expense}', [DeliverySettlementController::class, 'destroy'])
            ->name('shipping.settlements.destroy');

        Route::prefix('pos')->name('pos.')->group(function () {
            Route::get('product', [ProductInvoiceController::class, 'create'])->name('product.create');
            Route::post('product', [ProductInvoiceController::class, 'store'])->name('product.store');
            Route::get('product/{invoice}/print', [ProductInvoiceController::class, 'print'])->name('product.print');
        });

        Route::get('inventory/stock-movements', [StockMovementController::class, 'index'])
            ->name('inventory.stock-movements.index');

        // النقل بين الفروع — مدير الفرع ومحاسبه في كل طرف، ومدير النظام يطّلع (StockTransferPolicy).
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

        Route::get('refunds/lookup', [RefundController::class, 'lookup'])->name('refunds.lookup');
        Route::post('refunds', [RefundController::class, 'store'])->name('refunds.store');
        // عاجل — تعديل مرتجع أو التراجع عنه (RefundPolicy::revise: مدير النظام ومدير الفرع).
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

        // تاسك 121 — مطابقة الحسابات.
        Route::get('finance/reconciliation', [AccountReconciliationController::class, 'index'])->name('finance.reconciliation.index');
        Route::post('finance/reconciliation', [AccountReconciliationController::class, 'store'])->name('finance.reconciliation.store');
        Route::post('finance/reconciliation/{reconciliation}/approve', [AccountReconciliationController::class, 'approve'])->name('finance.reconciliation.approve');
        Route::post('finance/reconciliation/{reconciliation}/unapprove', [AccountReconciliationController::class, 'unapprove'])->name('finance.reconciliation.unapprove');
    });

    Route::middleware('role:branch-admin|super-admin|employee')->group(function () {
        Route::prefix('pos')->name('pos.')->group(function () {
            Route::get('service', [ServiceInvoiceController::class, 'create'])->name('service.create');
            Route::post('service', [ServiceInvoiceController::class, 'store'])->name('service.store');
            // تاسك 118: الفاتورة السريعة — تُرسل إلى service.store نفسه.
            Route::get('service/quick', [ServiceInvoiceController::class, 'quick'])->name('service.quick');
            Route::post('service/quick/default/{branchService}', [FavoriteServiceController::class, 'toggleQuickDefault'])
                ->name('service.quick.default');
            Route::get('service/{invoice}/print', [ServiceInvoiceController::class, 'print'])->name('service.print');
            // Return (DUE or PAID) is the owning employee's alone — an accountant
            // cancels or refunds instead — and ServiceInvoicePolicy says so per invoice.
            Route::post('service/{invoice}/return', [ServiceInvoiceController::class, 'returnInvoice'])->name('service.return');

            // تاسك 76: تبديل تفضيل خدمة — للمستخدم الحالي وحده، والفرع يُفحص
            // في المتحكّم لا في المسار.
            Route::post('service/favorites/{branchService}', [FavoriteServiceController::class, 'toggle'])
                ->name('service.favorites.toggle');
        });
    });

    // عروض الأسعار — مستقلة عن الفواتير، لا تدخل مبيعاً ولا عمولة. الإدخال
    // والطباعة على شاشتي نقطة البيع نفسها؛ الحارس الدقيق في QuotationPolicy.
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

    // تعديل فاتورة منتجات — مدير الفرع ومدير النظام؛ الحارس الكامل في
    // ProductInvoicePolicy::update.
    Route::middleware('role:branch-admin|super-admin')->group(function () {
        Route::prefix('pos')->name('pos.')->group(function () {
            Route::get('product/{invoice}/edit', [ProductInvoiceController::class, 'edit'])->name('product.edit');
            Route::put('product/{invoice}', [ProductInvoiceController::class, 'update'])->name('product.update');
        });
    });

    // تاسك 70: تعديل فاتورة خدمة معلّقة — صاحبُها الموظف، أو مدير الفرع يصحّح
    // تكلفة الخامات قبل الاعتماد. والمحاسب خارج الباب: يصحّح بيانات العميل
    // ويحدّد طريقة الدفع من مساريهما وحدهما، لا خدمةً ولا سعراً. الصلاحية
    // النهائية تبقى لـServiceInvoicePolicy::update لا للميدلوير.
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

        // طريقة الدفع — على الفاتورة أو على دفعةٍ منها، لكلا النوعين، قبل الاعتماد
        // وبعده (تاسك 99). من يملكها يُقرَّر لكل فاتورة في changePaymentMethod.
        Route::patch('invoices/{type}/{id}/payment-method', [InvoicePaymentMethodController::class, 'update'])
            ->whereIn('type', ['product', 'service'])->whereNumber('id')
            ->name('invoices.update-payment-method');
        Route::patch('invoice-payments/{payment}/payment-method', [InvoicePaymentMethodController::class, 'update'])
            ->name('invoice-payments.update-payment-method');

        // دفعات الفاتورة (عربون + دفعات لاحقة) — لكلا نوعي الفواتير. من يعتمد
        // الفاتورة هو من يسجّل تحصيلها؛ التحقق النهائي في InvoicePaymentController.
        Route::post('invoices/{type}/{id}/payments', [InvoicePaymentController::class, 'store'])
            ->whereIn('type', ['product', 'service'])->whereNumber('id')
            ->name('invoices.payments.store');
    });

    // خصمٌ إضافي على فاتورة لم يكتمل سدادها: من يحصّل، والموظف على فاتورته —
    // التحقق الفعلي في policy discount().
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

        // «تم تسليم العمل» (تاسك 31): يختمه مَن يسلّم العمل للعميل عند الطاولة —
        // صاحب الفاتورة أو مدير الفرع أو المحاسب. القرار لكل فاتورة على حدة في
        // ServiceInvoicePolicy::deliver، لا على الميدلوير وحده.
        Route::post('invoices/service/{invoice}/deliver', [ServiceInvoiceController::class, 'deliver'])
            ->name('invoices.service.deliver');

        // توصيلٌ بعد اعتماد الفاتورة: يطلبه الجميع، ويعتمده المحاسب (المجموعة أدناه).
        Route::post('invoices/service/{invoice}/shipment-requests', [ShipmentRequestController::class, 'store'])
            ->name('invoices.service.shipment-requests.store');
    });

    // ⚠️ يبقيان في متناول المحاسب بعد تاسك 40: نقطة بيع المنتجات تحتاج البحث عن
    // عميل وقراءة رصيده لربطه بفاتورة آجلة. ويجب أن يسبقا Route::resource أدناه
    // وإلا التقط customers/{customer} المسارَ الثابت وحاول ربطه كمعرّف.
    Route::middleware('role:branch-admin|super-admin|accountant|employee')->group(function () {
        Route::get('pos/customers/search', [CustomerController::class, 'posSearch'])
            ->name('pos.customers.search');
        Route::get('customers/outstanding-balance', [CustomerController::class, 'outstandingBalance'])
            ->name('customers.outstanding-balance');
    });

    // «حوافزي وحسوماتي»: وجه الموظف من شاشة الحوافز المغلقة على الإدارة. قراءةٌ
    // لصفوفه هو وحدها — المتحكّم لا يقرأ معرِّفاً من الطلب أصلاً.
    Route::middleware('role:employee')->group(function () {
        // تاسك 157: طلب مصروف من صفحة الفاتورة، يقبله المحاسب.
        Route::post('expenses/request', [ExpenseController::class, 'request'])->name('expenses.request');
        Route::get('my-incentives', [MyIncentiveController::class, 'index'])
            ->name('my-incentives.index');
    });

    // سجلّ العملاء: مدير الفرع والسوبر أدمن والموظف (الموظف يسجّل عميل فاتورته).
    // المحاسب خارجه بقرار العميل (تاسك 40) — ولا يزال يبحث عن العميل داخل نقطة
    // البيع، ويرى اسمه على الفاتورة التي يحصّلها.
    Route::middleware('role:branch-admin|super-admin|employee')->group(function () {
        Route::get('customers/export', [CustomerController::class, 'export'])
            ->name('customers.export');
        Route::resource('customers', CustomerController::class);
        Route::post('customers/{customer}/merge', [CustomerController::class, 'merge'])
            ->name('customers.merge');
        Route::patch('customers/{customer}/toggle-status', [CustomerController::class, 'toggleStatus'])
            ->name('customers.toggle-status');
        // التنزيل اليدوي لمستوى الولاء: المحرّك يرقّي ولا ينزّل، فهذا منفذه الوحيد.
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
            // تاسك 150 — «إشعار مرتجع» لكل صفّ مرتجع (الجزئي خاصةً: لا ورقة له غيرها).
            Route::get('{type}/{id}/refunds/{refund}/print', [InvoiceController::class, 'printRefund'])
                ->whereIn('type', ['product', 'service'])->whereNumber('id')->whereNumber('refund')->name('refund-print');
            Route::get('{type}/{id}/receipt', [InvoiceReceiptController::class, 'show'])
                ->whereIn('type', ['product', 'service'])->whereNumber('id')->name('receipt');

            // تاسك 93 — بيان التوصيل: ورقة السائق. على فواتير الخدمات وحدها
            // (لا شحن على المنتجات في هذه المرحلة)، وفي هذه المجموعة لا في
            // مجموعة نقطة البيع كي يبلغها المحاسب أيضاً.
            // تاسك 170: بيانٌ لكل طلب توصيل، والطلب من الفاتورة نفسها.
            Route::get('service/{invoice}/delivery-note/{shipment}', [ServiceInvoiceController::class, 'deliveryNote'])
                ->whereNumber(['invoice', 'shipment'])->scopeBindings()->name('service.delivery-note');

            // تاسك 95: الملاحظة الداخلية تُصحَّح بعد الاعتماد — تعليمات تنفيذٍ
            // لا رقمٌ مالي. من يملك تعديلها يُقرَّر داخل المتحكّم لكل فاتورة.
            // فاتورة الخدمات تركتها إلى المحادثة الداخلية (تاسك 100).
            Route::patch('{type}/{id}/internal-notes', [InvoiceController::class, 'updateInternalNotes'])
                ->whereIn('type', ['product'])->whereNumber('id')->name('internal-notes');

            // تاسك 100 — المحادثة الداخلية على فاتورة الخدمات. الصلاحيات في
            // ServiceInvoicePolicy (viewMessages / postMessage / moderateMessages).
            // تاسك 209 — الملاحظات وحدها، من كل الفواتير، في قائمة واحدة.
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

            // إيصال دفعة بعينها — الصلاحية مأخوذة من الفاتورة الأم داخل المتحكِّم.
            Route::get('payments/{payment}/receipt', [InvoiceReceiptController::class, 'payment'])
                ->name('payments.receipt');
            // تاسك 229: حذف إيصالٍ بعينه (فاتورة/دفعة/مرتجع) — الدور والصلاحية في المتحكّم.
            Route::delete('receipts/{media}', [InvoiceReceiptController::class, 'destroy'])
                ->whereNumber('media')->name('receipts.destroy');
        });

        Route::get('reports/commissions/export', [CommissionReportController::class, 'export'])
            ->middleware('role:branch-admin|super-admin|employee') // تاسك 189: بلا المحاسب.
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
        // ZIP كبير بُني في الطابور (إيصالات المبيعات أو مرفقات المصروفات).
        Route::get('downloads/zips/{uuid}', [MediaZipController::class, 'show'])
            ->whereUuid('uuid')
            ->name('media-zips.show');
        // تاسك 122: ملف موازنة الشبكة ليومٍ وفرع.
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

    // صرف عمولات المناديب — المحاسب هو من يصرف (تاسك 41)، بينما بيانات المندوب
    // نفسها خارج نطاقه تماماً (تاسك 40). التحقق النهائي لكل مندوب على حدة يقع
    // في المتحكِّم عبر AgentPolicy::pay، لا على الميدلوير وحده.
    Route::middleware('role:branch-admin|super-admin|accountant')->group(function () {
        Route::resource('agent-payments', AgentPaymentController::class)
            ->only(['index', 'store']);
    });

    // تاسك 86: مرفقات ملفّ الموظف. خارج بوّابة الأدوار عمداً — الموظف يقرأ
    // مرفقات ملفّه هو — والصلاحية كلّها في UserPolicy: من يديره يرفع ويحذف،
    // وهو يطّلع فقط.
    Route::prefix('users/{user}/attachments')->name('users.attachments.')->group(function () {
        Route::get('/', [UserAttachmentController::class, 'index'])->name('index');
        Route::post('/', [UserAttachmentController::class, 'store'])->name('store');
        Route::get('{media}/download', [UserAttachmentController::class, 'download'])->name('download');
        Route::delete('{media}', [UserAttachmentController::class, 'destroy'])->name('destroy');
    });

    Route::middleware('role:branch-admin|super-admin')->group(function () {
        // بيانات المناديب لمدير الفرع وحده — نُزعت من المحاسب في تاسك 40.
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

        // تاسك 115: سجلّ حركة العمليات — جدولٌ عامّ وخطٌّ زمنيّ لمستخدمٍ واحد.
        Route::get('activity-log', [ActivityLogController::class, 'index'])->name('activity-log.index');
        Route::get('users/{user}/activity', [ActivityLogController::class, 'forUser'])->name('users.activity');

        Route::get('app-settings', [AppSettingController::class, 'index'])->name('app-settings.index');
        Route::put('app-settings/general', [AppSettingController::class, 'updateGeneral'])->name('app-settings.update-general');
        Route::put('app-settings/branch-profile', [AppSettingController::class, 'updateBranchProfile'])->name('app-settings.update-branch-profile');
        Route::put('app-settings/inventory-alerts', [AppSettingController::class, 'updateInventoryAlerts'])->name('app-settings.update-inventory-alerts');
        Route::put('app-settings/payment-methods', [AppSettingController::class, 'updatePaymentMethods'])->name('app-settings.update-payment-methods');
        Route::put('app-settings/loyalty', [AppSettingController::class, 'updateLoyalty'])->name('app-settings.update-loyalty');

        // تاسك 45: مدير الفرع ينشئ خدمة جديدة (مملوكة لفرعه) من شاشة خدمات
        // الفرع دون الرجوع للأدمن؛ والسوبر أدمن يصلها من شاشته وينشئ بها عامة.
        Route::post('service-templates', [ServiceTemplateController::class, 'store'])
            ->name('service-templates.store');

        Route::put('branch-services/{branchService}/employee-commissions', [BranchServiceController::class, 'updateEmployeeCommissions'])
            ->name('branch-services.employee-commissions.update');
        Route::put('branch-services/{branchService}/agent-commissions', [BranchServiceController::class, 'updateAgentCommissions'])
            ->name('branch-services.agent-commissions.update');

        // تاسك 50: خامات المخزون التي تستهلكها الخدمة — تُخصم عند اعتماد الفاتورة.
        Route::put('branch-services/{branchService}/materials', [BranchServiceController::class, 'updateMaterials'])
            ->name('branch-services.materials.update');
        // تصدير/استيراد خدمات الفرع (ورقتان: الخدمات وعمولات الموظفين). تُسجَّل
        // قبل الـresource على سنّة تاسك 72، فلا يبتلع مسارُ موردٍ لاحقٌ مساراتِها.
        Route::controller(BranchServiceController::class)->group(function () {
            Route::get('branch-services/export', 'export')->name('branch-services.export');
            Route::get('branch-services/import/template', 'importTemplate')->name('branch-services.import.template');
            Route::post('branch-services/import/preview', 'importPreview')->name('branch-services.import.preview');
            Route::post('branch-services/import', 'import')->name('branch-services.import');
            // «تحويل إلى منتجات» — صفٌّ لكل خدمة، الصف نفسه يصير المنتج المربوط.
            Route::post('branch-services/convert-to-products', 'convertToProducts')->name('branch-services.convert-to-products');
            // إعدادات البيع للمنتج المربوط من شاشة المنتجات (حدود السعر، أقصى خصم، أمثلة الملاحظات).
            Route::patch('branch-services/{branchService}/sale-settings', 'updateSaleSettings')->name('branch-services.sale-settings.update');
        });

        Route::resource('branch-services', BranchServiceController::class)
            ->only(['index', 'store', 'update', 'destroy']);

        // تاسك 72: تصدير/استيراد Excel — تُسجَّل قبل الـresource كي لا يبتلع
        // `product-categories/{productCategory}` مساراتِها.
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

        Route::patch('expense-categories/{expenseCategory}/toggle-status', [ExpenseCategoryController::class, 'toggleStatus'])
            ->name('expense-categories.toggle-status');
        Route::resource('expense-categories', ExpenseCategoryController::class)
            ->parameters(['expense-categories' => 'expenseCategory'])
            ->only(['index', 'store', 'update', 'destroy']);

        // تاسك 93 — التوصيل: شاشةٌ واحدة بتبويبين، ومورِدان يكتب كلٌّ منهما
        // في جدوله. `toggle-status` قبل الـresource وإلا التقطه `{id}`.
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

        // تاسك 74: حسومات الموظفين — بند مستقل تحت الحوافز، في المجموعة نفسها:
        // «للإدارة صلاحية تطبيق الخصم» يحقّقها role:branch-admin|super-admin.
        Route::post('employee-deductions', [EmployeeDeductionController::class, 'store'])
            ->name('employee-deductions.store');
        // تاسك 253: «+ سبب جديد» في نافذة الحسم.
        Route::post('deduction-reasons', [EmployeeDeductionController::class, 'storeReason'])
            ->name('deduction-reasons.store');
        // تاسك 126 — «إضافة زر التعديل عند تسجيل حسم».
        Route::patch('employee-deductions/{employee_deduction}', [EmployeeDeductionController::class, 'update'])
            ->name('employee-deductions.update');
        Route::delete('employee-deductions/{employee_deduction}', [EmployeeDeductionController::class, 'destroy'])
            ->name('employee-deductions.destroy');

        // تقرير الحوافز والخصومات — تصديره للإدارة وحدها، وصفحته أعلاه.
        Route::get('reports/incentives/export', [IncentiveReportController::class, 'export'])
            ->name('reports.incentives.export');
        Route::get('reports/agent-commissions/export', [AgentCommissionReportController::class, 'export'])
            ->name('reports.agent-commissions.export');

        Route::prefix('inventory')->name('inventory.')->group(function () {
            // تاسك 72: تصدير/استيراد Excel — قبل الـresource لنفس سبب الفئات.
            Route::controller(ProductController::class)->group(function () {
                Route::get('products/export', 'export')->name('products.export');
                Route::get('products/import/template', 'importTemplate')->name('products.import.template');
                Route::post('products/import/preview', 'importPreview')->name('products.import.preview');
                Route::post('products/import', 'import')->name('products.import');
                Route::post('products/bulk', 'bulk')->name('products.bulk');
                Route::get('products/barcodes', 'barcodes')->name('products.barcodes');
                Route::put('products/barcode-templates', 'saveBarcodeTemplates')->name('products.barcode-templates');
            });

            Route::patch('products/{product}/toggle-status', [ProductController::class, 'toggleStatus'])
                ->name('products.toggle-status');
            Route::post('products/{product}/suggest-transfer/{branch}', [ProductController::class, 'suggestTransfer'])
                ->name('products.suggest-transfer');
            Route::post('products/{product}/sell-as-service', [ProductController::class, 'sellAsService'])
                ->name('products.sell-as-service');
            Route::delete('products/{product}/sell-as-service', [ProductController::class, 'stopSellingAsService'])
                ->name('products.stop-selling-as-service');
            Route::resource('products', ProductController::class)
                ->only(['index', 'store', 'update', 'destroy']);

            // البطاقات الرئيسية — الإنشاء عبر products.store.
            Route::controller(ProductMasterController::class)->prefix('product-masters')->name('product-masters.')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::put('{productMaster}', 'update')->name('update');
                Route::delete('{productMaster}', 'destroy')->name('destroy');
                Route::patch('{productMaster}/deactivate', 'deactivate')->name('deactivate');
                Route::post('{productMaster}/branches', 'link')->name('link');
                Route::post('{productMaster}/variants', 'storeVariants')->name('variants.store');
                Route::post('{productMaster}/images', 'storeImages')->name('images.store');
                Route::delete('{productMaster}/images/{media}', 'destroyImage')->name('images.destroy');
            });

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
