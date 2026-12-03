<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2FinalContract as Money;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Models\PurchasingV2\{FundRequestV2,FundRequestV2ApprovalTask,FundRequestV2Event};
use App\Models\User;
use App\Services\ErpV11\I14FundExpensePostingService;
use App\Services\Finance\FinanceGeneralPostingService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\{DB,Schema};
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * I12: locked acceptance completion + policy-gated General Posting DRAFT only.
 * Never initiates a transfer, creates Warehouse movement, or posts GL.
 */
final class ErpPdFlowV2I12SettlementService
{
    public function __construct(
        private readonly FundRequestV2MatrixAccessService $matrix,
        private readonly ErpPdFlowV2I11FinalService $final,
        private readonly FinanceGeneralPostingService $generalPosting,
        private readonly I14FundExpensePostingService $v11Guard,
    ) {}

    public function show(User $actor,string $id):array
    {
        $this->schema();$doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $role=$this->access($doc,$actor);
        $draft=DB::table('pur_v2_i11_acceptance_drafts')->where('request_id',$id)->first();
        $review=DB::table('pur_v2_i11_final_reviews')->where('request_id',$id)->orderByDesc('round_no')->first();
        $completion=DB::table('pur_v2_i12_completions')->where('request_id',$id)->first();
        $intents=DB::table('pur_v2_i12_posting_intents')->where('request_id',$id)->orderBy('leg_code')->get();
        $snapshot=$draft?json_decode((string)$draft->locked_snapshot,true):null;
        $canComplete=$role==='FINANCE_REVIEWER'&&$draft&&(string)$draft->status==='DRAFT'
            &&$review&&(string)$review->status==='APPROVED'&&!$completion
            &&(string)$doc->status==='FINAL_APPROVAL';
        $policy=$this->policy();
        $canStage=$role==='FINANCE_APPROVER'&&$completion&&$intents->isNotEmpty()
            &&$intents->every(fn($i)=>(string)$i->status==='POLICY_REVIEW_REQUIRED')
            &&$policy['approved'];
        return ['id'=>$id,'request_number'=>(string)$doc->request_number,
            'company_code'=>(string)$doc->company_code,'status'=>(string)$doc->status,
            'lock_version'=>(int)$doc->lock_version,'actor_role'=>$role,
            'draft'=>$draft?['id'=>(string)$draft->id,'status'=>(string)$draft->status,
                'type'=>(string)$draft->document_type,'reference'=>(string)$draft->draft_reference,
                'amount'=>(string)$draft->actual_total]:null,
            'snapshot'=>$snapshot?['classification'=>(string)$snapshot['classification'],
                'released_amount'=>(string)$snapshot['released_amount'],
                'actual_total'=>(string)$snapshot['actual_total'],
                'difference_amount'=>(string)$snapshot['difference_amount'],
                'additional_amount'=>(string)$snapshot['additional_amount'],
                'refund_amount'=>(string)$snapshot['refund_amount'],
                'documents'=>$snapshot['documents']??[]]:null,
            'completion'=>$completion?['id'=>(string)$completion->id,
                'type'=>(string)$completion->document_type,'status'=>(string)$completion->status,
                'completed_on'=>(string)$completion->completed_on,
                'number'=>(string)($draft->draft_reference ?? ''),
                'note'=>(string)$completion->completion_note,
                'evidence_sha256'=>(string)$completion->evidence_sha256]:null,
            'posting_intents'=>$intents->map(fn($i)=>['leg_code'=>(string)$i->leg_code,
                'amount'=>(string)$i->amount,'status'=>(string)$i->status,
                'source_key'=>(string)$i->source_key,
                'general_posting_id'=>$i->general_posting_id?(string)$i->general_posting_id:null])->all(),
            'accounting_policy'=>$policy,'can_complete'=>$canComplete,'can_stage_gp'=>$canStage];
    }

    /** Read-only official receipt source. I12 is canonical for new GR/SA; I14 legacy rows are separate. */
    public function receiptDocument(User $actor,string $id):array
    {
        $this->schema();
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access($doc,$actor);
        if((string)$doc->mode!=='PENGAJUAN'
            ||!in_array((string)$doc->status,['GR_COMPLETED','SETTLED'],true)) {
            throw new DomainException('Dokumen GR/SA belum diterbitkan.');
        }
        $draft=DB::table('pur_v2_i11_acceptance_drafts')->where('request_id',$id)
            ->where('company_code',(string)$doc->company_code)->first();
        $complete=DB::table('pur_v2_i12_completions')->where('request_id',$id)
            ->where('company_code',(string)$doc->company_code)->first();
        if(!$draft||!$complete||(string)$draft->status!=='COMPLETED'
            ||(string)$complete->status!=='COMPLETED'
            ||(string)$complete->draft_id!==(string)$draft->id
            ||(string)$complete->final_review_id!==(string)$draft->final_review_id
            ||(string)$complete->document_type!==(string)$draft->document_type
            ||!hash_equals((string)$draft->snapshot_sha256,(string)$complete->locked_snapshot_sha256)
            ||!preg_match('/^410[0-9]{12}$/D',(string)$draft->draft_reference)) {
            throw new DomainException('Dokumen penerimaan final tidak konsisten.');
        }
        $snapshot=json_decode((string)$draft->locked_snapshot,true);
        if(!is_array($snapshot)||(string)($snapshot['request_id']??'')!==$id
            ||(string)($snapshot['company_code']??'')!==(string)$doc->company_code
            ||(string)($snapshot['category_code']??'')!==(string)$doc->category_code
            ||(string)($snapshot['acceptance_type']??'')!==(string)$complete->document_type
            ||!in_array((string)$complete->document_type,['GOODS_RECEIPT','SERVICE_ACCEPTANCE'],true)
            ||!is_array($snapshot['lines']??null)||count($snapshot['lines'])===0) {
            throw new DomainException('Rincian penerimaan final tidak valid.');
        }
        $computed=hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
        if(!hash_equals((string)$draft->snapshot_sha256,$computed)) {
            throw new DomainException('Fingerprint rincian penerimaan final berubah.');
        }
        $proof=collect($snapshot['documents']??[])->first(static fn($row)=>(string)($row['id']??'')===(string)$complete->evidence_document_id);
        if(!$proof||!hash_equals((string)($proof['sha256']??''),(string)$complete->evidence_sha256)) {
            throw new DomainException('Bukti penerimaan tidak sesuai snapshot terkunci.');
        }
        return ['type'=>(string)$complete->document_type,'number'=>(string)$draft->draft_reference,
            'company_code'=>(string)$doc->company_code,'request_number'=>(string)$doc->request_number,
            'completed_on'=>(string)$complete->completed_on,'note'=>(string)$complete->completion_note,
            'snapshot'=>$snapshot,'snapshot_sha256'=>(string)$draft->snapshot_sha256];
    }

    public function complete(User $actor,string $id,array $input):array
    {
        [$version,$key]=$this->common($id,$input);
        $note=trim((string)($input['completion_note']??''));
        $date=(string)($input['completed_on']??'');
        $evidenceId=(string)($input['evidence_document_id']??'');
        if(strlen($note)<10||strlen($note)>2000)throw new DomainException('Catatan pemeriksaan fisik/jasa minimal 10 karakter.');
        $verified=filter_var($input['accepted']??false,FILTER_VALIDATE_BOOLEAN);
        if(!$verified)throw new DomainException('Finance reviewer wajib menyatakan penerimaan sesuai bukti.');
        $validDate=FundRequestV2FinanceReviewerService::date($date);
        if(!$validDate||$date>now('Asia/Jakarta')->toDateString())throw new DomainException('Tanggal penerimaan tidak valid/di masa depan.');
        if(!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD',$evidenceId))throw new DomainException('Pilih bukti penerimaan yang ditautkan dari realisasi.');
        $fp=$this->hash([$id,'I12_ACCEPTANCE_COMPLETE',(string)$actor->getKey(),$date,$evidenceId,$note]);
        return DB::transaction(function()use($actor,$id,$version,$key,$note,$date,$evidenceId,$fp){
            $doc=$this->locked($actor,$id,'FINAL_REVIEWER_APPROVE');
            if($old=$this->replay($doc,$actor,$key,$fp,'I12_ACCEPTANCE_COMPLETE'))return $this->result($doc,$old,true);
            $this->version($doc,$version);
            if((string)$doc->status!=='FINAL_APPROVAL')throw new DomainException('Belum ada approval final I11 untuk completion.');
            $draft=DB::table('pur_v2_i11_acceptance_drafts')->where('request_id',$id)->lockForUpdate()->first();
            $review=DB::table('pur_v2_i11_final_reviews')->where('request_id',$id)->orderByDesc('round_no')->lockForUpdate()->first();
            if(!$draft||(string)$draft->status!=='DRAFT'||!$review
                ||(string)$review->id!==(string)$draft->final_review_id
                ||(string)$review->status!=='APPROVED'
                ||(string)$draft->company_code!==(string)$doc->company_code
                ||(string)$review->company_code!==(string)$doc->company_code
                ||(string)$draft->approved_by_user_id!==(string)$review->approver_user_id
                ||(string)$review->reviewer_user_id===(string)$review->approver_user_id) {
                throw new DomainException('Draft/dual approval I11 tidak valid atau sudah selesai.');
            }
            $task=FundRequestV2ApprovalTask::query()->whereKey((string)$review->approval_task_id)->lockForUpdate()->first();
            if(!$task||(string)$task->status!=='APPROVED'||(string)$task->request_id!==$id
                ||(string)$task->step_code!=='FINAL_APPROVAL'
                ||(string)$task->decided_by_user_id!==(string)$review->approver_user_id
                ||(int)$task->round_no!==(int)$review->round_no) {
                throw new DomainException('Task Approver I11 tidak sah.');
            }
            if(DB::table('pur_v2_i12_completions')->where('request_id',$id)->exists())throw new DomainException('Completion sudah tercatat.');
            if(DB::table('pur_v2_goods_receipts')->where('request_id',$id)->exists()
                ||DB::table('pur_v2_finance_settlements')->where('request_id',$id)->exists()){
                throw new DomainException('GR/settlement legacy sudah ada; cegah duplikasi.');
            }
            $current=$this->final->currentSnapshotForCompletion($doc);
            if(!hash_equals((string)$draft->snapshot_sha256,$current['sha'])
                ||!hash_equals((string)$review->snapshot_sha256,$current['sha'])) {
                throw new DomainException('Dokumen/nominal berubah sejak I11; completion dibatalkan.');
            }
            $snapshot=$current['data'];
            $proof=collect($snapshot['documents'])->first(fn($d)=>(string)$d['id']===$evidenceId);
            if(!$proof||empty($proof['sha256']))throw new DomainException('Bukti tidak termasuk snapshot final I11.');
            $dis=DB::table('pur_v2_disbursements')->where('request_id',$id)->first();
            if(!$dis||!$dis->transferred_on||$date<(string)$dis->transferred_on)throw new DomainException('Penerimaan tidak boleh mendahului transfer awal.');
            $next=Machine::next((string)$doc->status,'I12_ACCEPTANCE_COMPLETE',(string)$doc->category_code,(string)$doc->mode);
            // I04: only completed GR/SA receives an official 410 number, never the draft.
            $documentNumber=app(ErpFixPrI04DocumentNumberService::class)
                ->next('GR_SA', 'PENGAJUAN', (string)$doc->category_code, (string)$doc->source_chamber);
            $event=$this->event($doc,$actor,'I12_ACCEPTANCE_COMPLETE',$next,$key,$fp,$note,
                ['draft_id'=>(string)$draft->id,'type'=>(string)$draft->document_type,
                    'document_number'=>$documentNumber,'snapshot_sha256'=>$current['sha'],'evidence_sha256'=>(string)$proof['sha256'],
                    'policy_status'=>'POLICY_REVIEW_REQUIRED']);
            $completionId=(string)Str::ulid();
            DB::table('pur_v2_i12_completions')->insert([
                'id'=>$completionId,'request_id'=>$id,'draft_id'=>(string)$draft->id,
                'final_review_id'=>(string)$review->id,'company_code'=>(string)$doc->company_code,
                'document_type'=>(string)$draft->document_type,'status'=>'COMPLETED',
                'actual_total'=>(string)$snapshot['actual_total'],
                'classification'=>(string)$snapshot['classification'],
                'additional_amount'=>(string)$snapshot['additional_amount'],
                'refund_amount'=>(string)$snapshot['refund_amount'],
                'evidence_document_id'=>$evidenceId,'evidence_sha256'=>(string)$proof['sha256'],
                'locked_snapshot_sha256'=>$current['sha'],'completed_on'=>$date,
                'completion_note'=>$note,'completed_by_user_id'=>(string)$actor->getKey(),
                'completion_event_id'=>(string)$event->getKey(),'created_at'=>now(),'updated_at'=>now(),
            ]);
            DB::table('pur_v2_i11_acceptance_drafts')->where('id',$draft->id)
                ->update(['status'=>'COMPLETED','draft_reference'=>$documentNumber,'updated_at'=>now()]);
            $legs=['INITIAL_ADVANCE'=>(string)$snapshot['released_amount'],
                'REALIZATION'=>(string)$snapshot['actual_total']];
            if((string)$snapshot['classification']==='KURANG')$legs['SHORTFALL_ADVANCE']=(string)$snapshot['additional_amount'];
            if((string)$snapshot['classification']==='LEBIH')$legs['SURPLUS_REFUND']=(string)$snapshot['refund_amount'];
            foreach($legs as $leg=>$amount){
                if(Money::equal($amount,'0.00'))continue;
                DB::table('pur_v2_i12_posting_intents')->insert([
                    'id'=>(string)Str::ulid(),'request_id'=>$id,'completion_id'=>$completionId,
                    'company_code'=>(string)$doc->company_code,'leg_code'=>$leg,
                    'source_key'=>'ERP-PD-V2:I12:'.$id.':'.$leg,
                    'status'=>'POLICY_REVIEW_REQUIRED','amount'=>$amount,'snapshot_sha256'=>$current['sha'],
                    'accounting_model'=>'UNDECIDED','created_at'=>now(),'updated_at'=>now(),
                ]);
            }
            // ERP_RA_V1_I20D: after immutable I12 acceptance, attempt append-only GP drafts.
            // Mapping gaps never undo completed GR/SA.
            DB::afterCommit(static function () use ($doc, $id, $actor): void {
                app(\App\Services\ErpRaV1\ErpRaV1I20dFinalDraftService::class)
                    ->afterEvent((string) $doc->company_code, $id, 'PURCHASE', (string) $actor->getKey());
            });
            return $this->result($doc,$event);
        },3);
    }

    /**
     * One business approval: tax approval is the final approval. The historical
     * I11/I12 tables remain the canonical receipt/PDF/accounting evidence chain;
     * their rows are written atomically, with no extra reviewer/approver action.
     * Caller MUST hold the request row lock and an open database transaction.
     */
    public function issueFromTaxApproval(User $actor,FundRequestV2 $doc,object $tax,FundRequestV2Event $approvalEvent):void
    {
        $this->schema();
        $id=(string)$doc->getKey();
        if((string)$tax->request_id!==$id||(string)$tax->company_code!==(string)$doc->company_code
            ||(string)$tax->status!=='APPROVED'
            ||(string)$tax->approver_user_id!==(string)$actor->getKey()
            ||(string)$tax->reviewer_user_id===(string)$actor->getKey()
            ||(string)$approvalEvent->request_id!==$id
            ||(string)$approvalEvent->action_code!=='I13_TAX_APPROVE'
            ||(string)$approvalEvent->actor_user_id!==(string)$actor->getKey()) {
            throw new DomainException('Persetujuan kajian pajak tidak sah untuk menerbitkan GR/SA.');
        }
        $task=FundRequestV2ApprovalTask::query()->whereKey((string)$tax->current_approval_task_id)
            ->lockForUpdate()->first();
        $decision=DB::table('pur_v2_tax_approval_decisions')->where('tax_review_id',$tax->id)
            ->where('review_round',$tax->review_round)->lockForUpdate()->first();
        if(!$task||!$decision||(string)$task->request_id!==$id
            ||(string)$task->step_code!=='TAX_REVIEW_APPROVAL'
            ||(int)$task->round_no!==(int)$tax->review_round||(string)$task->status!=='APPROVED'
            ||(string)$task->decision!=='APPROVE'
            ||(string)$task->decided_by_user_id!==(string)$actor->getKey()
            ||(string)$task->assigned_role!=='FINANCE'||(string)$task->assigned_access_level!=='APPROVER'
            ||(string)$decision->approval_task_id!==(string)$task->getKey()
            ||(string)$decision->decision!=='APPROVE'
            ||(string)$decision->approver_user_id!==(string)$actor->getKey()
            ||(string)$decision->decision_event_id!==(string)$approvalEvent->getKey()) {
            throw new DomainException('Task dan keputusan pajak tidak konsisten. GR/SA tidak diterbitkan.');
        }
        if(DB::table('pur_v2_final_reviews')->where('request_id',$id)->exists()
            ||DB::table('pur_v2_goods_receipts')->where('request_id',$id)->exists()
            ||DB::table('pur_v2_finance_settlements')->where('request_id',$id)->exists()
            ||DB::table('pur_v2_i11_final_reviews')->where('request_id',$id)->exists()
            ||DB::table('pur_v2_i11_acceptance_drafts')->where('request_id',$id)->exists()
            ||DB::table('pur_v2_i12_completions')->where('request_id',$id)->exists()) {
            throw new DomainException('Penerimaan atau approval final sudah tercatat. Audit sebelum menerbitkan kembali.');
        }
        $snapshot=$this->final->currentSnapshotForCompletion($doc);
        $data=$snapshot['data'];
        $classification=(string)$data['classification'];
        if(($classification==='SESUAI'&&!in_array((string)$doc->status,['REALIZATION_SUBMITTED','FINAL_REVIEW'],true))
            ||($classification!=='SESUAI'&&(string)$doc->status!=='FINAL_REVIEW')) {
            throw new DomainException('Penyelesaian selisih dana harus selesai sebelum penerbitan GR/SA.');
        }
        $documents=collect($data['documents']);
        $proof=$documents->first(static fn($row)=>(string)($row['type']??'')==='SUPPORT'
            &&(string)($row['sha256']??'')!=='');
        if(!$proof)throw new DomainException('Bukti pendukung penerimaan tidak valid.');
        $dis=DB::table('pur_v2_disbursements')->where('request_id',$id)->lockForUpdate()->first();
        $completedOn=now('Asia/Jakarta')->toDateString();
        if(!$dis||!$dis->transferred_on||$completedOn<(string)$dis->transferred_on)
            throw new DomainException('Tanggal penerimaan tidak boleh mendahului transfer dana.');
        $next=Machine::next((string)$doc->status,'I12_ACCEPTANCE_COMPLETE',(string)$doc->category_code,(string)$doc->mode);
        $number=app(ErpFixPrI04DocumentNumberService::class)->next('GR_SA','PENGAJUAN',
            (string)$doc->category_code,(string)$doc->source_chamber);
        $type=(string)$data['acceptance_type'];
        $note='Realisasi dan bukti pendukung disetujui saat persetujuan kajian pajak Finance Approver.';
        $event=$this->event($doc,$actor,'I12_ACCEPTANCE_COMPLETE',$next,
            'P08HF01-GR:'.(string)$approvalEvent->getKey(),
            $this->hash([$id,'AUTO_GR_FROM_TAX',(string)$approvalEvent->getKey(),$snapshot['sha']]),$note,
            ['tax_approval_event_id'=>(string)$approvalEvent->getKey(),
                'document_number'=>$number,'type'=>$type,
                'snapshot_sha256'=>$snapshot['sha'],'evidence_sha256'=>(string)$proof['sha256'],
                'policy_status'=>'POLICY_REVIEW_REQUIRED']);
        $reviewId=(string)Str::ulid();
        DB::table('pur_v2_i11_final_reviews')->insert([
            'id'=>$reviewId,'request_id'=>$id,'company_code'=>(string)$doc->company_code,
            'realization_id'=>(string)$data['realization_id'],'tax_review_id'=>(string)$tax->id,
            'round_no'=>1,'status'=>'APPROVED',
            'locked_snapshot'=>json_encode($data,JSON_THROW_ON_ERROR),'snapshot_sha256'=>$snapshot['sha'],
            'reviewer_user_id'=>(string)$tax->reviewer_user_id,
            'reviewer_note'=>$tax->reviewer_note,'review_event_id'=>(string)$tax->submit_event_id,
            'approval_task_id'=>(string)$task->getKey(),
            'approver_user_id'=>(string)$actor->getKey(),'approver_note'=>$tax->approver_note,
            'decision_event_id'=>(string)$approvalEvent->getKey(),'decided_at'=>now(),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $draftId=(string)Str::ulid();
        DB::table('pur_v2_i11_acceptance_drafts')->insert([
            'id'=>$draftId,'request_id'=>$id,'final_review_id'=>$reviewId,
            'company_code'=>(string)$doc->company_code,'document_type'=>$type,
            'draft_reference'=>$number,'status'=>'COMPLETED','actual_total'=>(string)$data['actual_total'],
            'locked_snapshot'=>json_encode($data,JSON_THROW_ON_ERROR),'snapshot_sha256'=>$snapshot['sha'],
            'approved_by_user_id'=>(string)$actor->getKey(),
            'approval_event_id'=>(string)$approvalEvent->getKey(),'created_at'=>now(),'updated_at'=>now(),
        ]);
        $completionId=(string)Str::ulid();
        DB::table('pur_v2_i12_completions')->insert([
            'id'=>$completionId,'request_id'=>$id,'draft_id'=>$draftId,'final_review_id'=>$reviewId,
            'company_code'=>(string)$doc->company_code,'document_type'=>$type,'status'=>'COMPLETED',
            'actual_total'=>(string)$data['actual_total'],'classification'=>$classification,
            'additional_amount'=>(string)$data['additional_amount'],'refund_amount'=>(string)$data['refund_amount'],
            'evidence_document_id'=>(string)$proof['id'],'evidence_sha256'=>(string)$proof['sha256'],
            'locked_snapshot_sha256'=>$snapshot['sha'],'completed_on'=>$completedOn,
            'completion_note'=>$note,'completed_by_user_id'=>(string)$actor->getKey(),
            'completion_event_id'=>(string)$event->getKey(),'created_at'=>now(),'updated_at'=>now(),
        ]);
        $legs=['INITIAL_ADVANCE'=>(string)$data['released_amount'],'REALIZATION'=>(string)$data['actual_total']];
        if($classification==='KURANG')$legs['SHORTFALL_ADVANCE']=(string)$data['additional_amount'];
        if($classification==='LEBIH')$legs['SURPLUS_REFUND']=(string)$data['refund_amount'];
        foreach($legs as $leg=>$amount){
            if(Money::equal($amount,'0.00'))continue;
            DB::table('pur_v2_i12_posting_intents')->insert([
                'id'=>(string)Str::ulid(),'request_id'=>$id,'completion_id'=>$completionId,
                'company_code'=>(string)$doc->company_code,'leg_code'=>$leg,
                'source_key'=>'ERP-PD-V2:I12:'.$id.':'.$leg,
                'status'=>'POLICY_REVIEW_REQUIRED','amount'=>$amount,'snapshot_sha256'=>$snapshot['sha'],
                'accounting_model'=>'UNDECIDED','created_at'=>now(),'updated_at'=>now(),
            ]);
        }
        DB::afterCommit(static function() use($doc,$id,$actor):void {
            app(\App\Services\ErpRaV1\ErpRaV1I20dFinalDraftService::class)
                ->afterEvent((string)$doc->company_code,$id,'PURCHASE',(string)$actor->getKey());
        });
    }

    /** Optional: guarded finance draft staging. NEVER POST a GL journal. */
    public function stageGpDrafts(User $actor,string $id,array $input):array
    {
        [$version,$key]=$this->common($id,$input);
        $policy=$this->policy();
        if(!$policy['approved'])throw new DomainException('POLICY_B_POSTING_HOLD: jangan stage model ADVANCE I12. Policy B accrual PO, bridge CoA, bank, dan rekonsiliasi GP/GL belum disetujui bersama.');
        $expense=(string)($input['expense_coa_id']??'');
        $advance=(string)($input['advance_coa_id']??'');
        $vat=(string)($input['vat_coa_id']??'');
        $fp=$this->hash([$id,'I12_STAGE_GP_DRAFT',(string)$actor->getKey(),$expense,$advance,$vat,$policy['policy_reference']]);
        return DB::transaction(function()use($actor,$id,$version,$key,$expense,$advance,$vat,$fp,$policy){
            $doc=$this->locked($actor,$id,'FINAL_APPROVER_APPROVE');
            if($old=$this->replay($doc,$actor,$key,$fp,'I12_STAGE_GP_DRAFT'))return $this->result($doc,$old,true);
            $this->version($doc,$version);
            if((string)$doc->status!=='GR_COMPLETED')throw new DomainException('GP hanya bisa disiapkan setelah GR/SA COMPLETE.');
            $completion=DB::table('pur_v2_i12_completions')->where('request_id',$id)->lockForUpdate()->first();
            if(!$completion||(string)$completion->status!=='COMPLETED'||(string)$completion->company_code!==(string)$doc->company_code)
                throw new DomainException('Penerimaan I12 tidak valid.');
            $draft=DB::table('pur_v2_i11_acceptance_drafts')->where('id',$completion->draft_id)->first();
            if(!$draft||(string)$draft->status!=='COMPLETED'||!hash_equals((string)$completion->locked_snapshot_sha256,(string)$draft->snapshot_sha256))
                throw new DomainException('Snapshot GR/SA berubah.');
            $snapshot=json_decode((string)$draft->locked_snapshot,true);
            if(!is_array($snapshot))throw new DomainException('Snapshot final I11 tidak terbaca.');
            Money::assertPostingTax((string)$snapshot['pph']);
            Money::reconcile((string)$snapshot['released_amount'],(string)$snapshot['actual_total'],(string)$snapshot['difference_amount'],
                (string)$snapshot['classification'],(string)$snapshot['additional_amount'],(string)$snapshot['refund_amount']);
            if(!Money::equal((string)$completion->actual_total,(string)$snapshot['actual_total']))throw new DomainException('Jumlah aktual berubah.');
            try{$this->v11Guard->assertNoV11Mix($id);}
            catch(InvalidArgumentException $e){throw new DomainException($e->getMessage(),previous:$e);}
            if(DB::table('pur_v2_finance_settlements')->where('request_id',$id)->exists()
                ||DB::table('finance_general_postings')->where('source_key','like','PURV2:I14:'.$id.':%')->exists()){
                throw new DomainException('Ada posting atau settlement I14 lama; perlu rekonsiliasi sebelum I12.');
            }
            $this->validCoa($advance);$this->validCoa($expense);
            if($advance===$expense||($vat!==''&&in_array($vat,[$advance,$expense],true)))
                throw new DomainException('Akun advance, biaya, dan PPN wajib berbeda.');
            if(!Money::equal((string)$snapshot['ppn'],'0.00')){
                if(!$vat)throw new DomainException('COA PPN masukan wajib dipilih.');
                $this->validCoa($vat);
            }
            $dis=DB::table('pur_v2_disbursements')->where('request_id',$id)->first();
            $short=(string)$snapshot['classification']==='KURANG'
                ?DB::table('pur_v2_shortfalls')->where('request_id',$id)->orderByDesc('round_no')->first():null;
            $surplus=(string)$snapshot['classification']==='LEBIH'
                ?DB::table('pur_v2_surplus_returns')->where('request_id',$id)->orderByDesc('round_no')->first():null;
            if(!$dis||(string)$dis->status!=='RELEASED'||!$dis->proof_sha256)
                throw new DomainException('Transfer awal belum sah.');
            if($short&&((string)$short->status!=='CONFIRMED'||!$short->proof_sha256))throw new DomainException('Transfer kekurangan belum terkonfirmasi.');
            if($surplus&&((string)$surplus->status!=='VERIFIED'||!$surplus->verify_event_id))throw new DomainException('Pengembalian lebih belum diverifikasi.');
            $intents=DB::table('pur_v2_i12_posting_intents')->where('request_id',$id)->lockForUpdate()->orderBy('leg_code')->get();
            if($intents->isEmpty()||$intents->contains(fn($r)=>(string)$r->status!=='POLICY_REVIEW_REQUIRED'
                ||(string)$r->completion_id!==(string)$completion->id
                ||!hash_equals((string)$r->snapshot_sha256,(string)$completion->locked_snapshot_sha256))) {
                throw new DomainException('Draft GP pernah diproses atau intent tidak selaras.');
            }
            $date=(string)$completion->completed_on;
            $balance=(string)$snapshot['actual_total'];
            $initialBank=$this->bankCoa((string)$doc->company_code,(string)$dis->funding_treasury_account_id);
            foreach($intents as $intent){
                $amount=(string)$intent->amount;
                $line=fn(string $coa,string $debit,string $credit)=>['account_id'=>$coa,'debit'=>$debit,'credit'=>$credit];
                $legs=match((string)$intent->leg_code){
                    'INITIAL_ADVANCE'=>[$line($advance,$amount,'0.00'),$line($initialBank,'0.00',$amount)],
                    'SHORTFALL_ADVANCE'=>$short?[$line($advance,$amount,'0.00'),$line($this->bankCoa((string)$doc->company_code,(string)$short->funding_treasury_account_id),'0.00',$amount)]:null,
                    'SURPLUS_REFUND'=>$surplus?[$line($this->bankCoa((string)$doc->company_code,(string)$surplus->receiving_treasury_account_id),$amount,'0.00'),$line($advance,'0.00',$amount)]:null,
                    'REALIZATION'=>array_values(array_filter([
                        $line($expense,(string)$snapshot['dpp'],'0.00'),
                        !Money::equal((string)$snapshot['ppn'],'0.00')?$line($vat,(string)$snapshot['ppn'],'0.00'):null,
                        $line($advance,'0.00',$balance),
                    ])),
                    default=>null,
                };
                if(!$legs||!Money::equal($amount,match((string)$intent->leg_code){
                    'INITIAL_ADVANCE'=>(string)$snapshot['released_amount'],
                    'SHORTFALL_ADVANCE'=>(string)$snapshot['additional_amount'],
                    'SURPLUS_REFUND'=>(string)$snapshot['refund_amount'],
                    'REALIZATION'=>(string)$snapshot['actual_total'],default=>'0.00'}))
                    throw new DomainException('Intent GP tidak cocok dengan angka final.');
                $gp=$this->generalPosting->stageSystem([
                    'source_key'=>(string)$intent->source_key,'source_code'=>'PURCHASING',
                    'source_module'=>'PURCHASING_V2','source_identity'=>$id,
                    'reference_no'=>(string)$draft->draft_reference,'company_code'=>(string)$doc->company_code,
                    'outlet_id'=>$doc->outlet_id,'business_date'=>$date,'journal_date'=>$date,'marking'=>'MARKING',
                    'description'=>'ERP PD I12 '.(string)$intent->leg_code.' · '.(string)$doc->request_number,
                    'metadata'=>['i12_completion_id'=>(string)$completion->id,'leg'=>(string)$intent->leg_code,
                        'snapshot_sha256'=>(string)$completion->locked_snapshot_sha256,'approved_policy'=>$policy['policy_reference']],
                ],$legs,(string)$actor->getKey(),false);
                if((string)($gp['status']??'')!=='DRAFT'||empty($gp['general_posting_id']))
                    throw new DomainException('General Posting bukan DRAFT. Audit manual wajib dilakukan.');
                DB::table('pur_v2_i12_posting_intents')->where('id',$intent->id)->update([
                    'status'=>'DRAFT','accounting_model'=>'ADVANCE','policy_reference'=>$policy['policy_reference'],
                    'general_posting_id'=>(string)$gp['general_posting_id'],
                    'staged_by_user_id'=>(string)$actor->getKey(),'staged_at'=>now(),'updated_at'=>now(),
                ]);
            }
            $event=$this->event($doc,$actor,'I12_STAGE_GP_DRAFT',(string)$doc->status,$key,$fp,'Finance draft saja',[
                'completion_id'=>(string)$completion->id,'legs'=>$intents->pluck('leg_code')->all(),
                'accounting_model'=>'ADVANCE','policy_reference'=>$policy['policy_reference'],'auto_post'=>false,
            ]);
            return $this->result($doc,$event);
        },3);
    }

    private function policy():array
    {
        // I12-HF01: the Finance Owner selected PO accrual (Policy B) as a TARGET,
        // not an accounting authorization. The original I12 ADVANCE draft path
        // would duplicate/misstate the Policy B PO/AP/bank lifecycle. Fail closed
        // even if an older .env enables ERP_PD_I12_GP_DRAFT_ENABLED=true.
        return ['approved'=>false,'accounting_model'=>'POLICY_B_TARGET_PENDING',
            'policy_reference'=>'','gate'=>'POLICY_B_SIGNOFF_COA_BRIDGE_AND_GL_PARITY_REQUIRED',
            'note'=>'GR/SA completion menghasilkan registri intent non-GL. Model ADVANCE dinonaktifkan. Draft GP/GL Policy B menunggu signoff Finance, mapping CoA per PT, bukti bank, dan rekonsiliasi non-duplikasi.'];
    }

    private function bankCoa(string $company,string $treasuryId):string
    {
        $account=DB::table('finance_treasury_accounts')->where('id',$treasuryId)->where('company_code',$company)
            ->where('is_active',true)->first(['finance_coa_id']);
        if(!$account||!$account->finance_coa_id)throw new DomainException('Mapping bank Treasury tidak tersedia untuk PT yang dipilih.');
        $this->validCoa((string)$account->finance_coa_id);
        return (string)$account->finance_coa_id;
    }

    private function validCoa(string $id):void
    {
        if($id===''||!DB::table('finance_chart_of_accounts')->where('id',$id)
            ->where('is_active',true)->where('is_postable',true)->exists())
            throw new DomainException('COA tidak tersedia, tidak aktif, atau bukan akun posting.');
    }

    private function access(FundRequestV2 $doc,User $actor):string
    {
        $this->matrix->assertCanView($doc,$actor);
        $id=(string)$actor->getKey();
        if((string)$doc->requester_user_id===$id){$this->matrix->authorize($doc,'DOCUMENTS_SUPPLIED',$id);return 'REQUESTER';}
        foreach(['FINAL_REVIEWER_APPROVE'=>'FINANCE_REVIEWER','FINAL_APPROVER_APPROVE'=>'FINANCE_APPROVER'] as $action=>$role){
            try{$this->matrix->authorize($doc,$action,$id);return $role;}
            catch(AuthorizationException|DomainException){}
        }
        throw new AuthorizationException('Tidak memiliki akses matriks untuk penerimaan I12.');
    }

    private function locked(User $actor,string $id,string $action):FundRequestV2
    {
        $this->schema();
        $doc=FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        $this->matrix->assertCanView($doc,$actor);
        $this->matrix->authorize($doc,$action,(string)$actor->getKey());
        return $doc;
    }

    private function schema():void
    {
        foreach(['pur_v2_i12_completions','pur_v2_i12_posting_intents','pur_v2_i11_acceptance_drafts'] as $table)
            if(!Schema::hasTable($table))throw new DomainException('Migration I11/I12 belum dijalankan: '.$table);
    }

    private function common(string $id,array $input):array
    {
        $this->schema();$version=(int)($input['expected_version']??-1);$key=(string)($input['idempotency_key']??'');
        FundRequestV2FinanceReviewerService::assertRequestInput($id,$version,$key);
        return [$version,$key];
    }

    private function version(FundRequestV2 $doc,int $version):void
    {
        if((int)$doc->lock_version!==$version)throw new DomainException('Versi pengajuan berubah. Muat ulang.');
    }

    private function hash(mixed $data):string
    {
        return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
    }

    private function replay(FundRequestV2 $doc,User $actor,string $key,string $fp,string $action):?FundRequestV2Event
    {
        $event=FundRequestV2Event::query()->where('request_id',$doc->getKey())->where('idempotency_key',$key)->first();
        if(!$event)return null;
        if((string)$event->action_code!==$action||(string)$event->actor_user_id!==(string)$actor->getKey()
            ||!hash_equals((string)$event->operation_fingerprint,$fp))
            throw new DomainException('Idempotency key sudah digunakan untuk operasi berbeda.');
        return $event;
    }

    private function event(FundRequestV2 $doc,User $actor,string $action,string $next,string $key,
        string $fingerprint,string $note,array $metadata):FundRequestV2Event
    {
        $old=(string)$doc->status;$sequence=(int)$doc->lock_version+1;
        $event=new FundRequestV2Event();
        $event->forceFill(['request_id'=>(string)$doc->getKey(),'sequence_no'=>$sequence,
            'action_code'=>$action,'from_status'=>$old,'to_status'=>$next,
            'actor_user_id'=>(string)$actor->getKey(),
            'actor_snapshot'=>['user_id'=>(string)$actor->getKey(),'name'=>(string)($actor->name??''),'nisj'=>(string)($actor->nisj??'')],
            'reason'=>$note,'idempotency_key'=>$key,'operation_fingerprint'=>$fingerprint,
            'metadata'=>$metadata,'occurred_at'=>now()])->save();
        $doc->forceFill(['status'=>$next,'lock_version'=>$sequence,
            'status_changed_at'=>$next!==$old?now():$doc->status_changed_at])->save();
        return $event;
    }

    private function result(FundRequestV2 $doc,FundRequestV2Event $event,bool $replayed=false):array
    {
        return ['request_id'=>(string)$doc->getKey(),'status'=>(string)$doc->status,
            'event_id'=>(string)$event->getKey(),'lock_version'=>(int)$doc->lock_version,'replayed'=>$replayed];
    }
}

