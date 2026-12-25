<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 243 — a card type for one branch or several. No rows = general; existing types stay general
 * until the super admin restricts them by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_card_type', function (Blueprint $table) {
            $table->foreignId('card_type_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->primary(['card_type_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_card_type');
    }
};
