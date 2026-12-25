<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 93 — "creating several delivery price zones by distance or area".
 *
 * Two kinds in one table with a `type` column (see `DeliveryZoneTypeEnum`):
 *
 *  - District: name='Al Narjis district', from_km=null, to_km=null, price=25
 *  - Distance: name='From 0 to 5 km', from_km=0, to_km=5, price=20
 *  - Open:     name='More than 20 km', from_km=20, to_km=null, price=60
 *
 * `from_km`/`to_km` are nullable because a district row measures no distance at all, and because
 * the last zone is open by nature. Validation requires `from_km` for distance rows and empties both
 * for district rows, so no half-defined row is stored.
 *
 * `branch_id` is mandatory: each branch has its own zones and prices, by the client's explicit
 * decision.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('type')->default('distance');
            $table->string('name');
            $table->decimal('from_km', 8, 2)->nullable();
            $table->decimal('to_km', 8, 2)->nullable();
            $table->decimal('price', 12, 2)->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['name', 'branch_id']);
            // The POS picker reads in this order: the branch's active zones, sorted.
            $table->index(['branch_id', 'is_active', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_zones');
    }
};
