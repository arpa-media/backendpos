<?php
namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ErpPosV17I08AuditCommand extends Command
{
    protected $signature = 'erp-pos-v17:i08-audit';
    protected $description = 'Read-only PT mapping and protected-surface audit for V17-I08';

    public function handle(): int
    {
        foreach (['finance_companies', 'finance_outlet_company_mappings', 'v17_user_company_memberships', 'v17_user_company_chambers', 'outlets'] as $table) {
            $ready = Schema::hasTable($table);
            $this->line(($ready ? 'PASS' : 'FAIL').' table '.$table);
            if (!$ready) return self::FAILURE;
        }
        $mappings = DB::table('finance_outlet_company_mappings')->where('is_active', true);
        $nonTkj = (clone $mappings)->whereNotIn('company_code', ['BKJB', 'MDMF', 'APB'])->count();
        $duplicates = DB::table('finance_outlet_company_mappings')->where('is_active', true)
            ->select('outlet_id')->groupBy('outlet_id')->havingRaw('COUNT(*) > 1')->get()->count();
        $unmapped = DB::table('outlets as o')->leftJoin('finance_outlet_company_mappings as m', function ($j) {
            $j->on('o.id', '=', 'm.outlet_id')->where('m.is_active', true);
        })->where('o.is_active', true)->whereNull('m.outlet_id')->count();
        $this->table(['Check', 'Count'], [
            ['unknown mapping PT', $nonTkj], ['duplicate active outlet ownership', $duplicates],
            ['active outlets without active mapping', $unmapped],
        ]);
        $this->warn('COVERED I08: Owner Overview, Sales list/detail, selected Sales Collected/Finance Summary and FinanceOutletFilter-based reports.');
        $this->warn('NOT YET VERIFIED I08: HR, GA, Purchasing, Stock/Cogs, miscellaneous Finance mutation/export and all legacy report endpoints without shared resolver.');
        $this->warn('Run cross-PT UAT on production codebase; this command is non-destructive.');
        return $nonTkj || $duplicates || $unmapped ? self::FAILURE : self::SUCCESS;
    }
}
