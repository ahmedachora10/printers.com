<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Reports now count approved expenses alone, so every expense recorded before approval existed
     * counts as approved when it was recorded — otherwise the expenses of all past days would drop
     * out of the reports.
     */
    public function up(): void
    {
        DB::table('expenses')->whereNull('approved_at')->update(['approved_at' => DB::raw('created_at')]);
    }

    public function down(): void {}
};
