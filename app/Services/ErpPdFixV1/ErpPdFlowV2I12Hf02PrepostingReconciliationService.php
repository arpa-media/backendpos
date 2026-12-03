<?php

declare(strict_types=1);

namespace App\Services\ErpPdFixV1;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Schema};
use InvalidArgumentException;

/**
 * I12-HF02: bounded, per-request, READ-ONLY reconciliation of I12 completion,
 * I07 Policy B mappings/simulations, old I14, GP and linked GL evidence.
 * There are deliberately no stage/approve/post/update endpoints in this contract.
 */
final class ErpPdFlowV2I12Hf02PrepostingReconciliationService
{
    public const CONTRACT = 'ERP-PD-FLOW-V2-I12-HF02';
    private const REQUIRED = [
        'pur_v2_requests' => ['id','request_number','company_code','outlet_id','status','mode','category_code'],
        'pur_v2_purchase_orders' => ['id','request_id','company_code','status','estimated_total','issued_at','order_number'],
        'pur_v2_ap_liabilities' => ['request_id','company_code','purchase_order_id','provisional_amount','gl_posting_status'],
        'pur_v2_disbursements' => ['request_id','company_code','purchase_order_id','status','amount','bank_transfer_reference','proof_sha256','proof_storage_path','release_event_id','transferred_on','funding_treasury_account_id'],
        'pur_v2_realizations' => ['id','request_id','company_code','classification','actual_total'],
        'pur_v2_tax_reviews' => ['request_id','company_code','realization_id','status','ppn_amount','pph_amount'],
        'pur_v2_i11_final_reviews' => ['id','request_id','company_code','status','snapshot_sha256'],
        'pur_v2_i11_acceptance_drafts' => ['id','request_id','company_code','final_review_id','status','snapshot_sha256','document_type'],
        'pur_v2_i12_completions' => ['id','request_id','company_code','draft_id','final_review_id','status','actual_total','classification','additional_amount','refund_amount','locked_snapshot_sha256','completed_on'],
        'pur_v2_i12_posting_intents' => ['request_id','company_code','completion_id','leg_code','status','source_key','general_posting_id','amount','accounting_model'],
        'pur_v2_shortfalls' => ['request_id','company_code','round_no','status','shortfall_amount','confirmed_amount','proof_sha256','funding_treasury_account_id','bank_transfer_reference'],
        'pur_v2_surplus_returns' => ['request_id','company_code','round_no','status','surplus_amount','verified_amount','verify_event_id','receiving_treasury_account_id','bank_statement_reference'],
        'finance_v11_i14_events' => ['id','request_id','company_code','stage','status','general_posting_id','posted_journal_id','reversal_journal_id'],
        'finance_general_postings' => ['id','company_code','outlet_id','source_key','reference_no','status','posting_no'],
        'finance_general_posting_journals' => ['general_posting_id','journal_entry_id','reversal_journal_id','journal_no'],
        'finance_journal_entries' => ['id','company_code','status','total_debit','total_credit'],
        'finance_v11_company_coas' => ['id','company_code','is_postable','is_header','is_active'],
        'finance_chart_of_accounts' => ['id','is_postable','is_active'],
        'finance_v11_i10_coa_gl_bridges' => ['id','company_code','is_active'],
        'finance_pd_v2_policy_b_maps' => ['id','company_code','is_active'],
        'pur_v2_finance_settlements' => ['id','request_id','company_code'],
        'pur_v2_settlement_legs' => ['settlement_id','general_posting_id','journal_entry_id'],
    ];

    public function __construct(
        private readonly ErpPdFlowV2I07Hf04PolicyBService $policyB,
        private readonly ErpPdFlowV2I07PostingParityService $parity,
    ) {}

    /** HTTP must pass the existing I25/MATRIX/PT/outlet visibility twice. */
    public function http(Request $request,string $company,string $requestId):array
    {
        $this->schema();
        $policy=$this->policyB->preview($request,$company,$requestId);
        $parity=$this->parity->list($request,$company,10,$requestId);
        $items=$parity['items']??[];
        if(count($items)!==1||(string)($items[0]['request_id']??'')!==$requestId){
            throw new \Illuminate\Auth\Access\AuthorizationException('Pengajuan tidak tersedia dalam scope Finance akun ini.');
        }
        return $this->audit($company,$requestId,$policy,$items[0],true);
    }

    /** Console operator view only. No simulated or bypassed HTTP user identity. */
    public function cli(string $company,string $requestId):array
    {
        $this->schema();
        return $this->audit($company,$requestId,null,null,false);
    }

    private function schema():void
    {
        foreach(self::REQUIRED as $table=>$columns){
            if(!Schema::hasTable($table))throw new InvalidArgumentException('I12_HF02_SCHEMA_MISSING: '.$table);
            foreach($columns as $column){
                if(!Schema::hasColumn($table,$column))throw new InvalidArgumentException('I12_HF02_COLUMN_MISSING: '.$table.'.'.$column);
            }
        }
    }

    private static function cents(mixed $value):int
    {
        // PPh=0 and other zero-valued evidence are normal and must not error.
        return ErpPdFlowV2I06JournalSimulator::cents($value,true);
    }

    private static function one(string $table,string $id):?object
    {
        $rows=DB::table($table)->where('request_id',$id)->limit(2)->get();
        if($rows->count()>1)throw new InvalidArgumentException('DUPLICATE_SOURCE_ROWS: '.$table);
        return $rows->first();
    }

    private static function add(array &$out,string $code):void
    {
        if(!in_array($code,$out,true))$out[]=$code;
    }

    /** No PII, no decrypted bank number, no evidence URL or document content. */
    private function audit(string $company,string $id,?array $policy,?array $parity,bool $http):array
    {
        if(!in_array($company,['BKJB','MDMF','APB'],true)||preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD',$id)!==1){
            throw new InvalidArgumentException('Company / ULID I12-HF02 tidak valid.');
        }
        $request=DB::table('pur_v2_requests')->where('id',$id)->where('company_code',$company)->first();
        if(!$request)throw new InvalidArgumentException('Request tidak ditemukan pada PT yang dipilih.');
        $po=self::one('pur_v2_purchase_orders',$id);
        $ap=self::one('pur_v2_ap_liabilities',$id);
        $dis=self::one('pur_v2_disbursements',$id);
        $real=self::one('pur_v2_realizations',$id);
        $tax=self::one('pur_v2_tax_reviews',$id);
        $review=DB::table('pur_v2_i11_final_reviews')->where('request_id',$id)->orderByDesc('round_no')->first();
        $draft=self::one('pur_v2_i11_acceptance_drafts',$id);
        $completion=self::one('pur_v2_i12_completions',$id);
        $intents=DB::table('pur_v2_i12_posting_intents')->where('request_id',$id)->orderBy('leg_code')->limit(5)->get();
        if($intents->count()>4)throw new InvalidArgumentException('I12 posting intents melebihi batas kontrak; audit manual.');
        $issues=[];$cautions=[];
        if((string)$request->mode!=='PENGAJUAN')self::add($issues,'MODE_NOT_PENGAJUAN');
        if((string)$request->status!=='GR_COMPLETED')self::add($issues,'GR_NOT_COMPLETED');
        if(!$po||!in_array((string)$po->status,['ISSUED','RELEASED'],true))self::add($issues,'PO_ISSUANCE_NOT_VALIDATED');
        if(!$dis||(string)$dis->status!=='RELEASED'||!$dis->proof_sha256||!$dis->proof_storage_path||!$dis->release_event_id){
            self::add($issues,'TRANSFER_RELEASE_EVIDENCE_INCOMPLETE');
        }
        if(!$ap)self::add($issues,'PROVISIONAL_AP_MISSING');
        if(!$real||!in_array((string)$real->classification,['SESUAI','KURANG','LEBIH'],true))self::add($issues,'REALIZATION_MISSING_OR_INVALID');
        if(!$tax||(string)$tax->status!=='APPROVED'||!$real||(string)$tax->realization_id!==(string)$real->id)self::add($issues,'TAX_NOT_APPROVED_OR_UNLINKED');
        if(!$review||(string)$review->status!=='APPROVED')self::add($issues,'I11_FINAL_APPROVAL_MISSING');
        if(!$draft||(string)$draft->status!=='COMPLETED')self::add($issues,'I11_DRAFT_NOT_COMPLETED');
        if(!$completion||(string)$completion->status!=='COMPLETED')self::add($issues,'I12_COMPLETION_MISSING');
        if($completion&&$draft&&$review&&(
            (string)$completion->draft_id!==(string)$draft->id
            ||(string)$completion->final_review_id!==(string)$review->id
            ||(string)$draft->final_review_id!==(string)$review->id
            ||!hash_equals((string)$completion->locked_snapshot_sha256,(string)$draft->snapshot_sha256)
            ||!hash_equals((string)$review->snapshot_sha256,(string)$draft->snapshot_sha256))){
            self::add($issues,'I11_I12_SNAPSHOT_LINK_MISMATCH');
        }
        foreach([$po,$ap,$dis,$real,$tax,$review,$draft,$completion] as $linked){
            if($linked&&isset($linked->company_code)&&(string)$linked->company_code!==$company)self::add($issues,'CROSS_PT_SOURCE_EVIDENCE');
        }
        if($dis&&$po&&(string)$dis->purchase_order_id!==(string)$po->id)self::add($issues,'TRANSFER_PO_LINK_MISMATCH');
        if($ap&&$po&&(string)$ap->purchase_order_id!==(string)$po->id)self::add($issues,'AP_PO_LINK_MISMATCH');
        if($ap&&!in_array((string)$ap->gl_posting_status,['NOT_POSTED','NO_AP_GL'],true))self::add($issues,'EXISTING_AP_GL_RECONCILIATION_REQUIRED');
        if($po&&$ap&&self::cents($po->estimated_total)!==self::cents($ap->provisional_amount))self::add($issues,'AP_PO_AMOUNT_MISMATCH');
        if($completion&&$real&&self::cents($completion->actual_total)!==self::cents($real->actual_total))self::add($issues,'COMPLETION_REALIZATION_AMOUNT_MISMATCH');
        if($completion&&$real&&(string)$completion->classification!==(string)$real->classification)self::add($issues,'COMPLETION_CLASSIFICATION_MISMATCH');
        if($dis&&$po&&self::cents($dis->amount)!==self::cents($po->estimated_total))self::add($issues,'PO_PAYMENT_AMOUNT_RECONCILIATION_REQUIRED');
        if($real&&$po&&self::cents($real->actual_total)!==self::cents($po->estimated_total))self::add($cautions,'GR_PO_VALUE_VARIANCE_REQUIRES_ADJUSTMENT_REVIEW');
        if($tax&&self::cents($tax->pph_amount)!==0)self::add($issues,'PPH_WITHHOLDING_TREATMENT_REQUIRED');
        $varianceEvidence=null;
        if($real&&(string)$real->classification==='KURANG'){
            $short=DB::table('pur_v2_shortfalls')->where('request_id',$id)->orderByDesc('round_no')->first();
            $varianceEvidence=['type'=>'SHORTFALL','status'=>$short?(string)$short->status:'MISSING',
                'treasury_selected'=>!empty($short?->funding_treasury_account_id),
                'bank_reference_present'=>!empty($short?->bank_transfer_reference),
                'proof_metadata_present'=>!empty($short?->proof_sha256)];
            if(!$short||(string)$short->status!=='CONFIRMED'||!$short->proof_sha256||!$short->bank_transfer_reference){
                self::add($issues,'SHORTFALL_BANK_AND_CONFIRMATION_REVIEW_REQUIRED');
            }
            if($short&&$completion&&self::cents($short->confirmed_amount??'0.00')!==self::cents($completion->additional_amount??'0.00')){
                self::add($issues,'SHORTFALL_COMPLETION_AMOUNT_MISMATCH');
            }
            self::add($issues,'SHORTFALL_BANK_SETTLEMENT_GL_RECONCILIATION_REQUIRED');
        }elseif($real&&(string)$real->classification==='LEBIH'){
            $surplus=DB::table('pur_v2_surplus_returns')->where('request_id',$id)->orderByDesc('round_no')->first();
            $varianceEvidence=['type'=>'SURPLUS','status'=>$surplus?(string)$surplus->status:'MISSING',
                'treasury_selected'=>!empty($surplus?->receiving_treasury_account_id),
                'bank_reference_present'=>!empty($surplus?->bank_statement_reference),
                'proof_metadata_present'=>!empty($surplus?->verify_event_id)];
            if(!$surplus||(string)$surplus->status!=='VERIFIED'||!$surplus->verify_event_id||!$surplus->bank_statement_reference){
                self::add($issues,'SURPLUS_BANK_AND_VERIFICATION_REVIEW_REQUIRED');
            }
            if($surplus&&$completion&&self::cents($surplus->verified_amount??'0.00')!==self::cents($completion->refund_amount??'0.00')){
                self::add($issues,'SURPLUS_COMPLETION_AMOUNT_MISMATCH');
            }
            self::add($issues,'SURPLUS_REFUND_BANK_GL_RECONCILIATION_REQUIRED');
        }
        if($completion&&!$intents->count())self::add($issues,'I12_POSTING_INTENTS_NOT_FOUND');
        $expected=$real ? (['SESUAI'=>['INITIAL_ADVANCE','REALIZATION'],
            'KURANG'=>['INITIAL_ADVANCE','REALIZATION','SHORTFALL_ADVANCE'],
            'LEBIH'=>['INITIAL_ADVANCE','REALIZATION','SURPLUS_REFUND']][(string)$real->classification]??[]) : [];
        $actual=$intents->pluck('leg_code')->map(static fn($v):string=>(string)$v)->all();
        sort($expected);sort($actual);
        if($completion&&$expected!==$actual)self::add($issues,'I12_POSTING_INTENT_LEGS_MISMATCH');
        foreach($intents as $intent){
            if((string)$intent->company_code!==$company||($completion&&(string)$intent->completion_id!==(string)$completion->id))self::add($issues,'I12_INTENT_SCOPE_OR_COMPLETION_MISMATCH');
            if((string)$intent->status!=='POLICY_REVIEW_REQUIRED'||$intent->general_posting_id||
                (string)$intent->accounting_model!=='UNDECIDED')self::add($issues,'I12_LEGACY_ADVANCE_GP_INTENT_COLLISION');
        }

        // The I07 simulation and corporate CoA bridge may be absent: no fallback
        // from legacy/other PT, and never infer policy approval from mappings.
        $v11=DB::table('finance_v11_company_coas')->where('company_code',$company)->where('is_active',true)->where('is_header',false)->where('is_postable',true)->count();
        $legacy=DB::table('finance_chart_of_accounts')->where('is_active',true)->where('is_postable',true)->count();
        $bridges=DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code',$company)->where('is_active',true)->count();
        $maps=DB::table('finance_pd_v2_policy_b_maps')->where('company_code',$company)->where('is_active',true)->count();
        if(!$v11)self::add($issues,'V11_POSTABLE_COA_EMPTY');
        if(!$legacy)self::add($issues,'LEGACY_GL_POSTABLE_COA_EMPTY');
        if(!$bridges)self::add($issues,'V11_LEGACY_COA_BRIDGE_EMPTY');
        if(!$maps)self::add($issues,'POLICY_B_MAPPING_EMPTY');
        if($policy){
            foreach($policy['mapping']??[] as $role=>$map){
                if(($map['status']??'')!=='VALIDATED_BRIDGE')self::add($issues,'POLICY_B_'.strtoupper((string)$role).'_NOT_VALIDATED');
            }
            foreach($policy['issues']??[] as $issue)self::add($issues,(string)$issue);
        }else self::add($cautions,'CLI_MAPPING_AND_HTTP_SCOPE_NOT_VERIFIED');

        $i14=DB::table('finance_v11_i14_events')->where('request_id',$id)->limit(21)->get();
        if($i14->count()>20)throw new InvalidArgumentException('I14 event limit exceeded; cannot exclude duplicate ledgers.');
        $legacySettlement=self::one('pur_v2_finance_settlements',$id);
        $legacyLegs=$legacySettlement?DB::table('pur_v2_settlement_legs')->where('settlement_id',$legacySettlement->id)->limit(21)->get():collect();
        if($legacyLegs->count()>20)throw new InvalidArgumentException('Legacy settlement legs scan truncated.');
        if($legacySettlement)self::add($issues,'LEGACY_PURCHASING_SETTLEMENT_EXISTS');
        $bankRef=(string)($dis?->bank_transfer_reference??'');
        if($bankRef&&DB::table('pur_v2_disbursements')->where('company_code',$company)
            ->where('bank_transfer_reference',$bankRef)->where('request_id','<>',$id)->exists())self::add($issues,'DUPLICATE_BANK_REFERENCE');
        if($bankRef==='')self::add($issues,'BANK_TRANSFER_REFERENCE_MISSING');
        // Always verify the actual transfer-file contents with I26, not just metadata.
        self::add($issues,'TRANSFER_PROOF_CONTENT_I26_VERIFICATION_REQUIRED');
        self::add($issues,'PO_RECOGNITION_EVIDENCE_AND_CUTOFF_REVIEW_REQUIRED');
        self::add($issues,'POLICY_B_APPROVAL_REQUIRED_PER_PT_CATEGORY');
        self::add($cautions,'EXTERNAL_MANUAL_GL_NOT_FULLY_EXCLUDED');

        $linkedIds=[];
        foreach($i14 as $event)if($event->general_posting_id)$linkedIds[]=(string)$event->general_posting_id;
        foreach($legacyLegs as $leg)if($leg->general_posting_id)$linkedIds[]=(string)$leg->general_posting_id;
        foreach($intents as $intent)if($intent->general_posting_id)$linkedIds[]=(string)$intent->general_posting_id;
        $linkedIds=array_values(array_unique($linkedIds));
        $refs=array_values(array_unique(array_filter([(string)$request->request_number,(string)($po?->order_number??''),$bankRef])));
        // Prefix-only predicates preserve source_key index usage on large GP
        // tables. Unknown manual journals remain an explicit unresolved gate.
        $sourcePrefixes=['PURV2:I14:'.$id.':%','PURV2:POLICY_B_V1:'.$id.':%',
            'ERP-PD-V2:I12:'.$id.':%','PURV2:I12:'.$id.':%'];
        $gp=DB::table('finance_general_postings')->where('company_code',$company)
            ->where(static function($q)use($sourcePrefixes,$refs,$linkedIds):void{
                foreach($sourcePrefixes as $prefix)$q->orWhere('source_key','like',$prefix);
                if($refs)$q->orWhereIn('reference_no',$refs);
                if($linkedIds)$q->orWhereIn('id',$linkedIds);
            })->limit(81)->get(['id','company_code','outlet_id','source_key','reference_no','status','posting_no']);
        if($gp->count()>80)throw new InvalidArgumentException('GP candidate limit exceeded: cannot exclude duplicates.');
        if(DB::table('finance_general_postings')->where('company_code','<>',$company)
            ->where(static function($q)use($sourcePrefixes):void{
                foreach($sourcePrefixes as $prefix)$q->orWhere('source_key','like',$prefix);
            })->exists())self::add($issues,'CROSS_PT_GP_SOURCE_KEY_COLLISION');
        $gpEvidence=[];
        foreach($gp as $row){
            $links=DB::table('finance_general_posting_journals')->where('general_posting_id',$row->id)->limit(11)->get();
            if($links->count()>10)throw new InvalidArgumentException('GP journal history truncated: '.$row->id);
            $journals=[];
            foreach($links as $link){
                $entry=DB::table('finance_journal_entries')->where('id',$link->journal_entry_id)->first();
                if(!$entry)self::add($issues,'GP_JOURNAL_LINK_MISSING_GL');
                if($entry&&(string)$entry->company_code!==$company)self::add($issues,'CROSS_PT_GL_JOURNAL');
                $journals[]=['journal_no'=>(string)$link->journal_no,'entry_status'=>$entry?(string)$entry->status:'MISSING',
                    'reversed'=>!empty($link->reversal_journal_id),
                    'balanced'=>$entry?self::cents($entry->total_debit)===self::cents($entry->total_credit):false];
                if($entry&&self::cents($entry->total_debit)!==self::cents($entry->total_credit))self::add($issues,'GL_UNBALANCED_CANDIDATE');
            }
            $match=str_contains((string)$row->source_key,$id)?'SOURCE_KEY_EXACT_REQUEST_TOKEN'
                :(in_array((string)$row->id,$linkedIds,true)?'LINKED_TO_I14_OR_SETTLEMENT':'REFERENCE_CANDIDATE_MANUAL_REVIEW');
            if((string)($row->outlet_id??'')!==(string)($request->outlet_id??''))self::add($issues,'GP_OUTLET_SCOPE_MISMATCH');
            $gpEvidence[]=['general_posting_id'=>(string)$row->id,'posting_no'=>(string)$row->posting_no,
                'status'=>(string)$row->status,'match_type'=>$match,'journals'=>$journals];
        }
        if($gpEvidence)self::add($issues,'EXISTING_GP_OR_REFERENCE_CANDIDATES_REQUIRE_RECONCILIATION');
        foreach($i14 as $event){
            if((string)$event->company_code!==$company)self::add($issues,'I14_EVENT_CROSS_PT');
            if(in_array((string)$event->status,['DRAFT','POSTED'],true))self::add($issues,'I14_ACCOUNTING_EVENT_RECONCILIATION_REQUIRED');
            if($event->posted_journal_id)self::add($issues,'I14_POSTED_GL_LINK_REVIEW_REQUIRED');
        }

        $stages=$policy?($policy['stages']??[]):[];
        foreach($stages as &$stage){
            $stage['status']='SIMULATION_BLOCKED';
            $stage['gp_status']='NO_NEW_GP';
            $stage['gl_status']='NO_NEW_GL';
        }
        unset($stage);
        $stages[]=['stage'=>'GR_SA_ADJUSTMENT_REVIEW','status'=>'RECOGNITION_AND_TAX_REVIEW_REQUIRED',
            'amount'=>null,'lines'=>[],'gp_status'=>'NO_NEW_GP','gl_status'=>'NO_NEW_GL',
            'note'=>'Tidak membuat debit/kredit tanpa bukti penerimaan, pajak, cutoff dan reconciled PO recognition.'];
        return [
            'contract'=>self::CONTRACT,'mode'=>$http?'AUTHORIZED_HTTP_READ_ONLY':'OPERATOR_CLI_READ_ONLY_NO_HTTP_SCOPE',
            'company_code'=>$company,'request_id'=>$id,'request_number'=>(string)$request->request_number,
            'request_status'=>(string)$request->status,'category_code'=>(string)$request->category_code,
            'classification'=>$real?(string)$real->classification:null,
            'i12_completion'=>$completion?['status'=>(string)$completion->status,'document_type'=>$draft?(string)$draft->document_type:null,
                'completed_on'=>(string)$completion->completed_on,'snapshot_linked'=>(bool)($draft&&$review)
                    &&!in_array('I11_I12_SNAPSHOT_LINK_MISMATCH',$issues,true)]:null,
            'i12_intents'=>$intents->map(static fn(object $i):array=>['leg_code'=>(string)$i->leg_code,
                'status'=>(string)$i->status,'has_gp_link'=>!empty($i->general_posting_id)])->all(),
            'variance_evidence'=>$varianceEvidence,
            'bridge_counts'=>['v11_postable'=>$v11,'legacy_postable'=>$legacy,'active_bridge_pt'=>$bridges,'active_policy_b_mappings_pt'=>$maps],
            'policy_b_mapping'=>$policy?($policy['mapping']??[]):null,
            'parity'=> $parity?['warnings'=>$parity['warnings']??[],
                'po_commitment'=>$parity['po_commitment']??null,'stages'=>$parity['stages']??[]]:null,
            'gp_candidates'=>$gpEvidence,'i14_events'=>$i14->map(static fn(object $event):array=>[
                'stage'=>(string)$event->stage,'status'=>(string)$event->status,
                'has_gp_link'=>!empty($event->general_posting_id),'has_gl_link'=>!empty($event->posted_journal_id)])->all(),
            'policy_b_simulation'=>$stages,
            'blocking_codes'=>array_values($issues),'review_notices'=>array_values($cautions),
            'policy_target'=>'PROPOSED_PO_ACCRUAL_V1','policy_approval'=>'UNAPPROVED',
            'preposting_gate'=>'BLOCKED_POLICY_B_SIGNOFF_COA_GL_RECONCILIATION',
            'status'=>$completion?'I12_COMPLETE_FINANCE_REVIEW_REQUIRED':'I12_COMPLETION_REQUIRED',
            'http_user_scope_verified'=>$http,'transfer_proof_content_verified'=>false,
            'accounting_cleared_for_posting'=>false,'database_writes'=>0,'gp_drafts_created'=>0,'gl_writes'=>0,
            'note'=>'Simulasi dan kandidat bukan bukti jurnal sah. Cek rekening, evidence fisik, cutoff, pajak, bridge, AP/GP/GL dan approval Finance Controller per PT. Tidak ada stage/POST endpoint.',
        ];
    }
}
