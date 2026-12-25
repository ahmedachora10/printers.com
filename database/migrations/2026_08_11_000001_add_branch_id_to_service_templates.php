<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 45: the branch manager adds a new service without going back to the admin.
 *
 * A template now has an owner: `branch_id = NULL` is a general service every branch sees (as all
 * existing services are, so no data is affected), and a filled `branch_id` is a service a branch
 * manager created, so it appears only in their branch and to the super admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_templates', function (Blueprint $table) {
            $table->foreignId('branch_id')
                ->nullable()
                ->after('id')
                ->constrained('branches')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('service_templates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('branch_id');
        });
    }
};
