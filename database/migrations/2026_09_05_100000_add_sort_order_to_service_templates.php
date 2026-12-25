<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Task 82: a manual order for service templates along the lines of `sort_order` in the service
     * catalogue (M19). The initial fill follows the current name order, so that not all rows start
     * equal at zero and the order stays random until the first manual reordering.
     */
    public function up(): void
    {
        Schema::table('service_templates', function (Blueprint $table) {
            $table->unsignedInteger('sort_order')->default(0)->after('description')->index();
        });

        $order = 0;
        foreach (DB::table('service_templates')->orderBy('name')->pluck('id') as $id) {
            DB::table('service_templates')->where('id', $id)->update(['sort_order' => ++$order]);
        }
    }

    public function down(): void
    {
        Schema::table('service_templates', function (Blueprint $table) {
            $table->dropIndex(['sort_order']);
            $table->dropColumn('sort_order');
        });
    }
};
