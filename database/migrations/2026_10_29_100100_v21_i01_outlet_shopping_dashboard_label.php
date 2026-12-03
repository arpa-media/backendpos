<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** V21-I01: rename the existing Outlet Shopping dashboard sidebar item only. */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('access_menus')) {
            return;
        }

        DB::table('access_menus')
            ->where('code', 'v20-outlet-shopping-dashboard')
            ->where('path', '/portal/outlet-shopping/dashboard')
            ->where('name', 'Outlet Shopping')
            ->update(['name' => 'Dashboard', 'updated_at' => now()]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('access_menus')) {
            return;
        }

        DB::table('access_menus')
            ->where('code', 'v20-outlet-shopping-dashboard')
            ->where('path', '/portal/outlet-shopping/dashboard')
            ->where('name', 'Dashboard')
            ->update(['name' => 'Outlet Shopping', 'updated_at' => now()]);
    }
};
