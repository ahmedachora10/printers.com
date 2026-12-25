<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 93 — "the ability to set and save the customer's location or address **and link it to the
 * delivery distance**".
 *
 * An address book rather than a single field on `customers`, for three reasons:
 *
 *  1. `delivery_zone_id` on the address itself is what literally achieves "linking it to the
 *     delivery distance": choosing "the company warehouse" fills the zone and price at once, with
 *     no distance guessed on every invoice.
 *  2. A single auto-updated field would have overwritten the home address at the first delivery to
 *     the office. The book adds and does not replace.
 *  3. `corporate` customers have several branches by nature, and a single field does not serve
 *     them.
 *
 * The text snapshot of the address stays on the invoice: editing the book later does not change an
 * invoice already printed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            // "Home", "Office", "Al Malqa branch" — what the cashier tells it by in the picker.
            $table->string('label')->nullable();
            $table->text('address');
            $table->string('location_url', 2048)->nullable();
            $table->foreignId('delivery_zone_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['customer_id', 'is_default']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_addresses');
    }
};
