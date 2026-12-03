<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class ErpPdFlowV2I12Hf04BridgeAuditCommand extends Command
{
    protected $signature='erp-pd:v2-i12-hf04-bridge-audit {--company= : BKJB or MDMF}
        {--request= : Exact PRv2 ULID} {--json : JSON output}';
    protected $description='READ ONLY cross-code approval registry audit; no HTTP scope or posting.';

    public function handle(): int
    {
        try {
            $company=strtoupper(trim((string)$this->option('company')));
            $id=trim((string)$this->option('request'));
            if (!in_array($company,['BKJB','MDMF'],true) ||
                preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD',$id)!==1) {
                throw new \RuntimeException('Exact company/request required.');
            }
            foreach (['finance_pd_v2_cross_code_reviews','finance_pd_v2_cross_code_events',
                'finance_v11_company_coas','finance_v11_i10_coa_gl_bridges'] as $table) {
                if (!Schema::hasTable($table)) throw new \RuntimeException('Pending migration: '.$table);
            }
            $rows=DB::table('finance_pd_v2_cross_code_reviews')
                ->where('company_code',$company)->where('request_id',$id)
                ->orderBy('role')->limit(100)->get(['id','role','v11_code','legacy_code','status',
                    'account_purpose','proposed_by_user_id','decided_by_user_id','snapshot_sha256']);
            $data=['contract'=>'ERP-PD-FLOW-V2-I12-HF04','mode'=>'CLI_READ_ONLY_NO_HTTP_SCOPE',
                'company_code'=>$company,'request_id'=>$id,'records'=>$rows,
                'v11_imported_postable'=>DB::table('finance_v11_company_coas')->where('company_code',$company)
                    ->where('is_postable',true)->where('is_active',true)->where('is_header',false)->count(),
                'i10_bridges_unchanged_count'=>DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code',$company)->count(),
                'mapping_only_not_postable'=>true,'policy_b_signoff_required'=>true,
                'database_writes'=>0,'gp_drafts_created'=>0,'gl_writes'=>0];
            $this->line(json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        }catch(Throwable $error){
            $this->error('I12-HF04 READ_ONLY SAFE STOP: '.$error->getMessage());
            return self::FAILURE;
        }
    }
}
