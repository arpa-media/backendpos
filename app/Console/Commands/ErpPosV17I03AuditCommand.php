<?php

namespace App\Console\Commands;

use App\Services\Purchasing\V17ExecutiveApprovalGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ErpPosV17I03AuditCommand extends Command
{
    protected $signature='erp-pos-v17:i03-audit {--strict : Warnings cause a failure}';
    protected $description='Read-only audit: CEO, Chamber Executive readiness and pending Fund Requests';

    public function handle(): int
    {
        $errors=0;$warnings=0;
        foreach(['v17_company_ceos','v17_company_chamber_executives','v17_executive_hierarchy_audits',
            'v17_user_company_chambers','access_levels','pur_fund_requests'] as $table){
            if(!Schema::hasTable($table)){$this->error("MISSING {$table}");$errors++;}
        }
        if($errors) return self::FAILURE;
        $today=now('Asia/Makassar')->toDateString();
        foreach(['BKJB','MDMF'] as $company){
            $ceo=DB::table('v17_company_ceos')->where('company_code',$company)->where('is_active',true)->first();
            if(!$ceo || !$ceo->user_id){$this->warn("{$company}: belum ada CEO aktif.");$warnings++;}
            else {$this->info("{$company}: CEO user={$ceo->user_id}");}
            foreach(['OPERASIONAL','HUMAN_RESOURCE','FINANCE','GENERAL_AFFAIR','PURCHASING','BRAND','EXECUTIVE'] as $chamber){
                $row=DB::table('v17_company_chamber_executives')->where('company_code',$company)
                    ->where('chamber_code',$chamber)->where('is_active',true)->first();
                if(!$row){$this->warn("{$company} / {$chamber}: Executive belum ditetapkan.");$warnings++;}
                else {
                    $valid=DB::table('v17_user_company_memberships as m')
                        ->join('v17_user_company_chambers as c','c.membership_id','=','m.id')
                        ->join('access_levels as l','l.id','=','c.access_level_id')
                        ->where('m.user_id',$row->user_id)->where('m.company_code',$company)->where('m.is_active',true)
                        ->where('c.chamber_code',$chamber)->where('c.is_active',true)->where('l.code','EXECUTIVE')
                        ->where(fn($q)=>$q->whereNull('m.effective_from')->orWhereDate('m.effective_from','<=',$today))
                        ->where(fn($q)=>$q->whereNull('m.effective_to')->orWhereDate('m.effective_to','>=',$today))
                        ->exists();
                    if(!$valid){$this->warn("{$company} / {$chamber}: approver tidak mempunyai membership/level Executive aktif.");$warnings++;}
                }
            }
        }
        $pending=DB::table('pur_fund_requests')
            ->where('status','AWAITING_REQUEST_APPROVAL')->where('approval_route','EXECUTIVE')
            ->whereNull('deleted_at')->select('company_code','chamber_code',DB::raw('COUNT(*) as total'))
            ->groupBy('company_code','chamber_code')->get();
        foreach($pending as $row){
            if(!V17ExecutiveApprovalGuard::isGovernedChamber($row->chamber_code)) continue;
            $canonical=V17ExecutiveApprovalGuard::canonicalChamber($row->chamber_code);
            $company=(string)($row->company_code ?? '');
            $staffed=DB::table('v17_company_chamber_executives')->where('company_code',$company)
                ->where('chamber_code',$canonical)->where('is_active',true)->exists();
            $this->line("PENDING {$company} / {$row->chamber_code} = {$row->total}, staffed=".($staffed?'yes':'no'));
            if(!$staffed || !in_array($company,['BKJB','MDMF'],true)) {$warnings++;}
        }
        $this->line("I03 audit: errors={$errors}, warnings={$warnings}.");
        return $errors || ($warnings && $this->option('strict'))?self::FAILURE:self::SUCCESS;
    }
}
