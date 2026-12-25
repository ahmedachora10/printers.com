<?php

namespace App\Http\Resources\PaymentMethod;

use App\Models\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PaymentMethod
 */
class PaymentMethodResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'isActive' => $this->is_active,
            'requiresAttachment' => $this->requires_attachment,
            // Task 97: the sales report subtracts expenses from these methods alone.
            'isCash' => $this->is_cash,
            'isNetwork' => $this->is_network,
            // Task 242: the method's branches — empty = general, inherited by every branch.
            'branches' => $this->whenLoaded('branches', fn () => $this->branches->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values()),
            // May the current user edit it? The UI hides the buttons they are not entitled to.
            'canEdit' => $request->user()?->can('update', $this->resource) ?? false,
        ];
    }
}
