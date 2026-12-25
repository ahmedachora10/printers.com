<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A waste percentage per material: printing always loses some to trimming and color setup, so what
 * is actually consumed from stock is more than the quantity computed from the dimensions. Zero by
 * default, so no material defined today changes its deduction until its percentage is set.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_service_materials', function (Blueprint $table) {
            $table->decimal('waste_pct', 5, 2)->default(0)->after('qty_per_unit');
        });
    }

    public function down(): void
    {
        Schema::table('branch_service_materials', function (Blueprint $table) {
            $table->dropColumn('waste_pct');
        });
    }
};
