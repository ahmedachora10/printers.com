<?php

namespace App\Actions\ProductCategory;

use App\Models\ProductCategory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class UpdateProductCategoryAction
{
    /** @param array<string, mixed> $data */
    public function handle(ProductCategory $productCategory, array $data): ProductCategory
    {
        DB::transaction(function () use ($productCategory, $data) {
            $productCategory->update(array_filter(Arr::except($data, ['branch_ids', 'stopped_branch_ids']), fn ($value) => $value !== null));

            // Task 237: [] = general; the status toggle does not send branch_ids, so it leaves them
            // alone.
            if (array_key_exists('branch_ids', $data)) {
                $productCategory->branches()->sync($data['branch_ids']);
            }

            if (array_key_exists('stopped_branch_ids', $data)) {
                $productCategory->stoppedBranches()->sync($data['stopped_branch_ids']);
            }
        });

        return $productCategory->fresh();
    }
}
