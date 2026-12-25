<?php

namespace App\Actions\ServiceTemplate;

use App\Models\ServiceTemplate;
use Illuminate\Support\Facades\DB;

class ReorderServiceTemplatesAction
{
    /**
     * Task 82: reorders the submitted templates within their own positions in the overall order.
     *
     * The table is paginated by fifteen rows, so what arrives is the order of one page, not all of
     * them. That is why values 1..n are not written for the submitted rows alone — they would
     * collide with the order of the other pages — but the submitted rows' **positions** are
     * reserved from the overall sequence and filled in the new order, and the whole table is
     * renumbered consecutively. That alone cleans up the equal zeros every new template starts
     * with.
     *
     * @param  list<int>  $ids  Row ids in their new order
     */
    public function handle(array $ids): void
    {
        DB::transaction(function () use ($ids) {
            $all = ServiceTemplate::query()->ordered()->pluck('id')->all();

            // The submitted rows' positions in the overall sequence — filled in the new order.
            $slots = [];
            foreach ($all as $position => $id) {
                if (in_array($id, $ids, true)) {
                    $slots[] = $position;
                }
            }

            foreach ($slots as $index => $position) {
                $all[$position] = $ids[$index];
            }

            foreach ($all as $position => $id) {
                ServiceTemplate::query()->whereKey($id)->update(['sort_order' => $position + 1]);
            }
        });
    }
}
