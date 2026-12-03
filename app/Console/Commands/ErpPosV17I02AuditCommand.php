<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** No writes; run after migration to verify safe-deny and assignment shape. */
final class ErpPosV17I02AuditCommand extends Command
{
    protected $signature = 'erp-pos-v17:i02-audit {--strict : Treat warnings as failure}';
    protected $description = 'V17-I02: audit Chamber Role/Executive Level/Matrix and assignments (read only)';

    public function handle(): int
    {
        $errors=0; $warnings=0;
        foreach (['access_roles','access_levels','roles','permissions','access_menus',
            'v17_user_company_memberships','v17_user_company_chambers',
            'v17_company_chamber_assignment_audits'] as $table) {
            if (!Schema::hasTable($table)) { $this->error("MISSING table: {$table}"); $errors++; }
        }
        if ($errors) return self::FAILURE;
        foreach (['OPERASIONAL','HUMAN_RESOURCE','FINANCE','GENERAL_AFFAIR','PURCHASING','BRAND','EXECUTIVE'] as $code) {
            $role=DB::table('access_roles')->where('code',$code)->first(['id','is_active','spatie_role_name']);
            if (!$role || !$role->is_active) { $this->error("Missing/inactive Access Role: {$code}"); $errors++; continue; }
            if (!$role->spatie_role_name || !DB::table('roles')->where('name',$role->spatie_role_name)->exists()) {
                $this->warn("Role {$code} has no matching Spatie role. Check older role mapping."); $warnings++;
            } else { $this->info("PASS role {$code} => {$role->spatie_role_name}"); }
            $baseGrants=DB::table('access_role_menu_permissions')->where('access_role_id',$role->id)->whereNull('access_level_id')
                ->where(function($q) { $q->where('can_view',true)->orWhere('can_create',true)->orWhere('can_edit',true)->orWhere('can_delete',true); })->count();
            if ($baseGrants > 0) { $this->warn("Role {$code}: {$baseGrants} explicit base grants exist; verify Access Matrix."); $warnings++; }
        }
        if (!DB::table('access_levels')->where('code','EXECUTIVE')->where('is_active',true)->exists()) {
            $this->error('EXECUTIVE Access Level missing/inactive'); $errors++;
        } else { $this->info('PASS EXECUTIVE level exists (not an approval grant)'); }
        foreach (['v17-chamber-assignment','v17-chamber-approval'] as $code) {
            if (!DB::table('access_menus')->where('code',$code)->exists()) {
                $this->error("Missing access menu: {$code}");$errors++;
            }
        }
        $bad = DB::table('v17_user_company_chambers as uc')
            ->join('access_roles as ar','ar.id','=','uc.access_role_id')
            ->whereColumn('ar.code','!=','uc.chamber_code')->count();
        if ($bad) { $this->error("{$bad} Chamber assignments have mismatched role codes");$errors++; }
        $warehouseChambers = DB::table('v17_user_company_chambers as uc')
            ->join('v17_user_company_memberships as m','m.id','=','uc.membership_id')
            ->where('m.company_code','APB')->where('uc.is_active',true)->count();
        if ($warehouseChambers) { $this->error("{$warehouseChambers} APB memberships have active TKJ chambers");$errors++; }
        $this->line("V17-I02 audit: errors={$errors}; warnings={$warnings}");
        return $errors || ($warnings && $this->option('strict')) ? self::FAILURE : self::SUCCESS;
    }
}
