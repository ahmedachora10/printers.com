<?php

namespace App\Actions\Branch;

use App\Models\Branch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class UpdateBranchAction
{
    /** @param array<string, mixed> $data */
    public function handle(Branch $branch, array $data): Branch
    {
        return DB::transaction(function () use ($branch, $data) {
            /** @var UploadedFile|null $logo */
            $logo = Arr::pull($data, 'logo');

            // Absent (the status toggle, a new owner) = the links stay.
            $links = Arr::pull($data, 'linked_branch_ids');

            $branch->update($data);
            $links !== null && $branch->syncLinks($links);

            if ($logo) {
                $branch->clearMediaCollection('logo');
                $branch->addMedia($logo)->toMediaCollection('logo');
            }

            return $branch->fresh();
        });
    }
}
