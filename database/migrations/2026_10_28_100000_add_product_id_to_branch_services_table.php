<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A product sold as a service: the branch service linked to it — one per product. The price,
     * cost and status are read from it, and stock is drawn through the material row like any
     * service.
     */
    public function up(): void
    {
        Schema::table('branch_services', function (Blueprint $table) {
            $table->foreignId('product_id')->nullable()->unique()->after('service_template_id')
                ->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('branch_services', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_id');
        });
    }
};
