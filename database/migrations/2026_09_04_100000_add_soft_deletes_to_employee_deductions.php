<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client notes: "the ability to delete deductions".
 *
 * A deduction is not a published figure like a commission row or a paid bonus — no one reads it
 * outside its screen, and no invoice is built on it. So when it is recorded by mistake, cancelling
 * with a reversing entry doubles the lines in a statement the employee themselves reads, to no
 * benefit.
 *
 * So deletion here is `SoftDeletes`: the row disappears from every view and total, and stays in the
 * database as a trace for review. Still no editing: the row is not rewritten, only cancelled whole.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_deductions', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('employee_deductions', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
