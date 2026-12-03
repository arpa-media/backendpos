<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** I09: retire Create on SPV Data Squad only. Never change HR Squad permissions. */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('access_menus') || ! Schema::hasTable('access_role_menu_permissions')) {
            throw new RuntimeException('ERP V8 I09 membutuhkan tabel Access Matrix.');
        }
        DB::transaction(function (): void {
            $menu = DB::table('access_menus')->where('code', 'spv-v4-i11-data-squad')->first();
            if (! $menu) {
                throw new RuntimeException('Menu SPV Data Squad belum terdaftar. Jalankan migration V4 I11 terlebih dahulu.');
            }
            // Do not revoke View or change other menu/portal permissions.
            DB::table('access_menus')->where('id', $menu->id)->update([
                'permission_create' => null,
                'updated_at' => now(),
            ]);
            // Covers base role and level-specific overrides alike, without deleting a row.
            DB::table('access_role_menu_permissions')->where('menu_id', $menu->id)->update([
                'can_create' => false,
                'updated_at' => now(),
            ]);
        });
    }

    public function down(): void
    {
        // Deliberately no automatic re-grant: a rollback must never reopen SPV create.
        // Restore access only after a separately reviewed authorization change.
    }
};
