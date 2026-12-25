<?php

use App\Enums\StockMovementTypeEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Task 276: the "damaged / waste" movement type (damage_out). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->enum('type', StockMovementTypeEnum::all())->change();
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->enum('type', array_values(array_diff(StockMovementTypeEnum::all(), [StockMovementTypeEnum::DAMAGE_OUT->value])))->change();
        });
    }
};
