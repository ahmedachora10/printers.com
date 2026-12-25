<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The product's master card (client answers, 10 December): what a product shares between branches —
 * name, SKU, category, unit, images, description and variants — is edited by the super admin. The
 * `products` row stays the branch's copy with all its foreign keys; the branch owns its price,
 * minimum, active state and balance in it, and the shared fields are written on it from the card.
 *
 * `product_master_id` stays nullable: existing rows are gathered into cards by the
 * `inventory:build-masters` command after reviewing its report, and each new row takes its card on
 * creation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_masters', function (Blueprint $table) {
            $table->id();
            // A variant (color/size) is a card with its own SKU and balance, gathered by its
            // parent.
            $table->foreignId('variant_of_id')->nullable()->constrained('product_masters')->nullOnDelete();
            $table->string('name');
            // The normalized name (App\Support\ArabicName) — the key that prevents duplicates.
            $table->string('name_key')->index();
            $table->string('sku', 100)->nullable()->unique();
            $table->string('barcode', 100)->nullable()->index();
            $table->foreignId('category_id')->constrained('product_categories');
            $table->foreignId('unit_id')->constrained('product_units');
            $table->string('pricing_type', 10)->default('unit');
            $table->foreignId('purchase_unit_id')->nullable()->constrained('product_units')->nullOnDelete();
            $table->decimal('purchase_unit_factor', 12, 4)->nullable();
            $table->text('description')->nullable();
            $table->string('color', 50)->nullable();
            $table->string('size', 50)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('product_master_id')->nullable()->after('id')->constrained('product_masters');
            $table->unique(['product_master_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['product_master_id']);
            $table->dropUnique(['product_master_id', 'branch_id']);
            $table->dropColumn('product_master_id');
        });

        Schema::dropIfExists('product_masters');
    }
};
