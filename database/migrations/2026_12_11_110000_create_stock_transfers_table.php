<?php

use App\Enums\StockMovementTypeEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transfers between branches (answers of 10 December): requested by the receiving branch, approved
 * and handed over by the sender (so it leaves their stock and becomes "in transit"), then the
 * receiver approves what actually arrived and it enters their stock — and what is short is recorded
 * as waste with its reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('transfer_number')->unique();
            $table->foreignId('from_branch_id')->constrained('branches');
            $table->foreignId('to_branch_id')->constrained('branches');
            $table->string('status', 20)->default('requested')->index();
            $table->text('notes')->nullable();
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('shipped_by')->nullable()->constrained('users');
            $table->timestamp('shipped_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users');
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users');
            $table->timestamp('received_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_transfer_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_master_id')->constrained('product_masters');
            $table->foreignId('from_product_id')->constrained('products');
            // The receiver's row is determined (or created by linking the card) on receipt.
            $table->foreignId('to_product_id')->nullable()->constrained('products');
            $table->decimal('requested_qty', 12, 2);
            $table->decimal('shipped_qty', 12, 2)->nullable();
            $table->decimal('received_qty', 12, 2)->nullable();
            $table->decimal('lost_qty', 12, 2)->default(0);
            $table->decimal('unit_cost', 12, 2)->nullable();
            $table->text('note')->nullable();
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->enum('type', StockMovementTypeEnum::all())->change();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_lines');
        Schema::dropIfExists('stock_transfers');
    }
};
