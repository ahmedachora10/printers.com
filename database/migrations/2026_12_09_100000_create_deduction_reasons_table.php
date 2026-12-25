<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 253: deduction reasons are a list that can be added to instead of a closed enum (Task 74).
 * The four old ones are seeded, the deductions move to them by id, and then the `reason` column is
 * dropped.
 */
return new class extends Migration
{
    /** The old values ⇒ their names — as they were in DeductionReasonEnum. */
    private const LEGACY = [
        'performance' => 'قصور في الأداء',
        'execution_error' => 'أخطاء في تنفيذ العمل',
        'non_compliance' => 'عدم الالتزام بالمهام والتعليمات',
        'other' => 'حالات أخرى',
    ];

    public function up(): void
    {
        Schema::create('deduction_reasons', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->timestamps();
        });

        Schema::table('employee_deductions', function (Blueprint $table) {
            $table->foreignId('deduction_reason_id')->nullable()->after('amount')->constrained('deduction_reasons');
        });

        foreach (self::LEGACY as $code => $name) {
            $id = DB::table('deduction_reasons')->insertGetId([
                'name' => $name,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('employee_deductions')->where('reason', $code)->update(['deduction_reason_id' => $id]);
        }

        Schema::table('employee_deductions', function (Blueprint $table) {
            $table->dropColumn('reason');
        });
    }

    public function down(): void
    {
        Schema::table('employee_deductions', function (Blueprint $table) {
            $table->string('reason', 50)->default('other')->after('amount');
        });

        foreach (self::LEGACY as $code => $name) {
            $id = DB::table('deduction_reasons')->where('name', $name)->value('id');
            DB::table('employee_deductions')->where('deduction_reason_id', $id)->update(['reason' => $code]);
        }

        Schema::table('employee_deductions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deduction_reason_id');
        });
        Schema::dropIfExists('deduction_reasons');
    }
};
