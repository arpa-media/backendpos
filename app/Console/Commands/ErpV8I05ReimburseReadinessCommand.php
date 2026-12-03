<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/** Read-only readiness checker; never enables reimburse or changes a row. */
final class ErpV8I05ReimburseReadinessCommand extends Command
{
    protected $signature = 'erp-v8:dana-i05-readiness';
    protected $description = 'ERP V8 I05: periksa flag, tabel, dan route Reimburse I16 secara read-only';

    public function handle(): int
    {
        $tables=['pur_v2_requests','pur_v2_approval_tasks',
            'pur_v2_reimbursements','pur_v2_reimbursement_lines',
            'pur_v2_reimbursement_documents','pur_v2_reimbursement_payouts'];
        // Naming of model tables can vary in older baselines; inspect actual model relation below.
        $result=['flag_enabled'=>config('purchasing_v2_i16.enabled')===true,
            'auto_gl_posting'=>config('purchasing_v2_i16.auto_gl_posting',false)===true,
            'tables'=>[],'routes'=>[]];
        foreach($tables as $table)$result['tables'][$table]=Schema::hasTable($table);
        foreach(['purchasing-v2/i16/reimburse/queue',
                'purchasing-v2/i16/reimburse/requests/{id}',
                'purchasing-v2/i16/reimburse/requests/{id}/decision/{role}'] as $fragment){
            $result['routes'][$fragment]=false;
            foreach(Route::getRoutes()->getRoutes() as $route){
                if(str_contains($route->uri(),$fragment)){$result['routes'][$fragment]=true;break;}
            }
        }
        $this->line(json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
        $this->warn('READ-ONLY: I05 tidak mengaktifkan feature flag atau membuat approval, task, GL, PO, GR.');
        return self::SUCCESS;
    }
}
