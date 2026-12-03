<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Validate I06's catalogue without changing production data. */
final class ErpPosV17I06AuditCommand extends Command
{
    protected $signature = 'erp-pos-v17:i06-audit';
    protected $description = 'Read-only audit of I06 Chamber routing and Access Matrix catalogue';

    public function handle(): int
    {
        $missing = [];
        foreach (['access_portals', 'access_menus', 'permissions', 'v17_chambers',
            'v17_user_company_memberships', 'v17_user_company_chambers'] as $table) {
            if (! Schema::hasTable($table)) $missing[] = 'table:'.$table;
        }
        if ($missing) {
            $this->error('V17-I06 prerequisite missing: '.implode(', ', $missing));
            return self::FAILURE;
        }
        $neededPortals = ['v17-navigation', 'v17-brand'];
        foreach ($neededPortals as $portal) {
            if (! DB::table('access_portals')->where('code', $portal)->where('is_active', true)->exists()) {
                $missing[] = 'portal:'.$portal;
            }
        }
        foreach (['v17-company-picker', 'v17-tkj-chambers', 'v17-chamber-portals', 'v17-brand-portal'] as $menu) {
            if (! DB::table('access_menus')->where('code', $menu)->where('is_active', true)->exists()) {
                $missing[] = 'menu:'.$menu;
            }
        }
        foreach (['OPERASIONAL','HUMAN_RESOURCE','FINANCE','GENERAL_AFFAIR','PURCHASING','BRAND','EXECUTIVE'] as $chamber) {
            if (! DB::table('v17_chambers')->where('code', $chamber)->exists()) {
                $missing[] = 'chamber:'.$chamber;
            }
        }
        foreach (['v17.chamber_portals.view', 'v17.brand_portal.view'] as $permission) {
            if (! DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->exists()) {
                $missing[] = 'permission:'.$permission;
            }
        }
        $this->line('I06 corporate & chamber catalog check');
        $this->line('Active company memberships: '.DB::table('v17_user_company_memberships')->where('is_active', true)->count());
        $this->line('Active chamber assignments: '.DB::table('v17_user_company_chambers')->where('is_active', true)->count());
        if ($missing) {
            $this->error('FAIL: '.implode(', ', $missing));
            return self::FAILURE;
        }
        $this->info('PASS: I06 catalog registered, no permission grants implied.');
        $this->warn('Browser route, cross-PT ERP endpoint enforcement and Vue build require separate UAT.');
        return self::SUCCESS;
    }
}
