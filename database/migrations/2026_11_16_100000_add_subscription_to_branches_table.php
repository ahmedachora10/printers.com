<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 228: the branch's subscription. All three null = a branch with no subscription set (no
 * counter and no restrictions). The duration (one year/two years) is not stored — it only fills the
 * end date in the form.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->date('subscription_starts_at')->nullable()->after('vat_rate_override');
            $table->date('subscription_ends_at')->nullable()->after('subscription_starts_at');
            $table->date('subscription_grace_until')->nullable()->after('subscription_ends_at');
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['subscription_starts_at', 'subscription_ends_at', 'subscription_grace_until']);
        });
    }
};
