<?php

namespace App\Http\Requests\AccountReconciliation;

use App\Models\AccountReconciliation;
use App\Models\CardType;
use App\Rules\VisibleToBranch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Task 121 — the network device balances of one day and branch: the only manual entry in the
 * reconciliation.
 */
class StoreAccountReconciliationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', AccountReconciliation::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isSuper = $this->user()->roleName->isSuperAdmin();

        return [
            'branch' => [Rule::excludeIf(! $isSuper), 'required', 'integer', 'exists:branches,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'devices' => ['present', 'array'],
            // Task 146: a non-deleted device of the reconciliation's branch + a non-deleted card
            // type; the payment method is derived from the device.
            'devices.*.network_device_id' => ['required', 'integer', Rule::exists('network_devices', 'id')
                ->where('branch_id', $this->branchId())
                ->whereNull('deleted_at')],
            // Task 243: a type the reconciliation's branch can see.
            'devices.*.card_type_id' => ['required', 'integer', new VisibleToBranch(CardType::class, $this->branchId() ?? 0)],
            'devices.*.amount' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** Anyone but a super admin is pinned to their own branch whatever they send. */
    public function branchId(): ?int
    {
        return $this->user()->roleName->isSuperAdmin() ? $this->integer('branch') ?: null : $this->user()->branchId;
    }
}
