<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * F15-A-HF06: evidence only. I15 legacy bridge cannot be used as PT callback.
 * This audit neither creates draft fixtures nor arms an active reader/writer.
 */
final class FinanceF15AHf06I15ReaderCutoverGateService
{
    private const COMPANIES = ['BKJB','MDMF','APB'];
    private const PAIRS = [
        'STOCK_COST' => ['DISPATCH_TRANSIT','APB_COGS'],
        'INVOICE_GROSS' => ['BUYER_RECEIPT','APB_RECEIVABLE'],
        'SETTLEMENT' => ['BUYER_PAYMENT','APB_PAYMENT_RECEIVED'],
    ];
    private const BUYER_STAGES = ['BUYER_RECEIPT','BUYER_PAYMENT'];
    private const APB_STAGES = ['DISPATCH_TRANSIT','APB_RECEIVABLE','APB_COGS','APB_PAYMENT_RECEIVED'];

    public function __construct(private readonly FinanceF14BClosingParityService $parity) {}

    public function httpLane(): array
    {
        $conn=DB::connection();
        $host=strtolower(trim((string)$conn->getConfig('host')));
        $local=app()->environment('local') && $conn->getDriverName()==='mysql'
            && $conn->getDatabaseName()==='pos_jaya'
            && in_array($host,['127.0.0.1','localhost','::1'],true);
        $optIn=config('finance_f15a_hf06.local_http_audit_enabled',false)===true;
        return ['enabled'=>$local&&$optIn,'opt_in_configured'=>$optIn,
            'local_mysql_loopback_pos_jaya'=>$local,'read_only'=>true,
            'i15_native_pt_writer_armed'=>false,'legacy_i15_callback_switched'=>false,
            'active_gp_gl_report_readers_switched'=>false,'production_cutover_approved'=>false];
    }

    public function assertHttpReadAllowed(): void
    {
        if(!$this->httpLane()['enabled'])
            throw new LogicException('HF06 HTTP audit membutuhkan APP_ENV=local, MySQL loopback pos_jaya, dan opt-in HF06 eksplisit.');
    }

    public function audit(array $options): array
    {
        $company=strtoupper(trim((string)($options['company']??'ALL')));
        $request=strtoupper(trim((string)($options['request']??'')));
        $from=(string)($options['from']??'2026-01-01');
        $to=(string)($options['to']??'2026-11-30');
        $includeParity=(bool)($options['include_parity']??false);
        if(!in_array($company,[...self::COMPANIES,'ALL'],true))throw new InvalidArgumentException('PT hanya ALL/BKJB/MDMF/APB.');
        if(!self::validDate($from)||!self::validDate($to)||$from>$to)
            throw new InvalidArgumentException('Rentang tanggal tidak valid.');
        if($request!==''&&!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D',$request))
            throw new InvalidArgumentException('ULID Stock Request tidak valid.');

        $required=['finance_v11_i15_events','finance_v11_i15_account_maps','finance_general_postings',
            'finance_outlet_company_mappings','finance_v11_company_coas','finance_pt_journal_entries',
            'finance_pt_journal_lines','finance_pt_general_posting_links','finance_f03_hf03_pt_domain_journal_refs',
            'finance_journal_entries','finance_v1_i06_period_controls','stk_requests'];
        $missing=array_values(array_filter($required,static fn(string $t):bool=>!Schema::hasTable($t)));
        $base=['contract'=>'ERP-FIX-FINANCE-F15-A-HF06','mode'=>'READ_ONLY_I15_TWO_PT_AND_READER_GATE',
            'company_code'=>$company,'date_from'=>$from,'date_to'=>$to,
            'stock_request_id'=>$request===''?null:$request,'missing_tables'=>$missing,
            'database_writes'=>0,'gl_posted'=>false,'production_writer_armed'=>false,
            'i15_pt_callback_armed'=>false,'active_gp_gl_report_readers_switched'=>false,
            'repost_v2_supported'=>false,'cutover_approved'=>false,'accounting_certified'=>false];
        if($missing!==[])return $base+['status'=>'SCHEMA_INCOMPLETE_SAFE_STOP',
            'findings'=>['SCHEMA_TABLES_MISSING'],'events_seen'=>0,'request_count'=>0,
            'next'=>'Lengkapi migrasi prasyarat. Jangan aktifkan writer.'];

        $scoped=DB::table('finance_v11_i15_events')->whereBetween('business_date',[$from,$to]);
        if($company!=='ALL')$scoped->where('company_code',$company);
        if($request!=='')$scoped->where('request_id',$request);
        $ids=$scoped->distinct()->orderBy('request_id')->limit(101)->pluck('request_id')->all();
        $truncated=count($ids)>100;
        if($truncated)$ids=array_slice($ids,0,100);
        $events=$ids===[]?collect():DB::table('finance_v11_i15_events')
            ->whereIn('request_id',$ids)->orderBy('request_id')->orderBy('stage')->limit(701)->get();
        $rowTruncated=$events->count()>700;
        if($rowTruncated)$events=$events->take(700);
        $gpIds=$events->pluck('general_posting_id')->filter()->unique()->all();
        $gps=$gpIds===[]?collect():DB::table('finance_general_postings')->whereIn('id',$gpIds)->get()->keyBy('id');
        $legacyIds=$events->pluck('posted_journal_id')->merge($events->pluck('reversal_journal_id'))->filter()->unique()->all();
        $legacy=$legacyIds===[]?[]:DB::table('finance_journal_entries')->whereIn('id',$legacyIds)
            ->pluck('company_code','id')->all();
        $ptIds=$legacyIds===[]?[]:DB::table('finance_pt_journal_entries')->whereIn('id',$legacyIds)
            ->pluck('id')->all();
        $sidecars=$events->isEmpty()?collect():DB::table('finance_f03_hf03_pt_domain_journal_refs')
            ->where('module','I15')->whereIn('source_row_id',$events->pluck('id')->all())->get()->groupBy('source_row_id');

        $findings=[];$rows=[];$perRequest=[];$legacyRefs=0;$ptSidecar=0;
        if($truncated)$findings[]='REQUEST_SAMPLE_TRUNCATED_100';
        if($rowTruncated)$findings[]='EVENT_SAMPLE_TRUNCATED_700';
        foreach($events as $event){
            $errors=[];$stage=(string)$event->stage;$pt=(string)$event->company_code;
            if(!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',trim((string)$event->amount)))
                $errors[]='I15_SOURCE_AMOUNT_INVALID';
            $snapshot=json_decode((string)$event->source_snapshot,true);
            if(!is_array($snapshot)||!isset($snapshot['fingerprint_data']))$errors[]='SOURCE_SNAPSHOT_INVALID';
            else try{
                $hash=hash('sha256',json_encode($snapshot['fingerprint_data'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
                if(!hash_equals((string)$event->source_fingerprint,$hash))$errors[]='SOURCE_FINGERPRINT_MISMATCH';
            }catch(Throwable){$errors[]='SOURCE_FINGERPRINT_UNREADABLE';}
            if(in_array($stage,self::BUYER_STAGES,true) && !in_array($pt,['BKJB','MDMF'],true))
                $errors[]='BUYER_COMPANY_INVALID';
            if(in_array($stage,self::APB_STAGES,true) && $pt!=='APB')$errors[]='APB_COMPANY_INVALID';
            if($stage==='PO_COMMITMENT' && ($event->general_posting_id || $event->posted_journal_id))
                $errors[]='NON_LEDGER_COMMITMENT_HAS_JOURNAL';
            $gp=$event->general_posting_id?$gps->get($event->general_posting_id):null;
            if($stage!=='PO_COMMITMENT' && !$gp && (string)$event->status!=='CANCELLED')
                $errors[]='I15_GP_NOT_FOUND';
            if($gp){
                if((string)$gp->company_code!==$pt)$errors[]='GP_COMPANY_MISMATCH';
                if((string)$gp->status==='POSTED'&&(string)$event->status!=='POSTED')
                    $errors[]='GP_DOMAIN_POST_STATUS_MISMATCH';
            }
            foreach(['posted_journal_id','reversal_journal_id'] as $column){
                $journalId=$event->{$column};if(!$journalId)continue;
                $legacyRefs++;
                if(in_array((string)$journalId,$ptIds,true))$errors[]='PT_ID_STORED_IN_LEGACY_I15_REFERENCE';
                if(!array_key_exists((string)$journalId,$legacy))$errors[]='I15_LEGACY_REFERENCE_MISSING';
                elseif($legacy[(string)$journalId]!==$pt)$errors[]='I15_LEGACY_REFERENCE_CROSS_PT';
            }
            $refs=$sidecars->get($event->id,collect());$ptSidecar+=$refs->count();
            if($refs->count()>0)$errors[]='I15_PT_SIDECAR_NEEDS_DUAL_PT_TRANSACTION_CERTIFICATION';
            $native=$gp&&is_string($gp->metadata)
                && (json_decode((string)$gp->metadata,true)['posting_mode']??'')==='V11_NATIVE_SNAPSHOT';
            if($gp&&!$native)$errors[]='I15_GP_LEGACY_BRIDGE_NOT_NATIVE_F03';
            if($gp && (string)$event->status==='POSTED' && !$refs->count())
                $errors[]='POSTED_I15_WITHOUT_PT_SIDECAR_NOT_V11_CERTIFIED';
            $rows[]=['event_id'=>(string)$event->id,'request_id'=>(string)$event->request_id,
                'stage'=>$stage,'company_code'=>$pt,'status'=>(string)$event->status,
                'amount'=>(string)$event->amount,'general_posting_id'=>$event->general_posting_id,
                'gp_status'=>$gp? (string)$gp->status:null,'native_f03_snapshot'=>$native,
                'legacy_journal_reference_present'=>(bool)$event->posted_journal_id,
                'pt_domain_sidecar_count'=>$refs->count(),'findings'=>$errors];
            $perRequest[(string)$event->request_id][]=$event;
            foreach($errors as $error)$findings[]=$error;
        }

        $pairs=[];
        foreach($perRequest as $requestId=>$batch){
            foreach(self::PAIRS as $name=>[$left,$right]){
                $l=self::stageTotal($batch,$left);$r=self::stageTotal($batch,$right);
                $state=($l['count']===0&&$r['count']===0)?'NO_POSTED_PAIR_NOT_TESTABLE':
                    (($l['count']===0||$r['count']===0)?'SINGLE_SIDE_POSTED_REVIEW_REQUIRED':
                        (($l['cents']===$r['cents'])?'AMOUNT_PARITY_ONLY_SIGNOFF_PENDING':'AMOUNT_MISMATCH_REVIEW_REQUIRED'));
                if($state==='AMOUNT_MISMATCH_REVIEW_REQUIRED')$findings[]='I15_PAIR_'.$name.'_AMOUNT_MISMATCH';
                $pairs[]=['stock_request_id'=>$requestId,'pair'=>$name,'left'=>$left,'right'=>$right,
                    'left_posted'=>$l['count'],'right_posted'=>$r['count'],
                    'left_total'=>self::money($l['cents']),'right_total'=>self::money($r['cents']),
                    'status'=>$state,'certified'=>false];
            }
        }
        $period=substr($to,0,7);$periods=[];$ledger=[];$maps=[];$ptPosted=0;
        foreach(self::COMPANIES as $pt){
            $control=DB::table('finance_v1_i06_period_controls')->where('company_code',$pt)
                ->where('period_ym',$period)->first(['is_locked','approval_reference']);
            $periods[]=['company_code'=>$pt,'period_ym'=>$period,'evidence_present'=>$control!==null,
                'is_locked'=>$control? (bool)$control->is_locked:null,
                'approval_reference_present'=>$control && trim((string)$control->approval_reference)!==''];
            $count=DB::table('finance_pt_journal_entries')->where('company_code',$pt)->where('status','POSTED')->count();
            $ptPosted+=$count;$ledger[]=['company_code'=>$pt,'pt_posted_journals'=>$count,
                'status'=>$count===0?'NOT_TESTABLE':'PARITY_REVIEW_REQUIRED'];
            $mappingRows=DB::table('finance_v11_i15_account_maps as m')
                ->leftJoin('finance_v11_company_coas as c',function($j):void{
                    $j->on('c.id','=','m.v11_coa_id')->on('c.company_code','=','m.company_code');
                })->where('m.company_code',$pt)->where('m.is_active',true)
                ->get(['m.role','m.outlet_id','m.treasury_key','m.v11_coa_id',
                    'c.id as matched_coa','c.is_active as coa_active','c.is_postable','c.is_header']);
            $mappingInvalid=$mappingRows->filter(static fn($m):bool=>!$m->matched_coa || !$m->coa_active
                || !$m->is_postable || $m->is_header)->count();
            $roles=$mappingRows->pluck('role')->unique()->values()->all();
            $expected=$pt==='APB'?
                ['TRANSIT','INVENTORY','INTERCOMPANY_AR','INTERCOMPANY_SALES','INTERCOMPANY_COGS','BANK']:
                ['INVENTORY','INTERCOMPANY_AP','BANK'];
            $missingRoles=array_values(array_diff($expected,$roles));
            $maps[]=['company_code'=>$pt,'active_mapping_rows'=>$mappingRows->count(),
                'active_roles'=>$roles,'missing_roles'=>$missingRoles,'invalid_company_coa_rows'=>$mappingInvalid,
                'status'=>$missingRoles!==[]||$mappingInvalid>0?'MAPPING_REVIEW_REQUIRED':'ROLE_COVERAGE_ONLY_NOT_CERTIFIED'];
        }
        $parity=null;
        if($includeParity&&$ptPosted>0){
            try{$parity=$this->parity->report(['company'=>'ALL','date_from'=>$from,'date_to'=>$to]);}
            catch(Throwable $e){$findings[]='PT_PARITY_RUNTIME_ERROR: '.$e->getMessage();}
        }
        $inventory=self::readerInventory();
        $findings=array_values(array_unique($findings));
        $status=$ids===[]?'NO_I15_EVENTS_NOT_TESTABLE':
            ($ptPosted===0?'I15_EVENTS_PRESENT_NO_PT_POSTED_NOT_TESTABLE':'I15_DUAL_PT_AND_READER_REVIEW_REQUIRED');
        return $base+['status'=>$status,'request_count'=>count($ids),'events_seen'=>count($rows),
            'truncated'=>$truncated||$rowTruncated,'event_evidence'=>$rows,
            'cross_pt_pair_evidence'=>$pairs,'mapping_evidence'=>$maps,
            'period_evidence'=>$periods,'pt_ledger_evidence'=>$ledger,'pt_posted_total'=>$ptPosted,
            'legacy_i15_reference_count'=>$legacyRefs,'i15_pt_sidecar_count'=>$ptSidecar,
            'readers'=>$inventory,'accounting_parity'=>$parity,
            'findings'=>$findings,'blocking_codes'=>[
                'I15_LEGACY_I10_BRIDGE_REQUIRES_NATIVE_DUAL_PT_STAGE_CONTRACT',
                'I15_ATOMIC_TWO_COMPANY_PT_WRITER_AND_REVERSAL_NOT_ARMED',
                'ACTIVE_I12_I17_GP_GL_REPORT_READERS_STILL_LEGACY',
                'REPOST_VERSION_2_PLUS_NOT_SUPPORTED',
                'LIVE_POSTED_REVERSAL_PERIOD_HTTP_SPATIE_SIGNOFF_PENDING',
                'OPENING_YEAR_END_TRIAL_BALANCE_CONTROLLER_DBA_SIGNOFF_PENDING',
            ],'next'=>'Gunakan request Stock Request aktual untuk memeriksa pasangan APB/buyer; stage ulang hanya lewat kontrak native terpisah setelah UAT. Jangan POST/aktivasi reader produksi.'];
    }

    private static function stageTotal(array $events,string $stage): array
    {
        $count=0;$cents=0;
        foreach($events as $event){
            if((string)$event->stage!==$stage||(string)$event->status!=='POSTED')continue;
            $text=trim((string)$event->amount);
            if(!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',$text))continue;
            [$n,$d]=array_pad(explode('.',$text,2),2,'');
            $count++;$cents+=(int)$n*100+(int)str_pad($d,2,'0');
        }
        return ['count'=>$count,'cents'=>$cents];
    }

    private static function money(int $cents):string {return number_format($cents/100,2,'.','');}
    private static function validDate(string $date):bool
    {
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date))return false;
        [$y,$m,$d]=array_map('intval',explode('-',$date));return checkdate($m,$d,$y);
    }

    private static function readerInventory(): array
    {
        $files=[
            'I12_ACTIVE'=>'app/Services/ErpV11/I12SettlementService.php',
            'I17_ACTIVE'=>'app/Services/ErpV11/I17HppCategoryPostingService.php',
            'GP_ACTIVE'=>'app/Services/Finance/FinanceGeneralPostingService.php',
            'GL_ACTIVE'=>'app/Services/Finance/FinanceGeneralLedgerService.php',
            'REPORT_ACTIVE'=>'app/Services/Finance/FinanceFinancialStatementService.php',
            'HF05_PT_CANDIDATE'=>'app/Services/Finance/FinanceF15AHf05PtLedgerReaderService.php',
        ];
        $rows=[];
        foreach($files as $name=>$relative){
            $file=base_path($relative);$content=is_file($file)?file_get_contents($file):false;
            $rows[]=['reader'=>$name,'file_present'=>$content!==false,
                'sha256'=>$content===false?null:hash('sha256',$content),
                'legacy_header_reference'=>$content!==false&&str_contains($content,'finance_journal_entries'),
                'legacy_line_reference'=>$content!==false&&str_contains($content,'finance_journal_entry_lines'),
                'pt_header_reference'=>$content!==false&&str_contains($content,'finance_pt_journal_entries'),
                'production_switch_certified'=>false];
        }
        return $rows;
    }
}
