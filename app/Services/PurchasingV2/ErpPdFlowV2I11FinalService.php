<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2FinalContract as Rules;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Models\PurchasingV2\{FundRequestV2,FundRequestV2ApprovalTask,FundRequestV2Event};
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\{DB,Schema};
use Illuminate\Support\Str;

/** I11 final approval is a commitment to DRAFT only: never creates GR COMPLETED, settlement, or GL. */
final class ErpPdFlowV2I11FinalService
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $matrix) {}

    public function queue(User $actor,string $role,?string $company=null):array
    {
        $this->schema();$action=$this->roleAction($role);
        $company=strtoupper(trim((string)$company));
        if($company!==''&&!in_array($company,['BKJB','MDMF','APB'],true)) throw new DomainException('PT tidak dikenal.');
        $statuses=$role==='reviewer'?['REALIZATION_SUBMITTED','FINAL_REVIEW','FINAL_APPROVAL']:['FINAL_APPROVAL','GR_COMPLETED']; // ERP_PD_FLOW_V2_I12_QUEUE
        $query=FundRequestV2::query()->where('mode','PENGAJUAN')->whereIn('status',$statuses);
        if($company!=='')$query->where('company_code',$company);
        $limit=200;
        $rows=$query->orderBy('status_changed_at')->orderBy('id')->limit($limit+1)->get();$items=[];
        foreach($rows->take($limit) as $doc){
            try{
                $this->matrix->assertCanView($doc,$actor);
                $this->matrix->authorize($doc,$action,(string)$actor->getKey());
                // ERP_PD_FLOW_V2_I12_QUEUE_GUARD: only I11 approved draft/completion may be reopened.
                if($role==='reviewer'&&(string)$doc->status==='FINAL_APPROVAL'
                    &&!DB::table('pur_v2_i11_acceptance_drafts')->where('request_id',$doc->id)->where('status','DRAFT')->exists())continue;
                if($role==='approver'&&(string)$doc->status==='GR_COMPLETED'
                    &&(!Schema::hasTable('pur_v2_i12_completions')
                        ||!DB::table('pur_v2_i12_completions')->where('request_id',$doc->id)->where('status','COMPLETED')->exists()))continue;
                $real=DB::table('pur_v2_realizations')->where('request_id',$doc->id)->first();
                if(!$real)continue;
                // Surplus/shortfall must be visible to Finance as read-only,
                // even though the money branch must finish before any final action.
                $review=$this->latest($doc);
                if($role==='approver'&&!$review)continue;
                if($role==='approver'&&!in_array((string)$review->status,['PENDING_APPROVAL','APPROVED'],true))continue;
                $items[]=$this->summary($doc,$review);
            }catch(AuthorizationException|DomainException){/* strict PT/chamber Matrix boundary */}
        }
        return ['items'=>$items,'has_more'=>$rows->count()>$limit];
    }

    public function show(User $actor,string $id,string $role):array
    {
        $this->schema();$action=$this->roleAction($role);
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->matrix->assertCanView($doc,$actor);
        $this->matrix->authorize($doc,$action,(string)$actor->getKey());
        $review=$this->latest($doc);
        $draft=DB::table('pur_v2_i11_acceptance_drafts')->where('request_id',$id)->first();
        $legacy=DB::table('pur_v2_final_reviews')->where('request_id',$id)->first();
        $canPrepare=$role==='reviewer'&&(string)$doc->status==='REALIZATION_SUBMITTED';
        $canReview=$role==='reviewer'&&(string)$doc->status==='FINAL_REVIEW'&&!$draft;
        $canDecide=$role==='approver'&&(string)$doc->status==='FINAL_APPROVAL'
            &&$review&&(string)$review->status==='PENDING_APPROVAL'&&!$draft
            &&(string)$review->reviewer_user_id!==(string)$actor->getKey();
        $blocked=null;$preview=null;
        if($legacy){$blocked='Ada proses Final Review I14 legacy. Rekonsiliasi manual diperlukan; I11 tidak menimpa historis.';
            $canPrepare=$canReview=$canDecide=false;}
        else if($canPrepare||$canReview||$canDecide){
            try{$preview=$this->evidence($doc,false)['data'];}
            catch(DomainException $e){$blocked=$e->getMessage();$canPrepare=$canReview=false;
                // When evidence is stale, approver may still REJECT back to reviewer.
                if($role!=='approver')$canDecide=false;
            }
            if($canPrepare&&($preview['classification']??'')!=='SESUAI')$canPrepare=false;
        }
        if(!$preview&&$review)$preview=json_decode((string)$review->locked_snapshot,true)?:null;
        if($draft)$preview=json_decode((string)$draft->locked_snapshot,true)?:$preview;
        $realization=DB::table('pur_v2_realizations')->where('request_id',$id)->first();
        return [...$this->summary($doc,$review),'role'=>$role,'blocked_reason'=>$blocked,
            'realization'=>$realization?[
                'classification'=>(string)$realization->classification,
                'actual_total'=>(string)$realization->actual_total,
                'released_amount'=>(string)$realization->released_amount,
            ]:null,
            'can_prepare'=>$canPrepare,'can_review'=>$canReview,'can_decide'=>$canDecide,
            'can_approve'=>$canDecide&&$blocked===null,
            'preview'=>$preview,
            'draft'=>$draft?['id'=>(string)$draft->id,'type'=>(string)$draft->document_type,
                'reference'=>(string)$draft->draft_reference,'status'=>(string)$draft->status,
                'amount'=>(string)$draft->actual_total,'snapshot_sha256'=>(string)$draft->snapshot_sha256]:null,
            'review'=>$review?['id'=>(string)$review->id,'round'=>(int)$review->round_no,
                'status'=>(string)$review->status,'reviewer_note'=>(string)($review->reviewer_note??''),
                'approver_note'=>(string)($review->approver_note??''),
                'snapshot_sha256'=>(string)$review->snapshot_sha256]:null,
            'timeline'=>FundRequestV2Event::query()->where('request_id',$id)->orderBy('sequence_no')
                ->get(['action_code','to_status','actor_snapshot','occurred_at'])->map(fn($e)=>[
                    'action'=>(string)$e->action_code,'status'=>(string)$e->to_status,
                    'actor'=>(array)($e->actor_snapshot??[]),
                    'at'=>$e->occurred_at?->toIso8601String()])->all(),
        ];
    }

    public function prepare(User $actor,string $id,array $input):array
    {
        [$version,$key]=$this->common($id,$input);
        $action='CLASSIFY_EQUAL';$fp=$this->hash([$id,$action,(string)$actor->getKey()]);
        return DB::transaction(function()use($actor,$id,$version,$key,$action,$fp){
            $doc=$this->locked($actor,$id,$action);
            if($event=$this->replay($doc,$actor,$key,$fp,$action))return $this->result($doc,$event,true);
            $this->version($doc,$version);
            if((string)$doc->status!=='REALIZATION_SUBMITTED')throw new DomainException('Rute klasifikasi hanya saat REALIZATION_SUBMITTED.');
            $this->noLegacy($doc);$snapshot=$this->evidence($doc,true);
            if($snapshot['data']['classification']!=='SESUAI')throw new DomainException('Selisih dana wajib diselesaikan lebih dulu.');
            $next=Machine::next((string)$doc->status,$action,(string)$doc->category_code,(string)$doc->mode);
            $event=$this->event($doc,$actor,$action,$next,$key,$fp,'',['sha256'=>$snapshot['sha']]);
            return $this->result($doc,$event);
        },3);
    }

    public function review(User $actor,string $id,array $input):array
    {
        [$version,$key]=$this->common($id,$input);
        $note=trim((string)($input['note']??''));
        if(strlen($note)>2000)throw new DomainException('Catatan review maksimal 2000 karakter.');
        $action='FINAL_REVIEWER_APPROVE';$fp=$this->hash([$id,$action,(string)$actor->getKey(),$note]);
        return DB::transaction(function()use($actor,$id,$version,$key,$note,$action,$fp){
            $doc=$this->locked($actor,$id,$action);
            if($event=$this->replay($doc,$actor,$key,$fp,$action))return $this->result($doc,$event,true);
            $this->version($doc,$version);
            if((string)$doc->status!=='FINAL_REVIEW')throw new DomainException('Dokumen belum pada tahap final review.');
            $this->noLegacy($doc);
            if(DB::table('pur_v2_i11_acceptance_drafts')->where('request_id',$id)->exists())throw new DomainException('Draft penerimaan sudah diterbitkan.');
            $previous=$this->latest($doc,true);
            if($previous&&(string)$previous->status!=='REJECTED')throw new DomainException('Final review sebelumnya belum ditutup.');
            $round=$previous?(int)$previous->round_no+1:1;
            if($round>65535)throw new DomainException('Maksimum putaran review tercapai.');
            $snap=$this->evidence($doc,true);
            $next=Machine::next((string)$doc->status,$action,(string)$doc->category_code,(string)$doc->mode);
            $event=$this->event($doc,$actor,$action,$next,$key,$fp,$note,
                ['snapshot_sha256'=>$snap['sha'],'round'=>$round,'contract'=>'ERP-PD-FLOW-V2-I11']);
            $task=new FundRequestV2ApprovalTask();
            $task->forceFill(['request_id'=>$id,'step_code'=>'FINAL_APPROVAL','round_no'=>$round,
                'status'=>'PENDING','assigned_role'=>'FINANCE','assigned_access_level'=>'APPROVER',
                'metadata'=>['company_code'=>(string)$doc->company_code,
                    'source_chamber'=>(string)$doc->source_chamber,'snapshot_sha256'=>$snap['sha'],
                    'contract'=>'ERP-PD-FLOW-V2-I11']])->save();
            DB::table('pur_v2_i11_final_reviews')->insert([
                'id'=>(string)Str::ulid(),'request_id'=>$id,'company_code'=>(string)$doc->company_code,
                'realization_id'=>$snap['realization_id'],'tax_review_id'=>$snap['tax_review_id'],
                'round_no'=>$round,'status'=>'PENDING_APPROVAL',
                'locked_snapshot'=>json_encode($snap['data'],JSON_THROW_ON_ERROR),
                'snapshot_sha256'=>$snap['sha'],'reviewer_user_id'=>(string)$actor->getKey(),
                'reviewer_note'=>$note?:null,'review_event_id'=>(string)$event->getKey(),
                'approval_task_id'=>(string)$task->getKey(),'created_at'=>now(),'updated_at'=>now(),
            ]);
            return $this->result($doc,$event);
        },3);
    }

    public function decide(User $actor,string $id,array $input):array
    {
        [$version,$key]=$this->common($id,$input);
        $decision=strtoupper(trim((string)($input['decision']??'')));
        $reason=trim((string)($input['reason']??''));
        if(!in_array($decision,['APPROVE','REJECT'],true)
            ||($decision==='REJECT'&&strlen($reason)<5)||strlen($reason)>2000) {
            throw new DomainException('Keputusan atau alasan Final Approver tidak valid.');
        }
        $action=$decision==='APPROVE'?'I11_DRAFT_ACCEPTANCE':'FINAL_APPROVER_REJECT';
        $fp=$this->hash([$id,$action,(string)$actor->getKey(),$reason]);
        return DB::transaction(function()use($actor,$id,$version,$key,$decision,$reason,$action,$fp){
            $doc=$this->locked($actor,$id,'FINAL_APPROVER_APPROVE');
            if($event=$this->replay($doc,$actor,$key,$fp,$action))return $this->result($doc,$event,true);
            $this->version($doc,$version);
            if((string)$doc->status!=='FINAL_APPROVAL')throw new DomainException('Bukan tahap Final Approver.');
            $this->noLegacy($doc);
            $review=$this->latest($doc,true);
            if(!$review||(string)$review->status!=='PENDING_APPROVAL')throw new DomainException('Review I11 belum disiapkan.');
            if((string)$review->company_code!==(string)$doc->company_code
                ||(string)$review->reviewer_user_id===(string)$actor->getKey()) {
                throw new AuthorizationException('Reviewer dan Approver harus berbeda serta sesuai PT.');
            }
            $task=FundRequestV2ApprovalTask::query()->whereKey((string)$review->approval_task_id)->lockForUpdate()->first();
            if(!$task||(string)$task->request_id!==$id||(string)$task->step_code!=='FINAL_APPROVAL'
                ||(int)$task->round_no!==(int)$review->round_no||(string)$task->status!=='PENDING'
                ||(string)$task->assigned_role!=='FINANCE'||(string)$task->assigned_access_level!=='APPROVER'
                ||($task->assigned_user_id&&(string)$task->assigned_user_id!==(string)$actor->getKey())) {
                throw new AuthorizationException('Task Final Approver tidak sesuai assignment.');
            }
            // Rejection must remain available to return an invalid/stale review.
            // Only APPROVE may lock in the exact reviewed evidence fingerprint.
            $current=$decision==='APPROVE'?$this->evidence($doc,true):null;
            if($decision==='APPROVE'&&!hash_equals((string)$review->snapshot_sha256,$current['sha'])) {
                throw new DomainException('Snapshot berubah setelah review. Hentikan approval.');
            }
            if(DB::table('pur_v2_goods_receipts')->where('request_id',$id)->exists()
                ||DB::table('pur_v2_i11_acceptance_drafts')->where('request_id',$id)->exists()
                ||DB::table('pur_v2_finance_settlements')->where('request_id',$id)->exists()) {
                throw new DomainException('GR/SA atau settlement sudah pernah dibuat untuk pengajuan ini.');
            }
            // Approval creates only DRAFT. FINAL_APPROVAL status remains until I12 settlement/completion.
            $next=$decision==='REJECT'
                ?Machine::next((string)$doc->status,'FINAL_APPROVER_REJECT',(string)$doc->category_code,(string)$doc->mode)
                :(string)$doc->status;
            $type=$this->documentType((string)$doc->category_code);
            $taxPendingForFinal=$decision==='APPROVE'
                &&(string)($current['data']['classification']??'')==='LEBIH'
                &&DB::table('pur_v2_tax_reviews')->where('request_id',$id)
                    ->where('status','PENDING_APPROVAL')->exists();
            $event=$this->event($doc,$actor,$action,$next,$key,$fp,$reason,
                ['decision'=>$decision,'snapshot_sha256'=>$current['sha']??(string)$review->snapshot_sha256,
                    'review_id'=>(string)$review->id,'document_type'=>$decision==='APPROVE'?$type:null,
                    'stage'=>$decision==='APPROVE'?'ACCEPTANCE_DRAFT':null,
                    'tax_consolidated_into_final'=>$taxPendingForFinal]);
            if($taxPendingForFinal){
                $tax=DB::table('pur_v2_tax_reviews')->where('request_id',$id)->lockForUpdate()->first();
                if($tax&&(string)$tax->status==='PENDING_APPROVAL'){
                    if((string)$tax->company_code!==(string)$doc->company_code
                        ||(string)$tax->reviewer_user_id===(string)$actor->getKey()
                        ||(string)$tax->id!==(string)$review->tax_review_id) {
                        throw new AuthorizationException('Pajak konsolidasi harus berasal dari reviewer lain dan PT yang sama.');
                    }
                    $taxTask=FundRequestV2ApprovalTask::query()->whereKey((string)$tax->current_approval_task_id)
                        ->lockForUpdate()->first();
                    if(!$taxTask||(string)$taxTask->request_id!==$id
                        ||(string)$taxTask->step_code!=='TAX_REVIEW_APPROVAL'
                        ||(int)$taxTask->round_no!==(int)$tax->review_round
                        ||(string)$taxTask->status!=='PENDING'
                        ||(string)$taxTask->assigned_role!=='FINANCE'
                        ||(string)$taxTask->assigned_access_level!=='APPROVER'
                        ||($taxTask->assigned_user_id!==null
                            &&(string)$taxTask->assigned_user_id!==(string)$actor->getKey())
                        ||DB::table('pur_v2_tax_approval_decisions')->where('tax_review_id',$tax->id)
                            ->where('review_round',$tax->review_round)->exists()){
                        throw new DomainException('Task pajak konsolidasi tidak konsisten atau telah diputuskan.');
                    }
                    // One real final Approver decision closes both tasks atomically.
                    $taxTask->forceFill(['status'=>'APPROVED','decision'=>'APPROVE',
                        'decision_reason'=>'Digabung dalam Final Approval',
                        'decided_by_user_id'=>(string)$actor->getKey(),
                        'actor_snapshot'=>$this->actor($actor),'decided_at'=>now()])->save();
                    DB::table('pur_v2_tax_reviews')->where('id',$tax->id)->update([
                        'status'=>'APPROVED','approver_user_id'=>(string)$actor->getKey(),
                        'approver_note'=>'Disetujui melalui Final Approval yang sama',
                        'decided_at'=>now(),'updated_at'=>now(),
                    ]);
                    DB::table('pur_v2_tax_approval_decisions')->insert([
                        'id'=>(string)Str::ulid(),'tax_review_id'=>(string)$tax->id,
                        'review_round'=>(int)$tax->review_round,
                        'approval_task_id'=>(string)$taxTask->getKey(),
                        'decision'=>'APPROVE','reason'=>'Konsolidasi satu Final Approval',
                        'approver_user_id'=>(string)$actor->getKey(),
                        'decision_event_id'=>(string)$event->getKey(),
                        'decided_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
                    ]);
                }
            }
            $task->forceFill(['status'=>$decision==='APPROVE'?'APPROVED':'REJECTED',
                'decision'=>$decision,'decision_reason'=>$reason?:null,
                'decided_by_user_id'=>(string)$actor->getKey(),'actor_snapshot'=>$this->actor($actor),
                'decided_at'=>now()])->save();
            DB::table('pur_v2_i11_final_reviews')->where('id',$review->id)->update([
                'status'=>$decision==='APPROVE'?'APPROVED':'REJECTED',
                'approver_user_id'=>(string)$actor->getKey(),'approver_note'=>$reason?:null,
                'decision_event_id'=>(string)$event->getKey(),'decided_at'=>now(),'updated_at'=>now(),
            ]);
            if($decision==='APPROVE'){
                $draftId=(string)Str::ulid();
                DB::table('pur_v2_i11_acceptance_drafts')->insert([
                    'id'=>$draftId,'request_id'=>$id,'final_review_id'=>(string)$review->id,
                    'company_code'=>(string)$doc->company_code,'document_type'=>$type,
                    'draft_reference'=>'DRAFT-'.($type==='GOODS_RECEIPT'?'GR':'SA').'-'.strtoupper(substr($draftId,-12)),
                    'status'=>'DRAFT','actual_total'=>$current['data']['actual_total'],
                    'locked_snapshot'=>json_encode($current['data'],JSON_THROW_ON_ERROR),
                    'snapshot_sha256'=>$current['sha'],'approved_by_user_id'=>(string)$actor->getKey(),
                    'approval_event_id'=>(string)$event->getKey(),'created_at'=>now(),'updated_at'=>now(),
                ]);
            }
            return $this->result($doc,$event);
        },3);
    }

    /** I12 revalidates evidence inside its own root-row transaction before completion. */
    public function currentSnapshotForCompletion(FundRequestV2 $doc):array
    {
        return $this->evidence($doc,true);
    }

    private function evidence(FundRequestV2 $doc,bool $lock):array
    {
        $id=(string)$doc->getKey();
        if((string)$doc->mode!=='PENGAJUAN')throw new DomainException('Reimburse belum masuk final approval I11.');
        $category=(string)$doc->category_code;$type=$this->documentType($category);
        $read=function(string $table)use($id,$lock):?object{
            $query=DB::table($table)->where('request_id',$id);
            return $lock?$query->lockForUpdate()->first():$query->first();
        };
        $po=$read('pur_v2_purchase_orders');$dis=$read('pur_v2_disbursements');
        $real=$read('pur_v2_realizations');$tax=$read('pur_v2_tax_reviews');
        $ap=$read('pur_v2_ap_liabilities');
        if(in_array($category,['ASSET','SERVICE'],true)
            &&(!$tax||(string)$tax->status!=='APPROVED')) {
            throw new DomainException('Aset/Jasa memerlukan review pajak GA final; I13 existing belum mengaktifkannya. Tidak boleh menerbitkan GR/SA draft.');
        }
        if(!$po||!$dis||!$real||!$tax||!$ap){
            throw new DomainException('PO, transfer awal, realisasi, pajak atau subledger AP belum lengkap.');
        }
        foreach([$po,$dis,$real,$tax,$ap] as $record){
            if((string)$record->company_code!==(string)$doc->company_code
                ||(string)$record->request_id!==$id)throw new DomainException('Snapshot berasal dari PT/request berbeda.');
        }
        $consolidatedTax=(string)$real->classification==='LEBIH'
            &&(string)$tax->status==='PENDING_APPROVAL'
            &&DB::table('pur_v2_surplus_returns')->where('request_id',$id)
                ->where('status','VERIFIED')->whereNotNull('verify_event_id')
                ->whereExists(function($q):void{
                    $q->selectRaw('1')->from('pur_v2_approval_tasks as t')
                        ->whereColumn('t.id','pur_v2_surplus_returns.approval_task_id')
                        ->whereColumn('t.round_no','pur_v2_surplus_returns.round_no')
                        ->where('t.step_code','SURPLUS_BANK_SELECTION')
                        ->where('t.status','COMPLETED')
                        ->where('t.assigned_role','FINANCE')
                        ->where('t.assigned_access_level','REVIEWER')
                        ->where('t.decision','SELECT_BANK');
                })->exists();
        if(!in_array((string)$po->status,['ISSUED','RELEASED'],true)
            ||(string)$dis->status!=='RELEASED'||!$dis->proof_sha256
            ||!((string)$tax->status==='APPROVED'||$consolidatedTax)
            ||(string)$tax->realization_id!==(string)$real->id
            ||(string)$ap->purchase_order_id!==(string)$po->id
            ||(string)$ap->status!=='PROVISIONAL_UNPAID') {
            throw new DomainException('Transfer, persetujuan pajak, AP atau tautan realisasi belum final.');
        }
        if(!Rules::equal((string)$dis->amount,(string)$real->released_amount)
            ||!Rules::equal((string)$real->actual_total,(string)$tax->invoice_total)) {
            throw new DomainException('Total transfer/realisasi/invoice pajak tidak konsisten.');
        }
        Rules::assertTaxSnapshot((string)$tax->dpp,(int)$tax->ppn_rate_bps,
            (int)$tax->pph_rate_bps,(string)$real->actual_total,
            (string)$tax->ppn_amount,(string)$tax->pph_amount);
        $i09=DB::table('pur_v2_i09_reviewer_snapshots')->where('request_id',$id)->orderByDesc('revision')->first();
        // The adjustment snapshot is optional. It is required only when an adjustment
        // was actually opened; an explicit requester correction must never be bypassed.
        if($i09&&((string)$i09->status!=='ALIGNED'
            ||!Rules::equal((string)$i09->reviewed_actual_total,(string)$real->actual_total))) {
            throw new DomainException('Snapshot reviewer I09 masih belum selaras; koreksi requester harus diselesaikan.');
        }
        $required=json_decode((string)$tax->required_document_types,true)?:[];
        if($i09){
            $i09Docs=json_decode((string)$i09->required_document_types,true)?:[];
            $requiredCompare=$required;$i09Compare=$i09Docs;sort($requiredCompare);sort($i09Compare);
            if($requiredCompare!==$i09Compare
                ||!Rules::equal((string)$i09->dpp,(string)$tax->dpp)
                ||(int)$i09->ppn_rate_bps!==(int)$tax->ppn_rate_bps
                ||(int)$i09->pph_rate_bps!==(int)$tax->pph_rate_bps) {
                throw new DomainException('Angka pajak atau daftar dokumen I13 berbeda dari snapshot reviewer I09.');
            }
        }
        $taxTask=FundRequestV2ApprovalTask::query()->whereKey((string)$tax->current_approval_task_id)->first();
        if(!$taxTask||(string)$taxTask->request_id!==$id
            ||(string)$taxTask->step_code!=='TAX_REVIEW_APPROVAL'
            ||!((string)$taxTask->status==='APPROVED'&&!$consolidatedTax
                ||(string)$taxTask->status==='PENDING'&&$consolidatedTax)
            ||(int)$taxTask->round_no!==(int)$tax->review_round
            ||(string)$taxTask->assigned_role!=='FINANCE'
            ||(string)$taxTask->assigned_access_level!=='APPROVER'
            ||(!$consolidatedTax&&!$taxTask->decided_by_user_id)) {
            throw new DomainException('Approval pajak I13 belum dibuktikan oleh task Approver sah.');
        }
        foreach($required as $kind){
            $docProof=DB::table('pur_v2_tax_documents')->where('tax_review_id',$tax->id)
                ->where('review_round',$tax->review_round)->where('document_type',(string)$kind)
                ->orderByDesc('version_no')->first();
            if(!$docProof||(string)$docProof->status!=='ACCEPTED') {
                throw new DomainException('Dokumen tambahan wajib belum diterima Finance: '.(string)$kind);
            }
        }
        $documents=DB::table('pur_v2_realization_documents')->where('realization_id',$real->id)
            ->orderBy('document_type')->get(['id','document_type','original_name','sha256']);
        if(!$documents->contains(fn($d)=>(string)$d->document_type==='INVOICE')
            ||!$documents->contains(fn($d)=>(string)$d->document_type==='SUPPORT')) {
            throw new DomainException('Invoice dan bukti pendukung asli wajib lengkap.');
        }
        $lines=DB::table('pur_v2_realization_lines')->where('realization_id',$real->id)
            ->orderBy('line_no')->get(['line_no','item_name_snapshot','actual_qty','uom_snapshot','actual_amount'])
            ->map(fn($l)=>['no'=>(int)$l->line_no,'name'=>(string)$l->item_name_snapshot,
                'qty'=>(string)$l->actual_qty,'uom'=>(string)$l->uom_snapshot,
                'amount'=>(string)$l->actual_amount])->all();
        Rules::assertLineTotal(array_column($lines,'amount'),(string)$real->actual_total);
        $extra=null;$refund=null;$bank=null;
        if((string)$real->classification==='KURANG'){
            $short=DB::table('pur_v2_shortfalls')->where('request_id',$id)->orderByDesc('round_no')->first();
            $bank=$read('pur_v2_i10_beneficiaries');
            if(!$short||(string)$short->status!=='CONFIRMED'||!$short->proof_sha256||!$short->confirmed_at
                ||!$bank||(string)$bank->company_code!==(string)$doc->company_code
                ||(string)$bank->status!=='VERIFIED'||!$bank->verified_by_user_id) {
                throw new DomainException('Dana KURANG belum diterima dan rekening tujuan belum diverifikasi.');
            }
            $extra=(string)$short->confirmed_amount;
        }else if((string)$real->classification==='LEBIH'){
            $surplus=DB::table('pur_v2_surplus_returns')->where('request_id',$id)->orderByDesc('round_no')->first();
            if(!$surplus||(string)$surplus->status!=='VERIFIED'||!$surplus->verified_at||!$surplus->verify_event_id){
                throw new DomainException('Pengembalian dana LEBIH belum diverifikasi masuk Finance.');
            }
            $refund=(string)$surplus->verified_amount;
        }
        Rules::reconcile((string)$real->released_amount,(string)$real->actual_total,
            (string)$real->difference_amount,(string)$real->classification,$extra,$refund);
        $ga=null;
        if(in_array($category,['ASSET','SERVICE'],true)){
            $ga=$read('pur_v2_ga_reviews');
            if(!$ga||!in_array((string)$ga->status,['SUBMITTED','CONFIRMED'],true)
                ||(string)$ga->company_code!==(string)$doc->company_code
                ||(string)$real->submitted_by_user_id!==(string)$ga->ga_executor_user_id) {
                throw new DomainException('Penerimaan Aset/Jasa mensyaratkan executor General Affair yang sah.');
            }
        }
        $data=['request_id'=>$id,'number'=>(string)$doc->request_number,
            'company_code'=>(string)$doc->company_code,'outlet_id'=>$doc->outlet_id?(string)$doc->outlet_id:null,
            'source_chamber'=>(string)$doc->source_chamber,'category_code'=>$category,
            'acceptance_type'=>$type,'po_id'=>(string)$po->id,'po_number'=>(string)$po->order_number,
            'realization_id'=>(string)$real->id,'tax_review_id'=>(string)$tax->id,
            'requester_name'=>(string)$doc->requester_name_snapshot,
            'vendor_name'=>(string)$tax->vendor_name,'classification'=>(string)$real->classification,
            'released_amount'=>(string)$dis->amount,'actual_total'=>(string)$real->actual_total,
            'difference_amount'=>(string)$real->difference_amount,
            'additional_amount'=>$extra??'0.00','refund_amount'=>$refund??'0.00',
            'dpp'=>(string)$tax->dpp,'ppn'=>(string)$tax->ppn_amount,'pph'=>(string)$tax->pph_amount,
            'i09_snapshot_id'=>$i09?(string)$i09->id:null,'i09_revision'=>$i09?(int)$i09->revision:null,
            'tax_approval_task_id'=>(string)$tax->current_approval_task_id,
            'initial_transfer_sha256'=>(string)$dis->proof_sha256,
            'beneficiary_fingerprint'=>$bank?(string)$bank->account_fingerprint:null,
            'ga_review_id'=>$ga?(string)$ga->id:null,
            'lines'=>$lines,
            'documents'=>$documents->map(fn($d)=>['id'=>(string)$d->id,
                'type'=>(string)$d->document_type,'name'=>(string)$d->original_name,
                'sha256'=>(string)$d->sha256])->all(),
        ];
        return ['realization_id'=>(string)$real->id,'tax_review_id'=>(string)$tax->id,
            'data'=>$data,'sha'=>$this->hash($data)];
    }

    private function documentType(string $category):string
    {
        return match($category){
            'PURCHASE','ASSET'=>'GOODS_RECEIPT',
            'SERVICE','TRANSPORT_ACCOMMODATION','RESEARCH_TRAINING'=>'SERVICE_ACCEPTANCE',
            default=>throw new DomainException('Kategori pengajuan tidak didukung oleh GR/SA I11.'),
        };
    }
    private function roleAction(string $role):string
    {
        return match($role){'reviewer'=>'FINAL_REVIEWER_APPROVE',
            'approver'=>'FINAL_APPROVER_APPROVE',
            default=>throw new DomainException('Peran final review tidak dikenal.')};
    }
    private function summary(FundRequestV2 $doc,?object $review):array
    {
        return ['id'=>(string)$doc->getKey(),'request_number'=>(string)$doc->request_number,
            'company_code'=>(string)$doc->company_code,'category_code'=>(string)$doc->category_code,
            'source_chamber'=>(string)$doc->source_chamber,'requester'=>(string)$doc->requester_name_snapshot,
            'status'=>(string)$doc->status,'lock_version'=>(int)$doc->lock_version,
            'review_status'=>$review?(string)$review->status:null];
    }
    private function latest(FundRequestV2 $doc,bool $lock=false):?object
    {
        $query=DB::table('pur_v2_i11_final_reviews')->where('request_id',$doc->getKey())
            ->orderByDesc('round_no');
        return $lock?$query->lockForUpdate()->first():$query->first();
    }
    private function noLegacy(FundRequestV2 $doc):void
    {
        if(DB::table('pur_v2_final_reviews')->where('request_id',$doc->getKey())->exists()
            ||DB::table('pur_v2_goods_receipts')->where('request_id',$doc->getKey())->exists()
            ||DB::table('pur_v2_finance_settlements')->where('request_id',$doc->getKey())->exists()) {
            throw new DomainException('Finalisasi I14 legacy terdeteksi; audit dan rekonsiliasi manual dibutuhkan.');
        }
    }
    private function locked(User $actor,string $id,string $action):FundRequestV2
    {
        $this->schema();
        $doc=FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        $this->matrix->assertCanView($doc,$actor);
        $this->matrix->authorize($doc,$action,(string)$actor->getKey());
        return $doc;
    }
    private function common(string $id,array $input):array
    {
        $this->schema();
        $version=(int)($input['expected_version']??-1);$key=(string)($input['idempotency_key']??'');
        FundRequestV2FinanceReviewerService::assertRequestInput($id,$version,$key);
        return [$version,$key];
    }
    private function version(FundRequestV2 $doc,int $version):void
    {
        if((int)$doc->lock_version!==$version)throw new DomainException('Versi pengajuan berubah. Muat ulang.');
    }
    private function schema():void
    {
        foreach(['pur_v2_i11_final_reviews','pur_v2_i11_acceptance_drafts',
            'pur_v2_i09_reviewer_snapshots','pur_v2_i10_beneficiaries'] as $table){
            if(!Schema::hasTable($table))throw new DomainException("Migration {$table} belum dijalankan.");
        }
    }
    private function hash(mixed $data):string
    {
        return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
    }
    private function replay(FundRequestV2 $doc,User $actor,string $key,string $fp,string $action):?FundRequestV2Event
    {
        $event=FundRequestV2Event::query()->where('request_id',$doc->getKey())
            ->where('idempotency_key',$key)->first();
        if(!$event)return null;
        if((string)$event->action_code!==$action||(string)$event->actor_user_id!==(string)$actor->getKey()
            ||!hash_equals((string)$event->operation_fingerprint,$fp)) {
            throw new DomainException('Idempotency key sudah dipakai untuk operasi berbeda.');
        }
        return $event;
    }
    private function event(FundRequestV2 $doc,User $actor,string $action,string $next,string $key,
        string $fingerprint,string $note,array $metadata):FundRequestV2Event
    {
        $old=(string)$doc->status;$sequence=(int)$doc->lock_version+1;
        $event=new FundRequestV2Event();
        $event->forceFill(['request_id'=>(string)$doc->getKey(),'sequence_no'=>$sequence,
            'action_code'=>$action,'from_status'=>$old,'to_status'=>$next,
            'actor_user_id'=>(string)$actor->getKey(),'actor_snapshot'=>$this->actor($actor),
            'reason'=>$note?:null,'idempotency_key'=>$key,'operation_fingerprint'=>$fingerprint,
            'metadata'=>$metadata,'occurred_at'=>now()])->save();
        $doc->forceFill(['status'=>$next,'lock_version'=>$sequence,
            'status_changed_at'=>$old===$next?$doc->status_changed_at:now()])->save();
        return $event;
    }
    private function actor(User $actor):array
    {
        return ['user_id'=>(string)$actor->getKey(),'name'=>(string)($actor->name??''),
            'nisj'=>(string)($actor->nisj??'')];
    }
    private function result(FundRequestV2 $doc,FundRequestV2Event $event,bool $replayed=false):array
    {
        return ['request_id'=>(string)$doc->getKey(),'status'=>(string)$doc->status,
            'event_id'=>(string)$event->getKey(),'lock_version'=>(int)$doc->lock_version,
            'replayed'=>$replayed];
    }
}

