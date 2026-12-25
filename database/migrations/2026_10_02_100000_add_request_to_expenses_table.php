<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Task 157 — an employee's expense request. A non-empty requested_by = a request, not counted
     * until the accountant accepts it (accepted_at). Acceptance is not approval (approved_at, a
     * lock for managers).
     */
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('requested_by')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable()->after('requested_by');
            $table->foreignId('accepted_by')->nullable()->after('accepted_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('accepted_by');
            $table->dropColumn('accepted_at');
            $table->dropConstrainedForeignId('requested_by');
        });
    }
};
