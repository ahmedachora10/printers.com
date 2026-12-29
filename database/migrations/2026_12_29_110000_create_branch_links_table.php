<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 309 (the client's answer: option A) — the super admin says which branches may transfer to
 * each other; a branch without links is independent and shows to nobody. A link is kept in both
 * directions. Branches that already transferred to each other start linked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_links', function (Blueprint $table) {
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('linked_branch_id')->constrained('branches')->cascadeOnDelete();
            $table->primary(['branch_id', 'linked_branch_id']);
        });

        foreach (DB::table('stock_transfers')->distinct()->get(['from_branch_id', 'to_branch_id']) as $pair) {
            DB::table('branch_links')->insertOrIgnore([
                ['branch_id' => $pair->from_branch_id, 'linked_branch_id' => $pair->to_branch_id],
                ['branch_id' => $pair->to_branch_id, 'linked_branch_id' => $pair->from_branch_id],
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_links');
    }
};
