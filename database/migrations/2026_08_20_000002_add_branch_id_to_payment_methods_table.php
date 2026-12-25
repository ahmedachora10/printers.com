<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 59 — "if possible, control over adding and deleting payment methods".
 *
 * Payment methods have been entirely general since migration 2026_05_21_130001 dropped `branch_id`,
 * so adding and deleting were the super admin's alone: had they been granted to the branch manager,
 * they could have deleted a method another branch uses. The column comes back here **nullable**, on
 * Task 47's own rule: NULL = a general row every branch sees, and a value = a row owned by its
 * branch alone.
 *
 * All existing rows stay NULL, so no data and no invoice is affected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('id')->constrained()->nullOnDelete();
        });

        Schema::table('payment_methods', function (Blueprint $table) {
            // Uniqueness moves from the name alone to (name, branch), as Task 47 did with the
            // catalogue prices: two branches may both name their method "network", and a single
            // branch may not repeat a name. Repeating a general name within a branch is prevented
            // by the Form Request, not the constraint — the constraint does not see the general
            // NULL row.
            $table->dropUnique(['name']);
            $table->unique(['name', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropUnique(['name', 'branch_id']);
            $table->unique('name');
        });

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->dropColumn('branch_id');
        });
    }
};
