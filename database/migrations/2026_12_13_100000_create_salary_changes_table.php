<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Task 257: the salary is a record with an effective month instead of a column that gets replaced —
 * each past month's salary stays as it was. The current salary is moved as one row effective from
 * the hiring month (or from the beginning if not recorded), and `users.salary` is then dropped, so
 * there are not two sources for the salary.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->decimal('salary', 12, 2);
            // Always the first of the month.
            $table->date('effective_from');
            $table->timestamps();
            $table->unique(['user_id', 'effective_from']);
        });

        DB::table('users')->where('salary', '>', 0)->orderBy('id')->get(['id', 'salary', 'joined_date'])
            ->each(fn ($user) => DB::table('salary_changes')->insert([
                'user_id' => $user->id,
                'salary' => $user->salary,
                'effective_from' => $user->joined_date ? substr((string) $user->joined_date, 0, 7).'-01' : '2000-01-01',
                'created_at' => now(),
                'updated_at' => now(),
            ]));

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('salary');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->decimal('salary', 12, 2)->default(0)->after('branch_id');
        });

        // The last salary in effect today.
        DB::table('salary_changes')->where('effective_from', '<=', now()->toDateString())
            ->orderBy('effective_from')->get(['user_id', 'salary'])
            ->each(fn ($row) => DB::table('users')->where('id', $row->user_id)->update(['salary' => $row->salary]));

        Schema::dropIfExists('salary_changes');
    }
};
