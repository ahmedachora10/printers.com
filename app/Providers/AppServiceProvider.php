<?php

namespace App\Providers;

use App\Models\AccountReconciliation;
use App\Models\Agent;
use App\Models\AgentPayment;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\CardType;
use App\Models\CatalogCategory;
use App\Models\CatalogPrice;
use App\Models\CatalogSubcategory;
use App\Models\City;
use App\Models\CommissionPayment;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\DeliveryProvider;
use App\Models\DeliveryZone;
use App\Models\EmployeeDeduction;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\IncentivePlan;
use App\Models\NetworkDevice;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductInvoice;
use App\Models\ProductMaster;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Quotation;
use App\Models\Refund;
use App\Models\ServiceInvoice;
use App\Models\ServiceTemplate;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\StockReconciliation;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use App\Policies\AccountReconciliationPolicy;
use App\Policies\AgentPaymentPolicy;
use App\Policies\AgentPolicy;
use App\Policies\BranchOwnedPolicy;
use App\Policies\BranchPolicy;
use App\Policies\BranchServicePolicy;
use App\Policies\CardTypePolicy;
use App\Policies\CatalogCategoryPolicy;
use App\Policies\CatalogPricePolicy;
use App\Policies\CatalogSubcategoryPolicy;
use App\Policies\CityPolicy;
use App\Policies\CommissionPaymentPolicy;
use App\Policies\CouponPolicy;
use App\Policies\CustomerPolicy;
use App\Policies\EmployeeDeductionPolicy;
use App\Policies\ExpenseCategoryPolicy;
use App\Policies\ExpensePolicy;
use App\Policies\IncentivePlanPolicy;
use App\Policies\PaymentMethodPolicy;
use App\Policies\ProductCategoryPolicy;
use App\Policies\ProductInvoicePolicy;
use App\Policies\ProductMasterPolicy;
use App\Policies\ProductPolicy;
use App\Policies\PurchaseOrderPolicy;
use App\Policies\PurchaseRequestPolicy;
use App\Policies\QuotationPolicy;
use App\Policies\RefundPolicy;
use App\Policies\ServiceInvoicePolicy;
use App\Policies\ServiceTemplatePolicy;
use App\Policies\SettingPolicy;
use App\Policies\ShippingPolicy;
use App\Policies\StockMovementPolicy;
use App\Policies\StockReconciliationPolicy;
use App\Policies\StockTransferPolicy;
use App\Policies\SupplierPolicy;
use App\Policies\UserPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Maatwebsite\Excel\Events\AfterSheet;
use Maatwebsite\Excel\Sheet;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Sheet::listen(AfterSheet::class, function ($event) {
            $event->sheet->getDelegate()->setRightToLeft(true);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (DB::connection() instanceof SQLiteConnection) {
            DB::statement('PRAGMA journal_mode=WAL;');
            DB::statement('PRAGMA busy_timeout=5000;');
        }

        $this->configureDefaults();
        $this->configureGates();
        $this->configureAuthLog();
    }

    /**
     * Task 115: signing in and out in the activity log. The rest of the log is written by the model
     * on save, and these two are events with no model being saved — so they are caught from the
     * authentication events.
     *
     * Impersonation is excepted: it already has its two lines in `security`, and switching accounts
     * in it goes through `Auth::login`, so it would be logged twice without this exception.
     */
    private function configureAuthLog(): void
    {
        Event::listen(function (Login $event) {
            if (request()->routeIs('users.impersonate', 'impersonate.leave')) {
                return;
            }

            activity('security')->causedBy($event->user)->log('تسجيل الدخول');
        });

        Event::listen(function (Logout $event) {
            if ($event->user === null || request()->routeIs('users.impersonate', 'impersonate.leave')) {
                return;
            }

            activity('security')->causedBy($event->user)->log('تسجيل الخروج');
        });
    }

    private function configureGates(): void
    {
        Gate::policy(City::class, CityPolicy::class);
        Gate::policy(CardType::class, CardTypePolicy::class);
        Gate::policy(CatalogCategory::class, CatalogCategoryPolicy::class);
        Gate::policy(CatalogSubcategory::class, CatalogSubcategoryPolicy::class);
        Gate::policy(CatalogPrice::class, CatalogPricePolicy::class);
        Gate::policy(Branch::class, BranchPolicy::class);
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(ServiceTemplate::class, ServiceTemplatePolicy::class);
        Gate::policy(BranchService::class, BranchServicePolicy::class);
        Gate::policy(ProductCategory::class, ProductCategoryPolicy::class);
        Gate::policy(ExpenseCategory::class, ExpenseCategoryPolicy::class);
        Gate::policy(Expense::class, ExpensePolicy::class);
        Gate::policy(AccountReconciliation::class, AccountReconciliationPolicy::class);
        Gate::policy(Agent::class, AgentPolicy::class);
        Gate::policy(AgentPayment::class, AgentPaymentPolicy::class);
        Gate::policy(Coupon::class, CouponPolicy::class);
        Gate::policy(CommissionPayment::class, CommissionPaymentPolicy::class);
        Gate::policy(IncentivePlan::class, IncentivePlanPolicy::class);
        Gate::policy(EmployeeDeduction::class, EmployeeDeductionPolicy::class);
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(ProductInvoice::class, ProductInvoicePolicy::class);
        Gate::policy(ProductMaster::class, ProductMasterPolicy::class);
        Gate::policy(StockTransfer::class, StockTransferPolicy::class);
        Gate::policy(ServiceInvoice::class, ServiceInvoicePolicy::class);
        Gate::policy(Refund::class, RefundPolicy::class);
        Gate::policy(StockMovement::class, StockMovementPolicy::class);
        Gate::policy(StockReconciliation::class, StockReconciliationPolicy::class);
        Gate::policy(Supplier::class, SupplierPolicy::class);
        Gate::policy(PurchaseOrder::class, PurchaseOrderPolicy::class);
        Gate::policy(PurchaseRequest::class, PurchaseRequestPolicy::class);
        Gate::policy(Setting::class, SettingPolicy::class);
        Gate::policy(PaymentMethod::class, PaymentMethodPolicy::class);
        Gate::policy(NetworkDevice::class, BranchOwnedPolicy::class);
        Gate::policy(BankAccount::class, BranchOwnedPolicy::class);
        Gate::policy(DeliveryProvider::class, ShippingPolicy::class);
        Gate::policy(DeliveryZone::class, ShippingPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Quotation::class, QuotationPolicy::class);
    }

    protected function configureDefaults(): void
    {
        JsonResource::withoutWrapping();

        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(8)
                // ->mixedCase()
                ->letters()
                ->numbers()
                // ->symbols()
                ->uncompromised()
            : null
        );
    }
}
