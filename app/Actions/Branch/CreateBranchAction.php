<?php

namespace App\Actions\Branch;

use App\Models\Branch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class CreateBranchAction
{
    /** @param array<string, mixed> $data */
    public function handle(array $data): Branch
    {
        return DB::transaction(function () use ($data) {
            /** @var UploadedFile|null $logo */
            $logo = Arr::pull($data, 'logo');

            $links = Arr::pull($data, 'linked_branch_ids');

            $branch = Branch::create($data);
            $links !== null && $branch->syncLinks($links);

            if ($logo) {
                $branch->addMedia($logo)->toMediaCollection('logo');
            }

            return $branch;
        });
    }
}
