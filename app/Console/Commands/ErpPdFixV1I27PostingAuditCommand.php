<?php

namespace App\Console\Commands;

use App\Services\ErpV11\I14FundExpensePostingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** Read-only. This CLI never creates a draft, mutates a permission or posts GL. */
final class ErpPdFixV1I27PostingAuditCommand extends Command
{
    protected $signature = 'erp-pd:i27-posting-audit
        {--request= : ULID PRv2 yang akan diperiksa}
        {--company= : BKJB, MDMF, atau APB}
        {--strict : Exit 2 bila satu tahap tidak ready}
        {--json : Cetak JSON (selalu JSON)}';

    protected $description = 'Dry run Realisasi/KURANG/LEBIH/Reimburse: sumber bank, dependency dan CoA, tanpa write.';

    public function handle(I14FundExpensePostingService $posting): int
    {
        $result=['contract'=>'ERP-PD-FIX-V1-I27','mode'=>'READ_ONLY',
            'status'=>'SAFE_STOP','database_writes'=>0,'runtime_http_verified'=>false];
        try {
            $id=strtoupper(trim((string)$this->option('request')));
            $company=strtoupper(trim((string)$this->option('company')));
            if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D',$id)
                || !in_array($company,['BKJB','MDMF','APB'],true)) {
                throw new InvalidArgumentException('--request ULID dan --company BKJB/MDMF/APB wajib valid.');
            }
            $r=DB::table('pur_v2_requests')->where('id',$id)->where('company_code',$company)->first(['id','mode','company_code','status']);
            if (!$r) throw new InvalidArgumentException('Request tidak ada di PT yang ditentukan.');
            $classification=$r->mode==='PENGAJUAN'
                ?DB::table('pur_v2_realizations')->where('request_id',$id)->value('classification'):null;
            $stages=$r->mode==='REIMBURSE'?['REIMBURSE_AP','REIMBURSE_PAY']:
                ['ADVANCE',...($classification==='KURANG'?['SHORTFALL_ADVANCE']:
                ($classification==='LEBIH'?['SURPLUS_REFUND']:[])),'REALIZATION'];
            $items=[];$allReady=true;
            foreach ($stages as $stage) {
                try {
                    $preview=$posting->preview($id,$stage);
                    $lines=$preview['lines']??[];
                    $dr=0;$cr=0;
                    foreach ($lines as $line) {
                        $dr+=I14FundExpensePostingService::cents((string)$line['debit']);
                        $cr+=I14FundExpensePostingService::cents((string)$line['credit']);
                    }
                    $ready=(bool)($preview['prerequisite_ready']??false)&&$dr===$cr;
                    $allReady=$allReady&&$ready;
                    $items[]=['stage'=>$stage,'status'=>$ready?'READY':'DEPENDENCY_PENDING',
                        'document_amount'=>$preview['source']['amount']??null,
                        'debit'=>I14FundExpensePostingService::money($dr),
                        'credit'=>I14FundExpensePostingService::money($cr),
                        'existing_status'=>$preview['existing']['status']??null,
                        'prerequisite_message'=>$preview['prerequisite_message']??null];
                } catch (InvalidArgumentException $e) {
                    $allReady=false;
                    $items[]=['stage'=>$stage,'status'=>'BLOCKED','reason'=>$e->getMessage()];
                }
            }
            $result+=['request_id'=>$id,'company_code'=>$company,'request_status'=>(string)$r->status,
                'classification'=>$classification,'stages'=>$items,'next_step'=>'Jalankan audit I24 dan rekonsiliasi GP/GL sebelum POST.'];
            $result['status']=$allReady?'READY_FOR_OPERATOR_REVIEW':'REVIEW_REQUIRED';
        } catch (Throwable $e) {
            $result['error_type']=get_class($e);
            $result['next_step']='Periksa schema, scope PT dan ID request. Jangan memposting jurnal.';
        }
        $this->line(json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE));
        return ($result['status']==='SAFE_STOP'||($this->option('strict')&&$result['status']!=='READY_FOR_OPERATOR_REVIEW'))?2:0;
    }
}
