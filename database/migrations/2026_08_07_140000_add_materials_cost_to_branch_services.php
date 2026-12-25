<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The service's default materials cost: what the center consumes to carry it out (paper, vinyl,
 * ink…). The amount is per unit, and is filled in automatically in the POS, where it stays
 * editable. It has nothing to do with is_tahazir — that is a commission classification that deducts
 * nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_services', function (Blueprint $table) {
            $table->boolean('has_materials')->default(false)->after('is_tahazir');
            $table->decimal('materials_cost', 12, 2)->default(0)->after('has_materials');
        });
    }

    public function down(): void
    {
        Schema::table('branch_services', function (Blueprint $table) {
            $table->dropColumn(['has_materials', 'materials_cost']);
        });
    }
};
