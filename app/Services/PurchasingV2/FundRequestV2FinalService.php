<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2FinalContract as FinalRule;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Models\PurchasingV2\{FundRequestV2,FundRequestV2ApprovalTask,FundRequestV2Event};
use App\Models\User;
use App\Services\Finance\FinanceGeneralPostingService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** I14 final approval + immutable GR, optional single-source unified Finance GL posting. */
final class FundRequestV2FinalService
{
    public function __construct(
        private readonly FundRequestV2MatrixAccessService $access,
        private readonly FinanceGeneralPostingService $generalPosting,
    ) {}

    public function queue(User $actor,string $role,?string $company=null):array
    {
        $this->enabled();
        if (!in_array($role,['reviewer','approver','settlement'],true)) throw new DomainException('Peran antrean penyelesaian Finance tidak dikenal.');
        $company=strtoupper(trim((string)$company));
        if ($company!==''&&!in_array($company,['BKJB','MDMF','APB'],true)) throw new DomainException('PT tidak valid.');
        $statuses=match($role){'reviewer'=>['REALIZATION_SUBMITTED','FINAL_REVIEW'],
            'approver'=>['FINAL_APPROVAL'],default=>['GR_COMPLETED']};
        $action=$role==='reviewer'?'FINAL_REVIEWER_APPROVE':'FINAL_APPROVER_APPROVE';
        $q=FundRequestV2::query()->where('mode','PENGAJUAN')
            ->whereNotIn('category_code',['ASSET','SERVICE'])->whereIn('status',$statuses);
        if ($company!=='') $q->where('company_code',$company);
        $limit=max(20,min(400,(int)config('purchasing_v2_i14.queue_scan_limit',400)));
        $rows=$q->orderBy('status_changed_at')->orderBy('id')->limit($limit+1)->get();
        $items=[];
        foreach($rows->take($limit) as $doc){
            try{
                $this->access->assertCanView($doc,$actor);
                $this->access->authorize($doc,$action,(string)$actor->getKey());
                if ($role==='reviewer' && (string)$doc->status==='REALIZATION_SUBMITTED'
                    && !DB::table('pur_v2_realizations')->where('request_id',$doc->id)
                        ->where('classification','SESUAI')->exists()) continue;
                if ($role==='settlement'&&!DB::table('pur_v2_finance_settlements')
                    ->where('request_id',$doc->id)->where('status','PENDING_POSTING')->exists()) continue;
                $items[]=$this->basic($doc);
            }catch(AuthorizationException|DomainException){/* no cross-PT leakage */}
        }
        return ['items'=>$items,'has_more'=>$rows->count()>$limit];
    }

    public function show(User $actor,string $id):array
    {
        $this->enabled();
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access->assertCanView($doc,$actor);
        if (!$this->can($doc,$actor,'FINAL_REVIEWER_APPROVE')
            && !$this->can($doc,$actor,'FINAL_APPROVER_APPROVE')
            && (string)$doc->requester_user_id!==(string)$actor->getKey()) {
            throw new AuthorizationException('Tidak memiliki akses ke penyelesaian Finance.');
        }
        $review=DB::table('pur_v2_final_reviews')->where('request_id',$id)->first();
        $gr=DB::table('pur_v2_goods_receipts')->where('request_id',$id)->first();
        $settlement=DB::table('pur_v2_finance_settlements')->where('request_id',$id)->first();
        $legs=$settlement?DB::table('pur_v2_settlement_legs')->where('settlement_id',$settlement->id)
            ->orderBy('leg_code')->get(['leg_code','amount','source_key','journal_no','posted_at'])->all():[];
        $real=DB::table('pur_v2_realizations')->where('request_id',$id)->first();
        $tax=DB::table('pur_v2_tax_reviews')->where('request_id',$id)->first();
        $po=DB::table('pur_v2_purchase_orders')->where('request_id',$id)->first();
        $events=FundRequestV2Event::query()->where('request_id',$id)->orderBy('sequence_no')->get();
        return [...$this->basic($doc),
            'purchase_order'=>$po?['number'=>(string)$po->order_number,'total'=>(string)$po->estimated_total]:null,
            'realization'=>$real?['classification'=>(string)$real->classification,
                'released'=>(string)$real->released_amount,'actual'=>(string)$real->actual_total,
                'difference'=>(string)$real->difference_amount]:null,
            'tax'=>$tax?['status'=>(string)$tax->status,'vendor'=>(string)$tax->vendor_name,
                'dpp'=>(string)$tax->dpp,'ppn'=>(string)$tax->ppn_amount,'pph'=>(string)$tax->pph_amount,
                'gross'=>(string)$tax->invoice_total]:null,
            'review'=>$review?['status'=>(string)$review->status,'round'=>(int)$review->round_no,
                'reviewer_note'=>(string)($review->reviewer_note??''),
                'approver_note'=>(string)($review->approver_note??'')]:null,
            'gr'=>$gr?['number'=>(string)$gr->goods_receipt_number,'status'=>(string)$gr->status,
                'actual_total'=>(string)$gr->actual_total,'completed_at'=>(string)$gr->completed_at]:null,
            'settlement'=>$settlement?['status'=>(string)$settlement->status,
                'number'=>(string)$settlement->settlement_number,'legs'=>$legs]:null,
            'accounts'=>$this->can($doc,$actor,'FINAL_APPROVER_APPROVE') && (string)$doc->status==='GR_COMPLETED'
                ?$this->accounts((string)$doc->company_code):[],
            'can_prepare'=>(string)$doc->status==='REALIZATION_SUBMITTED'
                && $real && (string)$real->classification==='SESUAI'
                && $tax && (string)$tax->status==='APPROVED'
                && $this->can($doc,$actor,'CLASSIFY_EQUAL'),
            'can_review'=>(string)$doc->status==='FINAL_REVIEW' && $this->can($doc,$actor,'FINAL_REVIEWER_APPROVE'),
            'can_approve'=>(string)$doc->status==='FINAL_APPROVAL' && $this->can($doc,$actor,'FINAL_APPROVER_APPROVE')
                && $review && (string)$review->reviewer_user_id!==(string)$actor->getKey(),
            'can_settle'=>(string)$doc->status==='GR_COMPLETED' && $settlement
                && (string)$settlement->status==='PENDING_POSTING'
                && $this->can($doc,$actor,'FINAL_APPROVER_APPROVE'),
            'gl_enabled'=>config('purchasing_v2_i14.posting_enabled')===true,
            'timeline'=>$events->map(fn($e)=>['action'=>(string)$e->action_code,
                'status'=>(string)$e->to_status,'actor'=>(array)($e->actor_snapshot??[]),
                'reason'=>(string)($e->reason??''),'at'=>$e->occurred_at?->toIso8601String()])->all(),
        ];
    }

    /** I10 / I13 do not automatically classify a matching release. Advance it once. */
    public function prepareEqual(User $actor,string $id,array $input):array
    {
        $this->enabled();
        [$version,$key]=$this->common($id,$input);
        $fp=$this->fingerprint(['CLASSIFY_EQUAL',$id,(string)$actor->getKey()]);
        return DB::transaction(function()use($actor,$id,$version,$key,$fp):array {
            $doc=$this->locked($actor,$id,'CLASSIFY_EQUAL');
            if($event=$this->replay($doc,$actor,$key,$fp,'CLASSIFY_EQUAL')) return $this->response($doc,$event,true);
            $this->assertVersion($doc,$version);
            if((string)$doc->status!=='REALIZATION_SUBMITTED') throw new DomainException('Hanya realisasi sesuai menunggu klasifikasi.');
            $snap=$this->evidence($doc,true);
            if($snap['data']['classification']!=='SESUAI') throw new DomainException('Selisih dana wajib ditindaklanjuti melalui persetujuan Finance.');
            $next=Machine::next((string)$doc->status,'CLASSIFY_EQUAL',(string)$doc->category_code,(string)$doc->mode);
            $event=$this->event($doc,$actor,'CLASSIFY_EQUAL',$next,$key,$fp,'',
                ['snapshot_sha256'=>$snap['sha']]);
            return $this->response($doc,$event);
        },3);
    }

    public function review(User $actor,string $id,array $input):array
    {
        $this->enabled();
        // ERP_PD_FLOW_V2_I11_LEGACY_REVIEW_GATE: migrate via I11, never produce old completed GR.
        if(Schema::hasTable('pur_v2_i11_final_reviews')) {
            throw new DomainException('Gunakan Final Reviewer I11 untuk snapshot dan draft GR/SA.');
        }
        [$version,$key]=$this->common($id,$input);
        $note=trim((string)($input['note']??''));
        if(strlen($note)>2000) throw new DomainException('Catatan review maksimal 2000 karakter.');
        $fp=$this->fingerprint(['I14_FINAL_REVIEW',$id,(string)$actor->getKey(),$note]);
        return DB::transaction(function()use($actor,$id,$version,$key,$note,$fp):array {
            $doc=$this->locked($actor,$id,'FINAL_REVIEWER_APPROVE');
            if($event=$this->replay($doc,$actor,$key,$fp,'FINAL_REVIEWER_APPROVE')) return $this->response($doc,$event,true);
            $this->assertVersion($doc,$version);
            if((string)$doc->status!=='FINAL_REVIEW') throw new DomainException('Dokumen belum pada tahap Final Review.');
            $snapshot=$this->evidence($doc,true);
            $prev=DB::table('pur_v2_final_reviews')->where('request_id',$id)->lockForUpdate()->first();
            if($prev && (string)$prev->status!=='REJECTED') throw new DomainException('Final review sebelumnya masih berjalan.');
            $round=$prev?(int)$prev->round_no+1:1;
            if($round>65535) throw new DomainException('Maksimum revisi final tercapai.');
            $next=Machine::next((string)$doc->status,'FINAL_REVIEWER_APPROVE',(string)$doc->category_code,(string)$doc->mode);
            $event=$this->event($doc,$actor,'FINAL_REVIEWER_APPROVE',$next,$key,$fp,$note,
                ['snapshot_sha256'=>$snapshot['sha'],'round'=>$round]);
            $task=new FundRequestV2ApprovalTask();
            $task->forceFill(['request_id'=>$id,'step_code'=>'FINAL_APPROVAL','round_no'=>$round,
                'status'=>'PENDING','assigned_role'=>'FINANCE','assigned_access_level'=>'APPROVER',
                'metadata'=>['company_code'=>(string)$doc->company_code,'source_chamber'=>(string)$doc->source_chamber,
                    'snapshot_sha256'=>$snapshot['sha']]])->save();
            $row=['request_id'=>$id,'realization_id'=>$snapshot['realization_id'],
                'tax_review_id'=>$snapshot['tax_review_id'],'company_code'=>(string)$doc->company_code,
                'round_no'=>$round,'status'=>'PENDING_APPROVAL','financial_snapshot'=>json_encode($snapshot['data'],JSON_THROW_ON_ERROR),
                'snapshot_sha256'=>$snapshot['sha'],'reviewer_note'=>$note?:null,
                'reviewer_user_id'=>(string)$actor->getKey(),'review_event_id'=>(string)$event->getKey(),
                'approval_task_id'=>(string)$task->getKey(),'approver_user_id'=>null,
                'approver_note'=>null,'decision_event_id'=>null,'decided_at'=>null,'updated_at'=>now()];
            if($prev) DB::table('pur_v2_final_reviews')->where('id',$prev->id)->update($row);
            else DB::table('pur_v2_final_reviews')->insert(['id'=>(string)Str::ulid(),'created_at'=>now(),...$row]);
            return $this->response($doc,$event);
        },3);
    }

    public function decide(User $actor,string $id,array $input):array
    {
        $this->enabled();
        // ERP_PD_FLOW_V2_I11_LEGACY_APPROVER_GATE: direct GR COMPLETED is prohibited.
        if(Schema::hasTable('pur_v2_i11_final_reviews')) {
            throw new DomainException('Final Approval I14 lama ditahan; gunakan I11 (DRAFT only).');
        }
        [$version,$key]=$this->common($id,$input);
        $decision=strtoupper(trim((string)($input['decision']??'')));
        $reason=trim((string)($input['reason']??''));
        if(!in_array($decision,['APPROVE','REJECT'],true)||($decision==='REJECT'&&strlen($reason)<5)||strlen($reason)>2000) {
            throw new DomainException('Keputusan atau alasan Final Approval tidak valid.');
        }
        $action=$decision==='APPROVE'?'FINAL_APPROVER_APPROVE':'FINAL_APPROVER_REJECT';
        $fp=$this->fingerprint([$action,$id,(string)$actor->getKey(),$reason]);
        return DB::transaction(function()use($actor,$id,$version,$key,$decision,$reason,$action,$fp):array {
            $doc=$this->locked($actor,$id,$action);
            if($event=$this->replay($doc,$actor,$key,$fp,$action)) return $this->response($doc,$event,true);
            $this->assertVersion($doc,$version);
            if((string)$doc->status!=='FINAL_APPROVAL') throw new DomainException('Tidak sedang menunggu Final Approver.');
            $review=DB::table('pur_v2_final_reviews')->where('request_id',$id)->lockForUpdate()->first();
            if(!$review||(string)$review->status!=='PENDING_APPROVAL') throw new DomainException('Final Review belum siap.');
            if((string)$review->reviewer_user_id===(string)$actor->getKey()) throw new AuthorizationException('Reviewer tidak boleh menjadi Final Approver yang sama.');
            $task=FundRequestV2ApprovalTask::query()->whereKey((string)$review->approval_task_id)->lockForUpdate()->first();
            if(!$task || (string)$task->request_id!==$id || (string)$task->step_code!=='FINAL_APPROVAL'
                || (int)$task->round_no!==(int)$review->round_no || (string)$task->status!=='PENDING'
                ||(string)$task->assigned_role!=='FINANCE'||(string)$task->assigned_access_level!=='APPROVER'
                ||($task->assigned_user_id && (string)$task->assigned_user_id!==(string)$actor->getKey())) {
                throw new DomainException('Approval task sudah selesai atau tidak sesuai penugasan.');
            }
            $snapshot=$this->evidence($doc,true);
            if(!hash_equals((string)$review->snapshot_sha256,$snapshot['sha'])) {
                throw new DomainException('Snapshot final berubah setelah reviewer menyetujui; approval dibatalkan.');
            }
            $next=Machine::next((string)$doc->status,$action,(string)$doc->category_code,(string)$doc->mode);
            $event=$this->event($doc,$actor,$action,$next,$key,$fp,$reason,
                ['round'=>(int)$review->round_no,'tax_review_id'=>$snapshot['tax_review_id'],
                    'snapshot_sha256'=>$snapshot['sha'],'decision'=>$decision]);
            $task->forceFill(['status'=>$decision==='APPROVE'?'APPROVED':'REJECTED','decision'=>$decision,
                'decision_reason'=>$reason?:null,'decided_by_user_id'=>(string)$actor->getKey(),
                'actor_snapshot'=>$this->actor($actor),'decided_at'=>now()])->save();
            DB::table('pur_v2_final_reviews')->where('id',$review->id)->update([
                'status'=>$decision==='APPROVE'?'APPROVED':'REJECTED',
                'approver_user_id'=>(string)$actor->getKey(),'approver_note'=>$reason?:null,
                'decision_event_id'=>(string)$event->getKey(),'decided_at'=>now(),'updated_at'=>now()]);
            if($decision==='APPROVE') {
                if(DB::table('pur_v2_goods_receipts')->where('request_id',$id)->exists()) {
                    throw new DomainException('GR untuk pengajuan ini sudah diterbitkan.');
                }
                $grId=(string)Str::ulid();$settlementId=(string)Str::ulid();
                $snapshotData=$snapshot['data'];
                DB::table('pur_v2_goods_receipts')->insert([
                    'id'=>$grId,'request_id'=>$id,'purchase_order_id'=>$snapshotData['po_id'],
                    'realization_id'=>$snapshot['realization_id'],'final_review_id'=>(string)$review->id,
                    'goods_receipt_number'=>app(ErpFixPrI04DocumentNumberService::class)
                        ->next('GR_SA', 'PENGAJUAN', (string)$doc->category_code, (string)$doc->source_chamber),
                    'company_code'=>(string)$doc->company_code,'category_code'=>(string)$doc->category_code,
                    'status'=>'COMPLETED','actual_total'=>$snapshotData['actual_total'],
                    'line_snapshot'=>json_encode($snapshotData['lines'],JSON_THROW_ON_ERROR),
                    'document_snapshot'=>json_encode($snapshotData['documents'],JSON_THROW_ON_ERROR),
                    'financial_snapshot'=>json_encode($snapshotData,JSON_THROW_ON_ERROR),
                    'snapshot_sha256'=>$snapshot['sha'],'approved_by_user_id'=>(string)$actor->getKey(),
                    'approval_event_id'=>(string)$event->getKey(),'completed_at'=>now(),
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
                $ap=DB::table('pur_v2_ap_liabilities')->where('request_id',$id)->lockForUpdate()->first();
                if(!$ap||(string)$ap->status!=='PROVISIONAL_UNPAID'
                    ||(string)$ap->company_code!==(string)$doc->company_code) {
                    throw new DomainException('Hutang sementara tidak dapat direkonsiliasi.');
                }
                DB::table('pur_v2_finance_settlements')->insert([
                    'id'=>$settlementId,'request_id'=>$id,'goods_receipt_id'=>$grId,'ap_liability_id'=>(string)$ap->id,
                    'company_code'=>(string)$doc->company_code,'status'=>'PENDING_POSTING',
                    'settlement_number'=>'ST-V2-'.strtoupper(substr($settlementId,-12)),
                    'actual_amount'=>$snapshotData['actual_total'],
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
            }
            return $this->response($doc,$event);
        },3);
    }

    public function settle(User $actor,string $id,array $input):array
    {
        $this->enabled();
        // ERP_PD_FLOW_V2_I11_LEGACY_POSTING_GATE: I11 draft must be completed only via approved I12.
        if(Schema::hasTable('pur_v2_i11_acceptance_drafts')
            && DB::table('pur_v2_i11_acceptance_drafts')->where('request_id',$id)->exists()) {
            throw new DomainException('Draft penerimaan I11 belum boleh langsung diposting lewat settlement legacy I14.');
        }
        // ERP V11 I14: never auto-post a PRv2 settlement already staged on V11.
        app(\App\Services\ErpV11\I14FundExpensePostingService::class)->assertNoV11Mix($id);
        if(config('purchasing_v2_i14.posting_enabled')!==true) {
            throw new AuthorizationException('Posting Finance belum aktif. Administrator perlu memverifikasi akun COA dan rekening yang digunakan.');
        }
        [$version,$key]=$this->common($id,$input);
        $expense=(string)($input['expense_coa_id']??'');
        $advance=(string)($input['advance_coa_id']??'');
        $vat=(string)($input['vat_coa_id']??'');
        $marking=strtoupper(trim((string)($input['marking']??'MARKING')));
        if(!in_array($marking,['MARKING','UNMARKING'],true)) throw new DomainException('Marking tidak valid.');
        $fp=$this->fingerprint(['I14_SETTLE',$id,(string)$actor->getKey(),$expense,$advance,$vat,$marking]);
        return DB::transaction(function()use($actor,$id,$version,$key,$expense,$advance,$vat,$marking,$fp):array {
            $doc=$this->locked($actor,$id,'FINAL_APPROVER_APPROVE');
            if($event=$this->replay($doc,$actor,$key,$fp,'SETTLE')) return $this->response($doc,$event,true);
            $this->assertVersion($doc,$version);
            if((string)$doc->status!=='GR_COMPLETED') throw new DomainException('GR belum disetujui atau transaksi sudah settled.');
            $st=DB::table('pur_v2_finance_settlements')->where('request_id',$id)->lockForUpdate()->first();
            if(!$st || (string)$st->status!=='PENDING_POSTING') throw new DomainException('Settlement sudah diposting atau belum tersedia.');
            $gr=DB::table('pur_v2_goods_receipts')->where('id',$st->goods_receipt_id)->first();
            if(!$gr || (string)$gr->status!=='COMPLETED') throw new DomainException('Dokumen GR tidak valid.');
            $snap=$this->evidence($doc,true);
            if(!hash_equals((string)$gr->snapshot_sha256,$snap['sha'])
                || !FinalRule::equal((string)$st->actual_amount,(string)$snap['data']['actual_total'])) {
                throw new DomainException('Snapshot GR/realisasi berubah setelah approval.');
            }
            FinalRule::assertPostingTax((string)$snap['data']['pph']);
            foreach([$expense,$advance] as $coa) $this->validCoa($coa);
            if($expense===$advance) throw new DomainException('COA expense dan uang muka tidak boleh sama.');
            if(!FinalRule::equal((string)$snap['data']['ppn'],'0.00')){
                $this->validCoa($vat);
                if(in_array($vat,[$expense,$advance],true)) throw new DomainException('COA pajak masukan harus berbeda.');
            } elseif($vat!=='') $this->validCoa($vat);
            // Expense must not be the bank or advance clearing account for the same transaction.
        $bankIds=[(string)$snap['data']['initial_bank_id']];
        foreach(['shortfall_bank_id','surplus_bank_id'] as $keyBank) {
            if(!empty($snap['data'][$keyBank])) $bankIds[]=(string)$snap['data'][$keyBank];
        }
        foreach($bankIds as $treasury) {
            $bankCoa=$this->bankCoa((string)$doc->company_code,$treasury);
            if(in_array($bankCoa,[$expense,$advance,$vat],true)) {
                throw new DomainException('COA Expense/Uang Muka/PPN tidak boleh menggunakan akun Bank Treasury.');
            }
        }
        $postings=$this->ledgerLegs($doc,$snap['data'],$expense,$advance,$vat);
            if(!$postings) throw new DomainException('Tidak ada entri Finance untuk diselesaikan.');
            $mapping=['expense'=>$expense,'advance'=>$advance,'vat'=>$vat,'marking'=>$marking,
                'legs'=>array_map(fn($l)=>['code'=>$l['code'],'amount'=>$l['amount'],'lines'=>$l['lines']],$postings)];
            $mappingHash=$this->fingerprint($mapping);
            foreach($postings as $leg) {
                // Finance Unified Posting F01 is the ONLY path to finance_journal_entries.
                $businessDate=$leg['business_date'] ?: now('Asia/Makassar')->toDateString();
                $posted=$this->generalPosting->stageSystem([
                    'source_key'=>$leg['source_key'],'source_code'=>'PURCHASING','source_module'=>'PURCHASING_V2',
                    'source_identity'=>$id,'reference_no'=>(string)$gr->goods_receipt_number,
                    'company_code'=>(string)$doc->company_code,
                    'outlet_id'=>$doc->scope_type==='OUTLET'?(string)$doc->outlet_id:null,
                    'marking'=>$marking,'business_date'=>$businessDate,'journal_date'=>$businessDate,
                    'description'=>'ERP PUR V2 '.$leg['code'].' / '.(string)$doc->request_number,
                    'metadata'=>['request_id'=>$id,'goods_receipt_id'=>(string)$gr->id,
                        'settlement_id'=>(string)$st->id,'leg'=>$leg['code'],'mapping_sha256'=>$mappingHash],
                ],$leg['lines'],(string)$actor->getKey(),true);
                if(($posted['status']??'')!=='POSTED'||empty($posted['general_posting_id'])
                    ||empty($posted['journal_entry_id'])||empty($posted['journal_no'])) {
                    throw new DomainException('Finance Unified Posting tidak mengonfirmasi journal POSTED.');
                }
                DB::table('pur_v2_settlement_legs')->insert([
                    'id'=>(string)Str::ulid(),'settlement_id'=>(string)$st->id,
                    'leg_code'=>$leg['code'],'source_key'=>$leg['source_key'],
                    'amount'=>$leg['amount'],'line_snapshot'=>json_encode($leg['lines'],JSON_THROW_ON_ERROR),
                    'general_posting_id'=>(string)$posted['general_posting_id'],
                    'journal_entry_id'=>(string)$posted['journal_entry_id'],
                    'journal_no'=>(string)$posted['journal_no'],'posted_at'=>now(),
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
            }
            $next=Machine::next((string)$doc->status,'SETTLE',(string)$doc->category_code,(string)$doc->mode);
            $event=$this->event($doc,$actor,'SETTLE',$next,$key,$fp,'',
                ['settlement_id'=>(string)$st->id,'mapping_sha256'=>$mappingHash,'leg_count'=>count($postings)]);
            DB::table('pur_v2_finance_settlements')->where('id',$st->id)->update([
                'status'=>'POSTED','account_mapping_snapshot'=>json_encode($mapping,JSON_THROW_ON_ERROR),
                'mapping_sha256'=>$mappingHash,'posted_by_user_id'=>(string)$actor->getKey(),
                'settle_event_id'=>(string)$event->getKey(),'posted_at'=>now(),'updated_at'=>now(),
            ]);
            DB::table('pur_v2_ap_liabilities')->where('id',$st->ap_liability_id)->update([
                'status'=>'ADVANCE_CLOSED','settled_amount'=>(string)$snap['data']['actual_total'],
                // Provisional AP was not booked to GL at I08. Do not pretend it was reversed.
                'gl_posting_status'=>'NO_AP_GL','updated_at'=>now(),
            ]);
            $doc->forceFill(['closed_at'=>now()])->save();
            return $this->response($doc,$event);
        },3);
    }

    private function ledgerLegs(FundRequestV2 $doc,array $s,string $expense,string $advance,string $vat):array
    {
        $prefix='PURV2:I14:'.(string)$doc->getKey().':';
        $leg=[];
        $add=function(string $code,string $amount,array $lines,?string $businessDate=null)use(&$leg,$prefix):void {
            if(FinalRule::equal($amount,'0.00')) return;
            if((float)$amount>999999999999.99) throw new DomainException('Jumlah melebihi batas presisi adapter Finance.');
            $leg[]=['code'=>$code,'amount'=>$amount,'source_key'=>$prefix.$code,'lines'=>$lines,'business_date'=>$businessDate];
        };
        $line=static fn(string $coa,string $side,string $amount,string $label):array=>[
            'account_id'=>$coa,'debit'=>$side==='D'?$amount:'0.00',
            'credit'=>$side==='C'?$amount:'0.00','description'=>$label];
        $init=(string)$s['initial_amount'];
        $bank=$this->bankCoa((string)$doc->company_code,(string)$s['initial_bank_id']);
        if($bank===$advance) throw new DomainException('Rekening bank dan COA uang muka harus berbeda.');
        $add('INITIAL',$init,[$line($advance,'D',$init,'Uang muka dana PO'),$line($bank,'C',$init,'Transfer dana PO')],(string)$s['initial_transferred_on']);
        if(!empty($s['shortfall_bank_id'])){
            $extra=(string)$s['shortfall_amount'];$bank=$this->bankCoa((string)$doc->company_code,(string)$s['shortfall_bank_id']);
            if($bank===$advance) throw new DomainException('COA bank dan uang muka tidak boleh sama.');
            $add('ADDITIONAL',$extra,[$line($advance,'D',$extra,'Uang muka tambahan'),$line($bank,'C',$extra,'Transfer tambahan')],(string)$s['shortfall_transferred_on']);
        }
        if(!empty($s['surplus_bank_id'])){
            $refund=(string)$s['surplus_amount'];$bank=$this->bankCoa((string)$doc->company_code,(string)$s['surplus_bank_id']);
            if($bank===$advance) throw new DomainException('COA bank dan uang muka tidak boleh sama.');
            $add('REFUND',$refund,[$line($bank,'D',$refund,'Dana lebih dikembalikan'),$line($advance,'C',$refund,'Pengembalian uang muka')],(string)$s['surplus_received_on']);
        }
        $recognized=[];
        if(!FinalRule::equal((string)$s['dpp'],'0.00')) $recognized[]=$line($expense,'D',(string)$s['dpp'],'Expense/realisasi sesuai kategori');
        if(!FinalRule::equal((string)$s['ppn'],'0.00')) $recognized[]=$line($vat,'D',(string)$s['ppn'],'Pajak masukan PPN');
        $recognized[]=$line($advance,'C',(string)$s['actual_total'],'Uang muka diakui menjadi expense');
        $add('REALIZATION',(string)$s['actual_total'],$recognized);
        return $leg;
    }

    private function evidence(FundRequestV2 $doc,bool $lock):array
    {
        if((string)$doc->mode!=='PENGAJUAN'||in_array((string)$doc->category_code,['ASSET','SERVICE'],true)) {
            throw new DomainException('Finalisasi Aset/Layanan harus menunggu penugasan General Affair.');
        }
        $id=(string)$doc->getKey();
        $get=function(string $table)use($id,$lock):?object{
            $q=DB::table($table)->where('request_id',$id);
            return ($lock?$q->lockForUpdate():$q)->first();
        };
        $po=$get('pur_v2_purchase_orders');$dis=$get('pur_v2_disbursements');
        $real=$get('pur_v2_realizations');$tax=$get('pur_v2_tax_reviews');$ap=$get('pur_v2_ap_liabilities');
        if(!$po||!$dis||!$real||!$tax||!$ap || (string)$tax->status!=='APPROVED'
            ||(string)$po->company_code!==(string)$doc->company_code
            ||(string)$dis->company_code!==(string)$doc->company_code
            ||(string)$real->company_code!==(string)$doc->company_code
            ||(string)$tax->company_code!==(string)$doc->company_code
            ||(string)$tax->realization_id!==(string)$real->id
            ||(string)$ap->company_code!==(string)$doc->company_code
            ||(string)$dis->status!=='RELEASED'){
            throw new DomainException('PO, release, realisasi, AP atau approval pajak belum lengkap/berbeda PT.');
        }
        $docs=DB::table('pur_v2_realization_documents')->where('realization_id',$real->id)
            ->orderBy('document_type')->get(['id','document_type','original_name','sha256']);
        if(!$docs->contains(fn($d)=>(string)$d->document_type==='INVOICE')
            ||!$docs->contains(fn($d)=>(string)$d->document_type==='SUPPORT')){
            throw new DomainException('Invoice dan bukti pendukung realisasi wajib tersedia.');
        }
        $taxDocs=DB::table('pur_v2_tax_documents')->where('tax_review_id',$tax->id)
            ->where('review_round',$tax->review_round)->orderBy('document_type')->orderByDesc('version_no')->get();
        $required=json_decode((string)$tax->required_document_types,true)?:[];
        foreach($required as $type){
            $latest=$taxDocs->first(fn($d)=>(string)$d->document_type===(string)$type);
            if(!$latest||(string)$latest->status!=='ACCEPTED') throw new DomainException('Dokumen pajak masih belum diterima Finance.');
        }
        FinalRule::assertTaxSnapshot((string)$tax->dpp,(int)$tax->ppn_rate_bps,
            (int)$tax->pph_rate_bps,(string)$real->actual_total,(string)$tax->ppn_amount,(string)$tax->pph_amount);
        if(!FinalRule::equal((string)$real->actual_total,(string)$tax->invoice_total)){
            throw new DomainException('Realisasi dan invoice pajak tidak cocok.');
        }
        $sf=null;$sr=null;
        if((string)$real->classification==='KURANG'){
            $sf=DB::table('pur_v2_shortfalls')->where('request_id',$id)->orderByDesc('round_no')->first();
            if(!$sf||(string)$sf->status!=='CONFIRMED'||!$sf->proof_sha256||!$sf->confirmed_at){
                throw new DomainException('Tambahan dana belum dibuktikan dan dikonfirmasi.');
            }
        }
        if((string)$real->classification==='LEBIH'){
            $sr=DB::table('pur_v2_surplus_returns')->where('request_id',$id)->orderByDesc('round_no')->first();
            if(!$sr||(string)$sr->status!=='VERIFIED'||!$sr->verified_at||!$sr->verify_event_id){
                throw new DomainException('Pengembalian dana belum diverifikasi masuk oleh Finance.');
            }
        }
        FinalRule::reconcile((string)$real->released_amount,(string)$real->actual_total,
            (string)$real->difference_amount,(string)$real->classification,
            $sf?(string)$sf->confirmed_amount:null,$sr?(string)$sr->verified_amount:null);
        if(!FinalRule::equal((string)$real->released_amount,(string)$dis->amount)
            ||(string)$dis->request_id!==$id||(string)$po->request_id!==$id||(string)$ap->purchase_order_id!==(string)$po->id) {
            throw new DomainException('Hubungan release, PO dan AP tidak konsisten.');
        }
        $lines=DB::table('pur_v2_realization_lines')->where('realization_id',$real->id)
            ->orderBy('line_no')->get(['line_no','item_name_snapshot','uom_snapshot','actual_qty','actual_amount'])
            ->map(fn($l)=>['line_no'=>(int)$l->line_no,'name'=>(string)$l->item_name_snapshot,
                'uom'=>(string)$l->uom_snapshot,'qty'=>(string)$l->actual_qty,'amount'=>(string)$l->actual_amount])->all();
        if(!$lines) throw new DomainException('Baris realisasi belum tersedia.');
        FinalRule::assertLineTotal(array_column($lines,'amount'),(string)$real->actual_total);
        $data=[
            'request_id'=>$id,'request_number'=>(string)$doc->request_number,
            'po_id'=>(string)$po->id,'po_number'=>(string)$po->order_number,
            'company_code'=>(string)$doc->company_code,'source_chamber'=>(string)$doc->source_chamber,
            'category_code'=>(string)$doc->category_code,'requester_name'=>(string)$doc->requester_name_snapshot,
            'classification'=>(string)$real->classification,'initial_amount'=>(string)$dis->amount,
            'initial_bank_id'=>(string)$dis->funding_treasury_account_id,
            'initial_transferred_on'=>(string)$dis->transferred_on,
            'shortfall_amount'=>$sf?(string)$sf->confirmed_amount:'0.00',
            'shortfall_bank_id'=>$sf?(string)$sf->funding_treasury_account_id:null,
            'shortfall_transferred_on'=>$sf?(string)$sf->transferred_on:null,
            'surplus_amount'=>$sr?(string)$sr->verified_amount:'0.00',
            'surplus_bank_id'=>$sr?(string)$sr->receiving_treasury_account_id:null,
            'surplus_received_on'=>$sr?(string)$sr->received_on:null,
            'actual_total'=>(string)$real->actual_total,'dpp'=>(string)$tax->dpp,
            'ppn'=>(string)$tax->ppn_amount,'pph'=>(string)$tax->pph_amount,
            'vendor_name'=>(string)$tax->vendor_name,'tax_round'=>(int)$tax->review_round,
            'lines'=>$lines,
            'documents'=>$docs->map(fn($d)=>['id'=>(string)$d->id,'type'=>(string)$d->document_type,
                'name'=>(string)$d->original_name,'sha256'=>(string)$d->sha256])->all(),
            'tax_documents'=>$taxDocs->map(fn($d)=>['id'=>(string)$d->id,'type'=>(string)$d->document_type,
                'version'=>(int)$d->version_no,'status'=>(string)$d->status,'sha256'=>(string)$d->sha256])->all(),
            'evidence'=>[
                'initial_transfer_sha'=>(string)$dis->proof_sha256,
                'shortfall_transfer_sha'=>$sf?(string)$sf->proof_sha256:null,
                'surplus_verify_event'=>$sr?(string)$sr->verify_event_id:null,
                'tax_approval_task'=>(string)$tax->current_approval_task_id,
            ],
        ];
        return ['realization_id'=>(string)$real->id,'tax_review_id'=>(string)$tax->id,
            'data'=>$data,'sha'=>$this->fingerprint($data)];
    }

    private function accounts(string $company):array
    {
        if(!Schema::hasTable('finance_chart_of_accounts')) return [];
        return DB::table('finance_chart_of_accounts')->where('is_active',true)->where('is_postable',true)
            ->orderBy('code')->limit(600)->get(['id','code','name'])
            ->map(fn($r)=>['id'=>(string)$r->id,'code'=>(string)$r->code,'name'=>(string)$r->name])->all();
    }
    private function validCoa(string $id):void
    {
        if($id===''||!DB::table('finance_chart_of_accounts')->where('id',$id)
            ->where('is_active',true)->where('is_postable',true)->exists()) {
            throw new DomainException('Mapping COA tidak tersedia atau bukan akun posting aktif.');
        }
    }
    private function bankCoa(string $company,string $treasuryId):string
    {
        $bank=DB::table('finance_treasury_accounts')->where('id',$treasuryId)->where('company_code',$company)
            ->where('is_active',true)->first(['finance_coa_id']);
        if(!$bank||!$bank->finance_coa_id) throw new DomainException('Treasury Account belum dipetakan ke COA bank aktif yang benar.');
        $this->validCoa((string)$bank->finance_coa_id);
        return (string)$bank->finance_coa_id;
    }
    private function locked(User $actor,string $id,string $action):FundRequestV2
    {
        $doc=FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        $this->access->assertCanView($doc,$actor);
        $this->access->authorize($doc,$action,(string)$actor->getKey());
        return $doc;
    }
    private function can(FundRequestV2 $doc,User $actor,string $action):bool
    {
        try{$this->access->authorize($doc,$action,(string)$actor->getKey());return true;}
        catch(AuthorizationException|DomainException){return false;}
    }
    private function common(string $id,array $in):array
    {
        $v=(int)($in['expected_version']??-1);$k=(string)($in['idempotency_key']??'');
        FundRequestV2FinanceReviewerService::assertRequestInput($id,$v,$k);
        return [$v,$k];
    }
    private function assertVersion(FundRequestV2 $doc,int $version):void
    {
        if((int)$doc->lock_version!==$version) throw new DomainException('Versi pengajuan berubah. Muat ulang.');
    }
    private function fingerprint(mixed $data):string
    {
        return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }
    private function replay(FundRequestV2 $doc,User $actor,string $key,string $fp,string $action):?FundRequestV2Event
    {
        $old=FundRequestV2Event::query()->where('request_id',$doc->getKey())->where('idempotency_key',$key)->first();
        if(!$old) return null;
        if((string)$old->action_code!==$action||(string)$old->actor_user_id!==(string)$actor->getKey()
            ||!hash_equals((string)$old->operation_fingerprint,$fp)) {
            throw new DomainException('Idempotency key sudah dipakai untuk aksi/payload lain.');
        }
        return $old;
    }
    private function event(FundRequestV2 $doc,User $actor,string $action,string $next,string $key,string $fp,string $reason,array $metadata):FundRequestV2Event
    {
        $seq=(int)$doc->lock_version+1;
        $old=(string)$doc->status;
        $e=new FundRequestV2Event();
        $e->forceFill(['request_id'=>(string)$doc->getKey(),'sequence_no'=>$seq,
            'action_code'=>$action,'from_status'=>$old,'to_status'=>$next,
            'actor_user_id'=>(string)$actor->getKey(),'actor_snapshot'=>$this->actor($actor),
            'reason'=>$reason?:null,'idempotency_key'=>$key,'operation_fingerprint'=>$fp,
            'metadata'=>$metadata,'occurred_at'=>now()])->save();
        $doc->forceFill(['status'=>$next,'lock_version'=>$seq,'status_changed_at'=>now()])->save();
        return $e;
    }
    private function actor(User $actor):array
    {
        return ['user_id'=>(string)$actor->getKey(),'name'=>(string)($actor->name??''),
            'nisj'=>(string)($actor->nisj??'')];
    }
    private function response(FundRequestV2 $doc,FundRequestV2Event $e,bool $replayed=false):array
    {
        return ['request_id'=>(string)$doc->getKey(),'status'=>(string)$doc->status,
            'lock_version'=>(int)$doc->lock_version,'event_id'=>(string)$e->getKey(),'replayed'=>$replayed];
    }
    private function basic(FundRequestV2 $doc):array
    {
        return ['id'=>(string)$doc->getKey(),'request_number'=>(string)$doc->request_number,
            'company_code'=>(string)$doc->company_code,'source_chamber'=>(string)$doc->source_chamber,
            'category_code'=>(string)$doc->category_code,
            'requester'=>(string)$doc->requester_name_snapshot,
            'status'=>(string)$doc->status,'lock_version'=>(int)$doc->lock_version];
    }
    private function enabled():void
    {
        if(config('purchasing_v2_i14.final_approval_enabled')!==true){
            throw new AuthorizationException('Final Review dan Goods Receipt belum diaktifkan.');
        }
    }
}
