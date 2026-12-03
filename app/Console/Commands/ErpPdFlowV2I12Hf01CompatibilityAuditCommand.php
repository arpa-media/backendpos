<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB, Schema};
use Throwable;

/** Per-request read-only I12 diagnostic. Never creates acceptance, GP, or GL. */
final class ErpPdFlowV2I12Hf01CompatibilityAuditCommand extends Command
{
    protected $signature = 'erp-pd:v2-i12-compat-audit {--company=} {--request=} {--json}';
    protected $description = 'Read-only I11/I12 GR-SA compatibility and Policy B posting hold audit.';

    public function handle():int
    {
        $company=strtoupper(trim((string)$this->option('company')));
        $request=trim((string)$this->option('request'));
        if(!in_array($company,['BKJB','MDMF','APB'],true)
            ||preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD',$request)!==1){
            $this->error('Wajib --company=BKJB|MDMF|APB dan --request=ULID26 yang spesifik.');
            return self::FAILURE;
        }
        try{
            $required=['pur_v2_requests','pur_v2_i11_final_reviews','pur_v2_i11_acceptance_drafts',
                'pur_v2_i12_completions','pur_v2_i12_posting_intents','pur_v2_realizations',
                'pur_v2_disbursements','pur_v2_shortfalls','pur_v2_surplus_returns','pur_v2_approval_tasks'];
            $missing=array_values(array_filter($required,static fn(string $table):bool=>!Schema::hasTable($table)));
            $response=['contract'=>'ERP-PD-FLOW-V2-I12-HF01','mode'=>'READ_ONLY',
                'company_code'=>$company,'request_id'=>$request,'is_database_wide'=>false,
                'missing_tables'=>$missing,'database_writes'=>0,'gp_drafts_created'=>0,
                'gl_writes'=>0,'runtime_http_verified'=>false,
                'accounting_policy'=>'POLICY_B_TARGET_PENDING',
                'gp_draft_gate'=>'POLICY_B_SIGNOFF_COA_BRIDGE_AND_GL_PARITY_REQUIRED'];
            if($missing){$response['status']='MIGRATION_PENDING';$response['next_step']='Periksa migration I11/I12 secara eksplisit setelah backup.';
                $this->line(json_encode($response,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));return self::FAILURE;}
            $doc=DB::table('pur_v2_requests')->where('id',$request)->where('company_code',$company)->first();
            if(!$doc){$response['status']='NOT_FOUND_IN_COMPANY';
                $this->line(json_encode($response,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));return self::FAILURE;}
            $review=DB::table('pur_v2_i11_final_reviews')->where('request_id',$request)->orderByDesc('round_no')->first();
            $draft=DB::table('pur_v2_i11_acceptance_drafts')->where('request_id',$request)->first();
            $completion=DB::table('pur_v2_i12_completions')->where('request_id',$request)->first();
            $real=DB::table('pur_v2_realizations')->where('request_id',$request)->first();
            $dis=DB::table('pur_v2_disbursements')->where('request_id',$request)->first();
            $intents=DB::table('pur_v2_i12_posting_intents')->where('request_id',$request)->orderBy('leg_code')->get();
            $blocks=[];
            if(!$real)$blocks[]='REALIZATION_MISSING';
            if(!$dis||(string)$dis->status!=='RELEASED'||empty($dis->proof_sha256))$blocks[]='TRANSFER_RELEASE_OR_PROOF_MISSING';
            if(!$review||(string)$review->status!=='APPROVED')$blocks[]='I11_FINAL_APPROVER_NOT_APPROVED';
            if(!$draft||(string)$draft->status!=='DRAFT'&&(!$completion||(string)$draft->status!=='COMPLETED'))$blocks[]='I11_ACCEPTANCE_DRAFT_MISSING';
            if($draft&&$review&&(string)$draft->final_review_id!==(string)$review->id)$blocks[]='I11_DRAFT_REVIEW_MISMATCH';
            $classification=(string)($real->classification??'');
            if($classification==='KURANG'){
                $short=DB::table('pur_v2_shortfalls')->where('request_id',$request)->orderByDesc('round_no')->first();
                if(!$short||(string)$short->status!=='CONFIRMED'||empty($short->proof_sha256))$blocks[]='SHORTFALL_NOT_CONFIRMED';
            }elseif($classification==='LEBIH'){
                $surplus=DB::table('pur_v2_surplus_returns')->where('request_id',$request)->orderByDesc('round_no')->first();
                if(!$surplus||(string)$surplus->status!=='VERIFIED'||empty($surplus->verify_event_id))$blocks[]='SURPLUS_RETURN_NOT_VERIFIED';
            }elseif($classification!=='SESUAI')$blocks[]='REALIZATION_CLASSIFICATION_INVALID';
            if(Schema::hasTable('pur_v2_goods_receipts')&&DB::table('pur_v2_goods_receipts')->where('request_id',$request)->exists())$blocks[]='LEGACY_GR_EXISTS';
            if(Schema::hasTable('pur_v2_finance_settlements')&&DB::table('pur_v2_finance_settlements')->where('request_id',$request)->exists())$blocks[]='LEGACY_SETTLEMENT_EXISTS';
            $response['request_number']=(string)$doc->request_number;
            $response['request_status']=(string)$doc->status;
            $response['classification']=$classification?:null;
            $response['i11_review_status']=$review?(string)$review->status:null;
            $response['i11_draft_status']=$draft?(string)$draft->status:null;
            $response['i11_draft_type']=$draft?(string)$draft->document_type:null;
            $response['i12_completion_status']=$completion?(string)$completion->status:null;
            $response['posting_intents']=$intents->map(static fn(object $item):array=>[
                'leg_code'=>(string)$item->leg_code,'status'=>(string)$item->status,
                'has_gp_link'=>!empty($item->general_posting_id),])->all();
            $response['blocking_codes']=$blocks;
            if($completion){
                $response['status']='I12_COMPLETED_GP_POLICY_B_HOLD';
                $response['next_step']='Rekonsiliasi I07 CoA/GP/GL dan signoff Policy B secara terpisah. Jangan post ADVANCE I12.';
            }elseif(!$blocks&&(string)$doc->status==='FINAL_APPROVAL'){
                $response['status']='I12_COMPLETION_SOURCE_READY_HTTP_PENDING';
                $response['next_step']='Finance Reviewer terotorisasi melakukan pemeriksaan fisik/dokumen pada UI I12; backend akan menguji ulang snapshot.';
            }else{
                if((string)$doc->status!=='FINAL_APPROVAL')$response['blocking_codes'][]='REQUEST_NOT_AT_FINAL_APPROVAL';
                $response['status']='I12_WAIT_OR_REVIEW_REQUIRED';
                $response['next_step']='Selesaikan gate I11 dan selisih dana yang belum lengkap; jangan mengubah status langsung di DB.';
            }
            $this->line(json_encode($response,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        }catch(Throwable $e){
            $this->error('I12 audit stopped: '.$e->getMessage());return self::FAILURE;
        }
    }
}
