<?php

use App\Enums\ProductPermissionEnum;
use App\Enums\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Task 312 — the "products manager" role and the permissions granted to each one. Written here like
 * the auditor's: `app:deploy` runs migrate, not seed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $stamps = ['created_at' => now(), 'updated_at' => now()];

        DB::table('roles')->insertOrIgnore([
            'name' => Roles::PRODUCTS_MANAGER->value,
            'display_name' => Roles::PRODUCTS_MANAGER->label(),
            'description' => 'منتجات الفرع، وما يمنحه مدير النظام من صلاحيات المخزون',
            ...$stamps,
        ]);

        foreach (ProductPermissionEnum::cases() as $permission) {
            DB::table('permissions')->insertOrIgnore(['name' => $permission->value, 'display_name' => $permission->label(), ...$stamps]);
        }
    }

    public function down(): void
    {
        // The permissions stay: two of them are older than this migration.
        DB::table('roles')->where('name', Roles::PRODUCTS_MANAGER->value)->delete();
    }
};
