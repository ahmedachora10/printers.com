<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client answers (question 5): the employee's commission as a fixed amount per unit instead of a
 * percentage — and the line keeps its snapshot, so a recalculation (an extra discount, an edit)
 * knows it is fixed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_services', function (Blueprint $table) {
            // null = a percentage (commission_override_pct); a value = a fixed amount per unit.
            $table->decimal('commission_amount', 12, 2)->nullable()->after('commission_override_pct');
        });

        Schema::table('service_invoice_lines', function (Blueprint $table) {
            $table->decimal('commission_fixed', 12, 2)->nullable()->after('commission_pct');
        });
    }

    public function down(): void
    {
        Schema::table('service_invoice_lines', fn (Blueprint $table) => $table->dropColumn('commission_fixed'));
        Schema::table('user_services', fn (Blueprint $table) => $table->dropColumn('commission_amount'));
    }
};
