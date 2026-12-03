<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ErpPosV17I07AuditCommand extends Command
{
    protected $signature = 'erp-pos-v17:i07-audit';
    protected $description = 'Read-only readiness audit for V17-I07 Report & Request catalog';

    public function handle(): int
    {
        foreach (['access_portals', 'access_menus', 'v17_chamber_report_request_items',
            'v17_user_company_chambers'] as $table) {
            if (!Schema::hasTable($table)) {
                $this->error("MISSING table {$table}"); return self::FAILURE;
            }
        }
        $required = ['OPERASIONAL','HUMAN_RESOURCE','FINANCE','GENERAL_AFFAIR',
            'PURCHASING','BRAND','EXECUTIVE'];
        foreach ($required as $code) {
            $portal = 'v17-report-'.strtolower(str_replace('_', '-', $code));
            $exists = DB::table('access_portals')->where('code', $portal)->exists();
            $count = DB::table('v17_chamber_report_request_items')->where('chamber_code', $code)->count();
            $this->line("{$code} portal=".($exists ? 'OK' : 'MISSING')." registered_menus={$count}");
            if (!$exists) return self::FAILURE;
        }
        $this->info('I07 catalog OK. Per-role matrix grants, live user access and API require UAT.');
        return self::SUCCESS;
    }
}
