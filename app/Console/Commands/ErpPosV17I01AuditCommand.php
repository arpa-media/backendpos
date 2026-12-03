<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Non-mutating foundation readiness checks; safe to run during business hours. */
final class ErpPosV17I01AuditCommand extends Command
{
    protected $signature = 'erp-pos-v17:i01-audit {--strict : Return non-zero if warnings are present}';
    protected $description = 'V17-I01 audit: company/group/chamber registry, user scope and outlet mapping; read only';

    public function handle(): int
    {
        $errors = 0;
        $warnings = 0;
        $required = [
            'finance_companies', 'finance_outlet_company_mappings', 'outlets',
            'v17_business_groups', 'v17_business_group_companies',
            'v17_chambers', 'v17_group_chambers',
            'v17_user_company_memberships', 'v17_user_company_chambers',
            'access_roles', 'access_levels',
        ];
        foreach ($required as $table) {
            if (! Schema::hasTable($table)) {
                $this->error("MISSING table: {$table}");
                $errors++;
            }
        }
        if ($errors) {
            return self::FAILURE;
        }

        foreach (['BKJB' => 'TKJ', 'MDMF' => 'TKJ', 'APB' => 'WAREHOUSE'] as $code => $group) {
            $company = DB::table('finance_companies')->where('code', $code)->first(['is_active']);
            $mapped = DB::table('v17_business_group_companies')->where('company_code', $code)->value('group_code');
            if (! $company || ! $company->is_active || (string) $mapped !== $group) {
                $this->error("Company {$code} belum aktif atau registry bukan {$group}");
                $errors++;
            } else {
                $this->info("PASS {$code} => {$group}");
            }
        }
        $expected = ['OPERASIONAL', 'HUMAN_RESOURCE', 'FINANCE', 'GENERAL_AFFAIR', 'PURCHASING', 'BRAND', 'EXECUTIVE'];
        foreach ($expected as $code) {
            $present = DB::table('v17_chambers as c')
                ->join('v17_group_chambers as gc', 'gc.chamber_code', '=', 'c.code')
                ->where('c.code', $code)->where('c.is_active', true)->where('gc.group_code', 'TKJ')->exists();
            if (! $present) {
                $this->error("Chamber {$code} missing/inactive in TKJ");
                $errors++;
            }
        }
        $apbChambers = DB::table('v17_group_chambers')->where('group_code', 'WAREHOUSE')->count();
        if ($apbChambers) {
            $this->warn("APB has {$apbChambers} chamber entries; expected direct Warehouse launcher");
            $warnings++;
        }

        $today = now('Asia/Jakarta')->toDateString();
        $unmappedOutlets = DB::table('outlets as o')->where('o.is_active', true)
            ->whereNotExists(function ($q) use ($today): void {
                $q->selectRaw('1')->from('finance_outlet_company_mappings as m')
                    ->whereColumn('m.outlet_id', 'o.id')->where('m.is_active', true)
                    ->where(function ($q) use ($today): void { $q->whereNull('m.effective_from')->orWhereDate('m.effective_from', '<=', $today); })
                    ->where(function ($q) use ($today): void { $q->whereNull('m.effective_to')->orWhereDate('m.effective_to', '>=', $today); });
            })->count();
        if ($unmappedOutlets) {
            $this->warn("{$unmappedOutlets} active outlets do not have an effective PT mapping (can include non-store entities)");
            $warnings++;
        } else {
            $this->info('PASS all active outlets have effective company mapping');
        }
        $invalidPeriods = DB::table('v17_user_company_memberships')
            ->whereNotNull('effective_from')->whereNotNull('effective_to')
            ->whereColumn('effective_from', '>', 'effective_to')->count();
        if ($invalidPeriods) {
            $this->error("{$invalidPeriods} invalid membership date ranges");
            $errors++;
        }
        $invalidChamberLinks = DB::table('v17_user_company_chambers as uc')
            ->join('v17_user_company_memberships as m', 'm.id', '=', 'uc.membership_id')
            ->join('v17_business_group_companies as gc', 'gc.company_code', '=', 'm.company_code')
            ->whereNotExists(function ($q): void {
                $q->selectRaw('1')->from('v17_group_chambers as allowed')
                    ->whereColumn('allowed.group_code', 'gc.group_code')
                    ->whereColumn('allowed.chamber_code', 'uc.chamber_code');
            })->count();
        if ($invalidChamberLinks) {
            $this->error("{$invalidChamberLinks} user chamber rows do not belong to their company's group");
            $errors++;
        }
        $ambiguous = DB::table('v17_user_company_memberships')
            ->select('user_id', 'company_code')->groupBy('user_id', 'company_code')
            ->havingRaw('COUNT(*) > 1')->get()->count();
        if ($ambiguous) {
            $this->error("{$ambiguous} duplicate user/company memberships");
            $errors++;
        }
        $chamberUnstaffed = DB::table('v17_chambers as c')
            ->where('c.is_active', true)
            ->whereNotExists(function ($q): void {
                $q->selectRaw('1')->from('v17_user_company_chambers as uc')
                    ->whereColumn('uc.chamber_code', 'c.code')->where('uc.is_active', true);
            })->pluck('code')->all();
        if ($chamberUnstaffed) {
            $this->warn('Chambers not yet assigned: '.implode(', ', $chamberUnstaffed).' (expected until I02/I03)');
            $warnings++;
        }
        $executiveLevel = DB::table('access_levels')->where('code', 'EXECUTIVE')->exists();
        if (! $executiveLevel) {
            $this->line('PENDING: access_level EXECUTIVE is introduced in I02 (not a failure in I01).');
            $this->line('PENDING: per-PT Chamber Executive audit will be active once EXECUTIVE exists.');
        } else {
            $vacancies = [];
            foreach (['BKJB', 'MDMF'] as $companyCode) {
                foreach ($expected as $chamberCode) {
                    $hasExecutive = DB::table('v17_user_company_memberships as m')
                        ->join('v17_user_company_chambers as uc', 'uc.membership_id', '=', 'm.id')
                        ->join('access_roles as ar', 'ar.id', '=', 'uc.access_role_id')
                        ->join('access_levels as al', 'al.id', '=', 'uc.access_level_id')
                        ->where('m.company_code', $companyCode)->where('uc.chamber_code', $chamberCode)
                        ->where('ar.code', $chamberCode)->where('al.code', 'EXECUTIVE')
                        ->where('m.is_active', true)->where('uc.is_active', true)
                        ->where(function ($q) use ($today): void { $q->whereNull('m.effective_from')->orWhereDate('m.effective_from', '<=', $today); })
                        ->where(function ($q) use ($today): void { $q->whereNull('m.effective_to')->orWhereDate('m.effective_to', '>=', $today); })
                        ->exists();
                    if (! $hasExecutive) {
                        $vacancies[] = $companyCode.'/'.$chamberCode;
                    }
                }
            }
            if ($vacancies) {
                $this->warn('Chamber without an active Executive assignment: '.implode(', ', $vacancies));
                $warnings++;
            } else {
                $this->info('PASS all TKJ per-PT Chambers have active Executive assignment');
            }
        }
        $this->info("V17-I01 audit: {$errors} errors, {$warnings} warnings. No data changed.");
        return $errors || ($this->option('strict') && $warnings) ? self::FAILURE : self::SUCCESS;
    }
}
