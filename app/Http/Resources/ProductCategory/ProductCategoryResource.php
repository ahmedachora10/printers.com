<?php

namespace App\Http\Resources\ProductCategory;

use App\Models\ProductCategory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProductCategory
 */
class ProductCategoryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'isActive' => $this->is_active,
            // Task 237: empty = a general category.
            'branches' => $this->whenLoaded('branches', fn () => $this->branches->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values()),
            // Task 262(b): the branches it was stopped in.
            'stoppedBranchIds' => $this->whenLoaded('stoppedBranches', fn () => $this->stoppedBranches->modelKeys()),
            'canEdit' => $request->user()?->can('update', $this->resource) ?? false,
        ];
    }
}
