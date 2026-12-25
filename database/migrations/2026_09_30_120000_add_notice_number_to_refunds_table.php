<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 150 — the printed "refund note" number: CN-{branch}-{sequence} in the style of invoice
 * numbers. Earlier refunds are numbered here in their creation order within each branch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->string('notice_number', 30)->nullable()->unique()->after('id');
        });

        $seq = [];
        DB::table('refunds')->orderBy('id')->select(['id', 'branch_id'])->each(function ($row) use (&$seq) {
            $seq[$row->branch_id] = ($seq[$row->branch_id] ?? 0) + 1;
            DB::table('refunds')->where('id', $row->id)
                ->update(['notice_number' => sprintf('CN-%03d-%05d', $row->branch_id, $seq[$row->branch_id])]);
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->string('notice_number', 30)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropUnique(['notice_number']);
            $table->dropColumn('notice_number');
        });
    }
};
