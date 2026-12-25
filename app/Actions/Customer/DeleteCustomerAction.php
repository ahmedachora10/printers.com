<?php

namespace App\Actions\Customer;

use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class DeleteCustomerAction
{
    /**
     * With a branch: detaches the customer from that branch only and keeps them in their others.
     * Without one (super admin): deletes them from all branches. Either way a customer with
     * invoices there is left alone.
     */
    public function handle(Customer $customer, ?int $branchId = null): void
    {
        DB::transaction(function () use ($customer, $branchId) {
            foreach (['service_invoices', 'product_invoices'] as $table) {
                if (Schema::hasTable($table)) {
                    $linked = DB::table($table)
                        ->where('customer_id', $customer->id)
                        ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                        ->whereNull('deleted_at')
                        ->exists();

                    if ($linked) {
                        throw ValidationException::withMessages([
                            'customer' => 'لا يمكن حذف العميل لأنه مرتبط بفواتير.',
                        ]);
                    }
                }
            }

            $branchId === null
                ? $customer->delete()
                : $customer->accountFor($branchId)?->delete();
        });
    }
}
