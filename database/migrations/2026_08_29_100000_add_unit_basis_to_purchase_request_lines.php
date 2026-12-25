<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 67: an internal purchase request line's quantity follows the product's unit — a piece or a
 * square meter.
 *
 * Migration 2026_08_20_100000 turned all stock quantities into `DECIMAL(12,2)` and skipped internal
 * purchase requests alone (they preceded it by two weeks), so `qty` stayed an integer that silently
 * cut "7.1 m²" to 7. Here the type is widened, and `is_sqm` is captured as **a snapshot** at
 * request time rather than read live from the product: the product's classification may change
 * later, and an old request stays readable in the unit it was written in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_request_lines', function (Blueprint $table) {
            $table->decimal('qty', 12, 2)->change();
            $table->boolean('is_sqm')->default(false)->after('qty');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_request_lines', function (Blueprint $table) {
            $table->dropColumn('is_sqm');
            $table->integer('qty')->change();
        });
    }
};
