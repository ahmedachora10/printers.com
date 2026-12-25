<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Points expiring through customer inactivity: the number of months which, passing without any
 * purchase, zero their points balance. NULL = no expiry, which is how the system was, so no one's
 * balance changes merely by upgrading.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_config', function (Blueprint $table) {
            $table->unsignedSmallInteger('expiry_months')->nullable()->after('min_redemption_points');
        });
    }

    public function down(): void
    {
        Schema::table('loyalty_config', function (Blueprint $table) {
            $table->dropColumn('expiry_months');
        });
    }
};
