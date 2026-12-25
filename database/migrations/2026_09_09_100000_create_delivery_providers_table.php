<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 93 — "keeping the data of drivers and delivery companies and choosing them from a ready
 * list".
 *
 * An independent entity, not a system user: most drivers and delivery companies have no account,
 * and tying them to `users` would have forced creating accounts that are never used or signed in
 * to.
 *
 * `branch_id` is **mandatory**: the client settled that each branch has its own drivers and prices,
 * so there are no general rows and no inheritance between branches — unlike `payment_methods`,
 * where a general row is allowed (Task 59).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_providers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('type')->default('driver');
            $table->string('phone')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            // Two branches may give their drivers the same name; a single branch may not repeat a
            // name, or the POS picker becomes ambiguous.
            $table->unique(['name', 'branch_id']);
            $table->index(['branch_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_providers');
    }
};
