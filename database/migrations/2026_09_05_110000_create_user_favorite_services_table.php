<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Task 76: favorite services per employee, raised to the top of the POS list. A pure pivot
     * table without extra columns: the preference is present or absent, with no degrees.
     */
    public function up(): void
    {
        Schema::create('user_favorite_services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_service_id')->constrained('branch_services')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'branch_service_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_favorite_services');
    }
};
