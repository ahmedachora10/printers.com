<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 146 — network devices (per branch, one default) and card types (a general list).
 *
 * A reconciliation balancing row became "device + card type + amount". Old rows keep device_label
 * as text, with the two new columns null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('network_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained();
            // The "network" payment method the device collects through — copied to the
            // reconciliation row.
            $table->foreignId('payment_method_id')->constrained();
            $table->string('name', 100);
            $table->string('number', 50);
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('card_types', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->timestamps();
            $table->softDeletes();
        });

        DB::table('card_types')->insert(array_map(
            fn ($name) => ['name' => $name, 'created_at' => now(), 'updated_at' => now()],
            ['مدى', 'فيزا', 'ماستر كارد'],
        ));

        Schema::table('account_reconciliation_devices', function (Blueprint $table) {
            $table->foreignId('network_device_id')->nullable()->after('payment_method_id')->constrained();
            $table->foreignId('card_type_id')->nullable()->after('network_device_id')->constrained();
        });
    }

    public function down(): void
    {
        Schema::table('account_reconciliation_devices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('card_type_id');
            $table->dropConstrainedForeignId('network_device_id');
        });

        Schema::dropIfExists('card_types');
        Schema::dropIfExists('network_devices');
    }
};
