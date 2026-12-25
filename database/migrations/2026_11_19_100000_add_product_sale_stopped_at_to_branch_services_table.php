<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "Stop selling as a service": the service linked to the product is not deleted — its old
     * invoices and commissions point to it — but is stamped as stopped, and converting again clears
     * the stamp.
     */
    public function up(): void
    {
        Schema::table('branch_services', function (Blueprint $table) {
            $table->timestamp('product_sale_stopped_at')->nullable()->after('product_id');
        });
    }

    public function down(): void
    {
        Schema::table('branch_services', function (Blueprint $table) {
            $table->dropColumn('product_sale_stopped_at');
        });
    }
};
