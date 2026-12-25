<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Task 125 — the "auditor" role. `app:deploy` runs migrate, not seed, so the row is written here,
 * and the seeder repeats it with firstOrCreate for fresh databases.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('roles')->insertOrIgnore([
            'name' => 'auditor',
            'display_name' => 'مراجع الحسابات',
            'description' => 'الاطلاع على مبيعات الفرع وتقاريره دون أي تعديل',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('roles')->where('name', 'auditor')->delete();
    }
};
