<?php

namespace App\Http\Requests\NetworkDevice;

use App\Models\PaymentMethod;
use App\Rules\VisibleToBranch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Task 146 — add/edit a network device. Anyone but the super admin is pinned to their branch
 * whatever they send.
 */
class SaveNetworkDeviceRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $user = $this->user();

        if (! $user->roleName->isSuperAdmin()) {
            $this->merge(['branch_id' => $user->branchId]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $branchId = $this->integer('branch_id');

        return [
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            // A network method the device's branch can see (general or its own).
            'payment_method_id' => ['required', 'integer', Rule::exists('payment_methods', 'id')->where('is_network', true),
                new VisibleToBranch(PaymentMethod::class, $branchId)],
            'name' => ['required', 'string', 'max:100'],
            'number' => ['required', 'string', 'max:50', Rule::unique('network_devices', 'number')
                ->where('branch_id', $branchId)
                ->whereNull('deleted_at')
                ->ignore($this->route('networkDevice'))],
            'is_default' => ['boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['number.unique' => 'يوجد جهاز بهذا الرقم في الفرع.'];
    }
}
