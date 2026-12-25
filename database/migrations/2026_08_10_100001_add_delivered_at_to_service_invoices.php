<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The work's actual delivery to the customer (Task 31) — as opposed to `delivery_at`, which is only
 * the expected date. The `delivered_at` stamp is what turns the delivery date column's status to
 * "work delivered", and `delivered_by` keeps who delivered it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_invoices', function (Blueprint $table) {
            $table->timestamp('delivered_at')->nullable()->after('delivery_at');
            $table->foreignId('delivered_by')->nullable()->after('delivered_at')
                ->constrained('users')->nullOnDelete();
            // The invoice list is filtered by "delivered", and the reminder command skips delivered
            // ones.
            $table->index('delivered_at');
        });
    }

    public function down(): void
    {
        Schema::table('service_invoices', function (Blueprint $table) {
            $table->dropIndex(['delivered_at']);
            $table->dropConstrainedForeignId('delivered_by');
            $table->dropColumn('delivered_at');
        });
    }
};
