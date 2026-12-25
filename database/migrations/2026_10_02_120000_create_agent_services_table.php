<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Task 153: the commission owner's (agent's) commission per branch service, set by the branch
     * manager or the super admin. The row's existence locks the value for the employee in the POS;
     * its absence leaves it for them to type by hand, as before this task.
     */
    public function up(): void
    {
        Schema::create('agent_services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('branch_service_id')->constrained('branch_services')->cascadeOnDelete();
            // LineAgentCommissionTypeEnum: percentage | fixed | per_sqm
            $table->string('commission_type', 20);
            $table->decimal('commission_value', 12, 2);
            $table->timestamps();

            $table->unique(['agent_id', 'branch_service_id']);
            $table->index('branch_service_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_services');
    }
};
