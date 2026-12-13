<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * تاسك 257: الراتب سجلٌّ بشهر سريان بدل عمودٍ يُستبدل — راتب كل شهرٍ مضى يبقى
 * كما كان. يُنقل الراتب الحالي صفّاً واحداً يسري من شهر التعيين (أو من البداية
 * إن لم يُسجَّل)، ثم يُحذف `users.salary` فلا يبقى مصدران للراتب.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->decimal('salary', 12, 2);
            // أول الشهر دائماً.
            $table->date('effective_from');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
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

        // آخر راتبٍ سارٍ اليوم.
        DB::table('salary_changes')->where('effective_from', '<=', now()->toDateString())
            ->orderBy('effective_from')->get(['user_id', 'salary'])
            ->each(fn ($row) => DB::table('users')->where('id', $row->user_id)->update(['salary' => $row->salary]));

        Schema::dropIfExists('salary_changes');
    }
};
