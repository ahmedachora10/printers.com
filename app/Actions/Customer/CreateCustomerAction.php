<?php

namespace App\Actions\Customer;

use App\Models\Customer;
use App\Models\CustomerBranch;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class CreateCustomerAction
{
    /**
     * A customer whose phone is registered in another branch is linked to this branch, not copied:
     * their registered identity stays (the input fills its blanks), and the form's branch fields go
     * on their new account.
     *
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, int $branchId): Customer
    {
        return DB::transaction(function () use ($data, $branchId) {
            $customer = Customer::forPhone($data['phone']);
            $customer->fillIdentity($data)->save();
            $customer->attachTo($branchId, Arr::only($data, CustomerBranch::FIELDS));

            return $customer;
        });
    }
}
