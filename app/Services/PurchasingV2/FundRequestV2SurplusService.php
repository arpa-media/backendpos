<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2SurplusContract as Contract;
use App\Domain\PurchasingV2\FundRequestV2ShortfallContract as Money;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\PurchasingV2\FundRequestV2ApprovalTask;
use App\Models\PurchasingV2\FundRequestV2Event;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** I12: a return is not received until a separate Finance reviewer verifies bank evidence. */
final class FundRequestV2SurplusService
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $access) {}

    public function queue(User $actor, string $role, ?string $company=null): array
    {
        $this->enabled();
        $action=match ($role) {
            'reviewer'=>'CLASSIFY_SURPLUS', 'approver'=>'APPROVE_RETURN',
            default=>throw new DomainException('Role antrean tidak dikenal.'),
        };
        $company=strtoupper(trim((string)$company));
        if ($company!=='' && !in_array($company,['BKJB','MDMF','APB'],true)) throw new DomainException('PT tidak valid.');
        $limit=max(20,min(400,(int)config('purchasing_v2_i12.queue_scan_limit',400)));
        $statuses=$role==='reviewer'?['REALIZATION_SUBMITTED','SURPLUS_RETURN_VERIFICATION']:['SURPLUS_RETURN_PENDING'];
        $q=FundRequestV2::query()->where('mode','PENGAJUAN')->whereIn('status',$statuses);
        if ($company!=='') $q->where('company_code',$company);
        $rows=$q->orderBy('status_changed_at')->orderBy('id')->limit($limit+1)->get();
        $items=[];
        foreach ($rows->take($limit) as $doc) {
            try {
                $this->access->assertCanView($doc,$actor);
                $this->access->authorize($doc,$action,(string)$actor->getKey());
                $real=$this->realization($doc);
                $surplus=$this->latest($doc);
                if ($role==='reviewer' && (string)$doc->status==='REALIZATION_SUBMITTED'
                    && (!$surplus || (string)$surplus->status==='REJECTED')) {
                    $items[]=$this->summary($doc,$real,$surplus); continue;
                }
                if ($role==='reviewer' && (string)$doc->status==='SURPLUS_RETURN_VERIFICATION'
                    && $surplus && in_array((string)$surplus->status,['BANK_SELECTED','APPROVED','PROOF_SUBMITTED','CORRECTION_REQUIRED'],true)) {
                    $items[]=$this->summary($doc,$real,$surplus); continue;
                }
                if ($role==='approver' && (string)$doc->status==='SURPLUS_RETURN_PENDING'
                    && $surplus && (string)$surplus->status==='PENDING_APPROVAL') {
                    $items[]=$this->summary($doc,$real,$surplus);
                }
            } catch (AuthorizationException|DomainException) {
                // Never expose other PT / chamber data in queue.
            }
        }
        return ['items'=>$items,'has_more'=>$rows->count()>$limit];
    }

    public function show(User $actor,string $id): array
    {
        $this->enabled();
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access->assertCanView($doc,$actor);
        $real=$this->realization($doc);
        $surplus=$this->latest($doc);
        $eligible=(string)$doc->mode==='PENGAJUAN' && !in_array((string)$doc->category_code,['ASSET','SERVICE'],true);
        $reviewer=$this->allowed($doc,$actor,'CLASSIFY_SURPLUS');
        $approver=$this->allowed($doc,$actor,'APPROVE_RETURN');
        $owner=(string)$doc->requester_user_id===(string)$actor->getKey() && $this->allowed($doc,$actor,'REALIZATION_CONFIRM');
        $verify=$this->allowed($doc,$actor,'VERIFY_RETURN');
        $correct=$this->allowed($doc,$actor,'RETURN_CORRECTION');
        $status=(string)$doc->status;
        $returnStatus=(string)($surplus->status??'');
        $canUpload=$eligible && $owner && $status==='SURPLUS_RETURN_VERIFICATION'
            && in_array($returnStatus,['BANK_SELECTED','APPROVED','CORRECTION_REQUIRED'],true);
        $approvedAccountNumber=null;
        $uploadHoldReason=null;
        // Only requester + valid reviewer bank selection (HF04B), or genuine old
        // Finance bank approval may see the full bank destination number.
        if ($canUpload) {
            $task=FundRequestV2ApprovalTask::query()->whereKey((string)$surplus->approval_task_id)->first();
            if (!$this->bankSelectionReady($doc,$surplus,$task)) {
                $canUpload=false;
                $uploadHoldReason='Pilihan rekening resmi PT belum terverifikasi. Hubungi Finance Reviewer.';
            } else {
                try {
                    $account=$this->verifiedAccount((string)$doc->company_code,(string)$surplus->receiving_treasury_account_id);
                    $number=trim((string)$account->account_number);
                    if (!preg_match('/^[0-9]{6,24}$/D',preg_replace('/\s+/', '', $number))) {
                        throw new DomainException('Nomor rekening tujuan belum valid.');
                    }
                    $approvedAccountNumber=$number;
                } catch (DomainException) {
                    $canUpload=false;
                    $uploadHoldReason='Rekening tujuan belum siap. Finance perlu memeriksa master rekening resmi PT.';
                }
            }
        }
        $proofs=$surplus?DB::table('pur_v2_surplus_return_proofs')->where('surplus_return_id',$surplus->id)
            ->orderBy('attempt_no')->get(['id','attempt_no','claimed_amount','bank_transfer_reference','transferred_on',
                'status','original_name','sha256','correction_reason','submitted_at','corrected_at']):collect();
        $events=FundRequestV2Event::query()->where('request_id',$id)->orderBy('sequence_no')
            ->get(['action_code','to_status','actor_snapshot','reason','occurred_at']);
        return [
            ...$this->summary($doc,$real,$surplus),
            'surplus'=>$surplus?$this->surplusSummary($surplus):null,
            'approved_receiving_account_number'=>$approvedAccountNumber,
            'upload_hold_reason'=>$uploadHoldReason,
            'proof_history'=>$proofs->map(fn($p)=>[
                'id'=>(string)$p->id,'attempt'=>(int)$p->attempt_no,
                'claimed_amount'=>(string)$p->claimed_amount,'transferred_on'=>(string)$p->transferred_on,
                'reference'=>(string)$p->bank_transfer_reference,'status'=>(string)$p->status,
                'name'=>(string)$p->original_name,'sha256'=>(string)$p->sha256,
                'correction_reason'=>(string)($p->correction_reason??''),'submitted_at'=>(string)$p->submitted_at,
                'corrected_at'=>(string)($p->corrected_at??'')])->all(),
            'accounts'=>$reviewer && $eligible && $status==='REALIZATION_SUBMITTED' ? $this->accounts((string)$doc->company_code):[],
            'can_propose'=>$eligible && $reviewer && $status==='REALIZATION_SUBMITTED' && (!$surplus||$returnStatus==='REJECTED'),
            'can_decide'=>$eligible && $approver && $status==='SURPLUS_RETURN_PENDING'
                && $returnStatus==='PENDING_APPROVAL' && $id!=='01M8CF6Q3GQX6960SBQCJ49ZVR',
            'can_upload'=>$canUpload,
            'can_verify'=>$eligible && $verify && $status==='SURPLUS_RETURN_VERIFICATION' && $returnStatus==='PROOF_SUBMITTED',
            'can_correct'=>$eligible && $correct && $status==='SURPLUS_RETURN_VERIFICATION' && $returnStatus==='PROOF_SUBMITTED',
            'realization_lines'=>DB::table('pur_v2_realization_lines')->where('realization_id',$real->id)->orderBy('line_no')
                ->get(['item_name_snapshot','actual_qty','uom_snapshot','actual_amount'])
                ->map(fn($r)=>['name'=>(string)$r->item_name_snapshot,'qty'=>(string)$r->actual_qty,
                    'uom'=>(string)$r->uom_snapshot,'amount'=>(string)$r->actual_amount])->all(),
            'realization_documents'=>DB::table('pur_v2_realization_documents')->where('realization_id',$real->id)
                ->get(['id','document_type','original_name'])->map(fn($r)=>[
                    'id'=>(string)$r->id,'type'=>(string)$r->document_type,'name'=>(string)$r->original_name])->all(),
            'timeline'=>$events->map(fn($e)=>['action'=>(string)$e->action_code,'status'=>(string)$e->to_status,
                'actor'=>(array)($e->actor_snapshot??[]),'reason'=>(string)($e->reason??''),
                'at'=>$e->occurred_at?->toIso8601String()])->all(),
        ];
    }

    public function propose(User $actor,string $id,array $input): array
    {
        $this->enabled();
        [$version,$key]=$this->requestInput($id,$input);
        $accountId=strtoupper(trim((string)($input['receiving_treasury_account_id']??'')));
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD',$accountId)) throw new DomainException('Rekening penerima wajib dipilih.');
        $note=Contract::note((string)($input['reviewer_note']??''));
        $fp=$this->fingerprint([$id,'CLASSIFY_SURPLUS',(string)$actor->getKey(),$accountId,$note]);
        return DB::transaction(function() use ($actor,$id,$version,$key,$accountId,$note,$fp):array {
            $doc=$this->lockedAuthorized($actor,$id,'CLASSIFY_SURPLUS');
            if ($old=$this->replay($doc,$actor,$key,$fp,'CLASSIFY_SURPLUS')) return $old;
            $real=$this->realization($doc);
            // ERP_PD_FLOW_V2_I10_SURPLUS_REVIEW_GATE: disputed actuals cannot initiate a refund.
            if (Schema::hasTable('pur_v2_i09_reviewer_snapshots')) {
                $review=DB::table('pur_v2_i09_reviewer_snapshots')->where('request_id',$id)
                    ->orderByDesc('revision')->first();
                if ($review && (string)$review->status==='CORRECTION_REQUIRED') {
                    throw new DomainException('Respons koreksi I10 belum diselesaikan dengan snapshot I09 yang sesuai; refund ditahan.');
                }
            }
            Contract::stage('PROPOSE',(string)$doc->status,(string)$real->classification,(string)$doc->mode,(string)$doc->category_code);
            $this->version($doc,$version);
            $latest=$this->latest($doc,true);
            if ($latest && (string)$latest->status!=='REJECTED') throw new DomainException('Usulan pengembalian sebelumnya masih berjalan.');
            $amount=Contract::surplus((string)$real->released_amount,(string)$real->actual_total,
                (string)$real->difference_amount,(string)$real->classification);
            $account=$this->verifiedAccount((string)$doc->company_code,$accountId);
            $round=$latest?(int)$latest->round_no+1:1;
            $surplusId=(string)Str::ulid();
            $next=Machine::next((string)$doc->status,'CLASSIFY_SURPLUS',(string)$doc->category_code,(string)$doc->mode);
            $event=$this->event($doc,$actor,'CLASSIFY_SURPLUS',$next,$key,$fp,$note,
                ['surplus_id'=>$surplusId,'round'=>$round,'amount'=>$amount,'receiving_account_id'=>$accountId]);
            $task=new FundRequestV2ApprovalTask();
            $task->forceFill(['request_id'=>$id,'step_code'=>'SURPLUS_BANK_SELECTION','round_no'=>$round,
                'status'=>'COMPLETED','assigned_role'=>'FINANCE','assigned_access_level'=>'REVIEWER',
                'decision'=>'SELECT_BANK','decided_by_user_id'=>(string)$actor->getKey(),
                'actor_snapshot'=>$this->actorSnapshot($actor),'decided_at'=>now(),
                'metadata'=>['surplus_id'=>$surplusId,'company_code'=>(string)$doc->company_code,
                    'source_chamber'=>(string)$doc->source_chamber,'amount'=>$amount,
                    'policy'=>'REVIEWER_SELECTED_NO_BANK_APPROVER_HF04B']])->save();
            DB::table('pur_v2_surplus_returns')->insert([
                'id'=>$surplusId,'request_id'=>$id,'realization_id'=>(string)$real->id,'round_no'=>$round,
                'company_code'=>(string)$doc->company_code,'currency'=>'IDR',
                'initial_released_amount'=>(string)$real->released_amount,
                'realization_actual_total'=>(string)$real->actual_total,
                'surplus_amount'=>$amount,'receiving_treasury_account_id'=>$accountId,
                'receiving_account_snapshot'=>json_encode($this->accountSnapshot($account),JSON_THROW_ON_ERROR),
                'status'=>'BANK_SELECTED','reviewer_note'=>$note!==''?$note:null,
                'proposed_by_user_id'=>(string)$actor->getKey(),
                'approval_task_id'=>(string)$task->getKey(),'propose_event_id'=>(string)$event->getKey(),
                'proposed_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
            ]);
            return $this->mutationResponse($doc,$surplusId,$event,false);
        },3);
    }

    public function decide(User $actor,string $id,array $input): array
    {
        $this->enabled();
        if ($id==='01M8CF6Q3GQX6960SBQCJ49ZVR') {
            throw new DomainException('Persetujuan rekening terpisah dibekukan untuk transaksi ini. Jalankan konversi HF04B; Final Approval hanya satu kali.');
        }
        [$version,$key]=$this->requestInput($id,$input);
        $decision=strtoupper(trim((string)($input['decision']??'')));
        if (!in_array($decision,['APPROVE','REJECT'],true)) throw new DomainException('Keputusan harus APPROVE atau REJECT.');
        $reason=Contract::note((string)($input['reason']??''),$decision==='REJECT');
        $action=$decision==='APPROVE'?'APPROVE_RETURN':'RETURN_REJECT';
        $fp=$this->fingerprint([$id,$action,(string)$actor->getKey(),$reason]);
        return DB::transaction(function() use ($actor,$id,$version,$key,$decision,$reason,$action,$fp):array {
            $doc=$this->lockedAuthorized($actor,$id,$action);
            if ($old=$this->replay($doc,$actor,$key,$fp,$action)) return $old;
            $real=$this->realization($doc);
            Contract::stage('DECIDE',(string)$doc->status,(string)$real->classification,(string)$doc->mode,(string)$doc->category_code);
            $this->version($doc,$version);
            $surplus=$this->latest($doc,true);
            if (!$surplus || (string)$surplus->status!=='PENDING_APPROVAL') throw new DomainException('Tidak ada permintaan pengembalian menunggu approval.');
            if ((string)$surplus->proposed_by_user_id===(string)$actor->getKey()) throw new AuthorizationException('Reviewer tidak boleh menyetujui proposal sendiri.');
            $task=FundRequestV2ApprovalTask::query()->whereKey((string)$surplus->approval_task_id)->lockForUpdate()->first();
            if (!$task || (string)$task->request_id!==$id || (string)$task->step_code!=='SURPLUS_RETURN_APPROVAL'
                || (int)$task->round_no!==(int)$surplus->round_no || (string)$task->status!=='PENDING'
                || (string)$task->assigned_role!=='FINANCE' || (string)$task->assigned_access_level!=='APPROVER'
                || ($task->assigned_user_id!==null && (string)$task->assigned_user_id!==(string)$actor->getKey())) {
                throw new AuthorizationException('Task approver tidak valid atau sudah diproses.');
            }
            if ($decision==='APPROVE') $this->verifiedAccount((string)$doc->company_code,(string)$surplus->receiving_treasury_account_id);
            $next=Machine::next((string)$doc->status,$action,(string)$doc->category_code,(string)$doc->mode);
            $event=$this->event($doc,$actor,$action,$next,$key,$fp,$reason,
                ['surplus_id'=>(string)$surplus->id,'decision'=>$decision]);
            $task->forceFill(['status'=>$decision==='APPROVE'?'APPROVED':'REJECTED',
                'decision'=>$decision,'decision_reason'=>$reason!==''?$reason:null,
                'decided_by_user_id'=>(string)$actor->getKey(),
                'actor_snapshot'=>$this->actorSnapshot($actor),'decided_at'=>now()])->save();
            DB::table('pur_v2_surplus_returns')->where('id',$surplus->id)->update([
                'status'=>$decision==='APPROVE'?'APPROVED':'REJECTED',
                'approved_by_user_id'=>$decision==='APPROVE'?(string)$actor->getKey():null,
                'decision_event_id'=>(string)$event->getKey(),'decision_note'=>$reason!==''?$reason:null,
                'decided_at'=>now(),'updated_at'=>now(),
            ]);
            return $this->mutationResponse($doc,(string)$surplus->id,$event,false);
        },3);
    }

    public function upload(User $actor,string $id,array $input,UploadedFile $proof): array
    {
        $this->enabled();
        [$version,$key]=$this->requestInput($id,$input);
        $amount=Money::amount((string)($input['amount']??''));
        $date=FundRequestV2FinanceReviewerService::date((string)($input['transferred_on']??''));
        if (!$date || $date>now('Asia/Makassar')->toDateString()) throw new DomainException('Tanggal transfer tidak valid atau masa depan.');
        $ref=Contract::statementRef((string)($input['bank_transfer_reference']??''));
        $note=Contract::note((string)($input['note']??''),false,1000);
        $meta=$this->fileMeta($proof);
        $fp=$this->fingerprint([$id,'SURPLUS_UPLOAD_PROOF',(string)$actor->getKey(),$amount,$date,$ref,$note,$meta['sha']]);
        $path=$this->saveFile($id,$proof,$meta['ext']);
        $committed=false;
        try {
            $result=DB::transaction(function() use ($actor,$id,$version,$key,$amount,$date,$ref,$note,$meta,$path,$fp):array {
                $doc=$this->lockedAuthorized($actor,$id,'REALIZATION_CONFIRM');
                if ((string)$doc->requester_user_id!==(string)$actor->getKey()) throw new AuthorizationException('Hanya requester yang bisa mengirim bukti pengembalian.');
                if ($old=$this->replay($doc,$actor,$key,$fp,'SURPLUS_UPLOAD_PROOF')) return $old;
                $real=$this->realization($doc);
                Contract::stage('UPLOAD',(string)$doc->status,(string)$real->classification,(string)$doc->mode,(string)$doc->category_code);
                $this->version($doc,$version);
                $surplus=$this->latest($doc,true);
                if (!$surplus || !in_array((string)$surplus->status,['BANK_SELECTED','APPROVED','CORRECTION_REQUIRED'],true)) {
                    throw new DomainException('Rekening pengembalian belum ditetapkan Finance Reviewer atau bukti masih diverifikasi.');
                }
                Contract::matchingAmount((string)$surplus->surplus_amount,$amount);
                $task=FundRequestV2ApprovalTask::query()->whereKey((string)$surplus->approval_task_id)->first();
                if (!$this->bankSelectionReady($doc,$surplus,$task)) {
                    throw new DomainException('Pemilihan rekening pengembalian tidak konsisten dengan audit Finance.');
                }
                $this->verifiedAccount((string)$doc->company_code,(string)$surplus->receiving_treasury_account_id);
                $attempt=(int)$surplus->proof_attempts+1;
                if ($attempt>(int)config('purchasing_v2_i12.max_proof_attempts',10)) throw new DomainException('Batas koreksi bukti terlampaui; hubungi Finance.');
                // Atomic reference claim. A corrected image may reuse its own transfer reference.
                $claim=DB::table('pur_v2_surplus_reference_claims')->where('company_code',(string)$doc->company_code)
                    ->where('receiving_treasury_account_id',(string)$surplus->receiving_treasury_account_id)
                    ->where('bank_transfer_reference',$ref)->first();
                if (!$claim) {
                    DB::table('pur_v2_surplus_reference_claims')->insertOrIgnore([
                        'id'=>(string)Str::ulid(),'surplus_return_id'=>(string)$surplus->id,
                        'company_code'=>(string)$doc->company_code,
                        'receiving_treasury_account_id'=>(string)$surplus->receiving_treasury_account_id,
                        'bank_transfer_reference'=>$ref,'created_at'=>now(),'updated_at'=>now(),
                    ]);
                    $claim=DB::table('pur_v2_surplus_reference_claims')->where('company_code',(string)$doc->company_code)
                        ->where('receiving_treasury_account_id',(string)$surplus->receiving_treasury_account_id)
                        ->where('bank_transfer_reference',$ref)->first();
                }
                if (!$claim || (string)$claim->surplus_return_id!==(string)$surplus->id) {
                    throw new DomainException('Referensi transfer telah diklaim pengembalian lain.');
                }
                $proofId=(string)Str::ulid();
                // Evidence upload is NOT a workflow transition. Status remains awaiting reviewer verification.
                $event=$this->event($doc,$actor,'SURPLUS_UPLOAD_PROOF',(string)$doc->status,$key,$fp,$note,
                    ['surplus_id'=>(string)$surplus->id,'proof_id'=>$proofId,'attempt'=>$attempt,
                        'amount'=>$amount,'reference'=>$ref,'sha256'=>$meta['sha']]);
                DB::table('pur_v2_surplus_return_proofs')->insert([
                    'id'=>$proofId,'surplus_return_id'=>(string)$surplus->id,'attempt_no'=>$attempt,
                    'company_code'=>(string)$doc->company_code,
                    'receiving_treasury_account_id'=>(string)$surplus->receiving_treasury_account_id,
                    'claimed_amount'=>$amount,'transferred_on'=>$date,'bank_transfer_reference'=>$ref,
                    'storage_path'=>$path,'original_name'=>$meta['name'],'mime_type'=>$meta['mime'],
                    'size_bytes'=>$meta['size'],'sha256'=>$meta['sha'],'requester_note'=>$note!==''?$note:null,
                    'status'=>'PENDING_VERIFICATION','submitted_by_user_id'=>(string)$actor->getKey(),
                    'upload_event_id'=>(string)$event->getKey(),'submitted_at'=>now(),
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
                DB::table('pur_v2_surplus_returns')->where('id',$surplus->id)->update([
                    'status'=>'PROOF_SUBMITTED','latest_proof_id'=>$proofId,'proof_attempts'=>$attempt,'updated_at'=>now(),
                ]);
                return $this->mutationResponse($doc,(string)$surplus->id,$event,false);
            },3);
            $committed=!$result['replayed'];
            return $result;
        } finally {
            if (!$committed) Storage::disk('local')->delete($path);
        }
    }

    public function reviewProof(User $actor,string $id,array $input): array
    {
        $this->enabled();
        [$version,$key]=$this->requestInput($id,$input);
        $decision=strtoupper(trim((string)($input['decision']??'')));
        if (!in_array($decision,['VERIFY','CORRECT'],true)) throw new DomainException('Keputusan bukti harus VERIFY/CORRECT.');
        $reason=Contract::note((string)($input['reason']??''),$decision==='CORRECT');
        $receivedOn=FundRequestV2FinanceReviewerService::date((string)($input['received_on']??''));
        $verifiedAmount=$decision==='VERIFY'?Money::amount((string)($input['verified_amount']??'')):null;
        $bankRef=$decision==='VERIFY'?Contract::statementRef((string)($input['bank_statement_reference']??'')):null;
        if ($decision==='VERIFY' && (!$receivedOn || $receivedOn>now('Asia/Makassar')->toDateString())) {
            throw new DomainException('Tanggal uang masuk bank harus valid dan tidak di masa depan.');
        }
        $action=$decision==='VERIFY'?'VERIFY_RETURN':'SURPLUS_PROOF_CORRECTION';
        $permission=$decision==='VERIFY'?'VERIFY_RETURN':'RETURN_CORRECTION';
        $fp=$this->fingerprint([$id,$action,(string)$actor->getKey(),$reason,$receivedOn,$verifiedAmount,$bankRef]);
        return DB::transaction(function() use ($actor,$id,$version,$key,$decision,$reason,$receivedOn,$verifiedAmount,$bankRef,$action,$permission,$fp):array {
            $doc=$this->lockedAuthorized($actor,$id,$permission);
            if ($old=$this->replay($doc,$actor,$key,$fp,$action)) return $old;
            $real=$this->realization($doc);
            Contract::stage($decision==='VERIFY'?'VERIFY':'CORRECT',(string)$doc->status,
                (string)$real->classification,(string)$doc->mode,(string)$doc->category_code);
            $this->version($doc,$version);
            $surplus=$this->latest($doc,true);
            if (!$surplus || (string)$surplus->status!=='PROOF_SUBMITTED' || !$surplus->latest_proof_id) {
                throw new DomainException('Tidak ada bukti pengembalian yang menunggu verifikasi.');
            }
            if ((string)$surplus->proposed_by_user_id===(string)$actor->getKey()
                && (string)$surplus->approved_by_user_id===(string)$actor->getKey()) {
                throw new AuthorizationException('Pemilik approval tidak boleh memverifikasi pembayaran sendiri.');
            }
            $proof=DB::table('pur_v2_surplus_return_proofs')->where('id',$surplus->latest_proof_id)
                ->where('surplus_return_id',$surplus->id)->lockForUpdate()->first();
            if (!$proof || (string)$proof->status!=='PENDING_VERIFICATION'
                || (string)$proof->submitted_by_user_id!==(string)$doc->requester_user_id) {
                throw new DomainException('Bukti tidak ditemukan, bukan dari requester, atau sudah diputuskan.');
            }
            if ($decision==='VERIFY') {
                Contract::matchingAmount((string)$surplus->surplus_amount,(string)$verifiedAmount);
                Contract::matchingAmount((string)$proof->claimed_amount,(string)$verifiedAmount);
                if ($receivedOn < (string)$proof->transferred_on) {
                    throw new DomainException('Tanggal dana diterima tidak boleh mendahului tanggal transfer.');
                }
                $this->verifiedAccount((string)$doc->company_code,(string)$surplus->receiving_treasury_account_id);
            }
            $next=$decision==='VERIFY'
                ?Machine::next((string)$doc->status,'VERIFY_RETURN',(string)$doc->category_code,(string)$doc->mode)
                :(string)$doc->status; // Evidence-only correction; APPROVE_RETURN stays valid.
            $event=$this->event($doc,$actor,$action,$next,$key,$fp,$reason,
                ['surplus_id'=>(string)$surplus->id,'proof_id'=>(string)$proof->id,'decision'=>$decision,
                    'verified_amount'=>$verifiedAmount,'statement_reference'=>$bankRef]);
            DB::table('pur_v2_surplus_return_proofs')->where('id',$proof->id)->update([
                'status'=>$decision==='VERIFY'?'VERIFIED':'CORRECTION_REQUIRED',
                'correction_reason'=>$decision==='CORRECT'?$reason:null,
                'correction_by_user_id'=>$decision==='CORRECT'?(string)$actor->getKey():null,
                'correction_event_id'=>$decision==='CORRECT'?(string)$event->getKey():null,
                'corrected_at'=>$decision==='CORRECT'?now():null,'updated_at'=>now(),
            ]);
            DB::table('pur_v2_surplus_returns')->where('id',$surplus->id)->update([
                'status'=>$decision==='VERIFY'?'VERIFIED':'CORRECTION_REQUIRED',
                'verified_by_user_id'=>$decision==='VERIFY'?(string)$actor->getKey():null,
                'verify_event_id'=>$decision==='VERIFY'?(string)$event->getKey():null,
                'verified_amount'=>$decision==='VERIFY'?$verifiedAmount:null,
                'received_on'=>$decision==='VERIFY'?$receivedOn:null,
                'bank_statement_reference'=>$decision==='VERIFY'?$bankRef:null,
                'verified_at'=>$decision==='VERIFY'?now():null,'updated_at'=>now(),
            ]);
            return $this->mutationResponse($doc,(string)$surplus->id,$event,false);
        },3);
    }

    public function privateProof(User $actor,string $id,string $proofId): object
    {
        $this->enabled();
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access->assertCanView($doc,$actor);
        $proof=DB::table('pur_v2_surplus_return_proofs as p')
            ->join('pur_v2_surplus_returns as s','s.id','=','p.surplus_return_id')
            ->where('s.request_id',$id)->where('p.id',$proofId)
            ->first(['p.storage_path','p.original_name','p.mime_type']);
        if (!$proof || !str_starts_with((string)$proof->storage_path,'purchasing-v2/surplus/'.$id.'/')
            || !Storage::disk('local')->exists((string)$proof->storage_path)) {
            throw new DomainException('Bukti pengembalian tidak tersedia.');
        }
        return $proof;
    }

    public function privateRealizationDocument(User $actor,string $id,string $documentId): object
    {
        $this->enabled();
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access->assertCanView($doc,$actor);
        $real=$this->realization($doc);
        $row=DB::table('pur_v2_realization_documents')->where('realization_id',$real->id)
            ->where('id',$documentId)->first(['storage_disk','storage_path','original_name','mime_type']);
        if (!$row || (string)$row->storage_disk!=='local'
            || !str_starts_with((string)$row->storage_path,'purchasing-v2/realization/'.$id.'/')
            || !Storage::disk('local')->exists((string)$row->storage_path)) {
            throw new DomainException('Lampiran realisasi tidak tersedia.');
        }
        return $row;
    }

    private function requestInput(string $id,array $input): array
    {
        $version=(int)($input['expected_version']??-1);
        $key=(string)($input['idempotency_key']??'');
        FundRequestV2FinanceReviewerService::assertRequestInput($id,$version,$key);
        return [$version,$key];
    }
    private function lockedAuthorized(User $actor,string $id,string $action): FundRequestV2
    {
        $doc=FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        $this->access->assertCanView($doc,$actor);
        $this->access->authorize($doc,$action,(string)$actor->getKey());
        return $doc;
    }
    private function replay(FundRequestV2 $doc,User $actor,string $key,string $fp,string $action): ?array
    {
        $old=FundRequestV2Event::query()->where('request_id',$doc->getKey())->where('idempotency_key',$key)->first();
        if (!$old) return null;
        if ((string)$old->action_code!==$action || (string)$old->actor_user_id!==(string)$actor->getKey()
            || !hash_equals((string)$old->operation_fingerprint,$fp)) {
            throw new DomainException('Idempotency key sudah dipakai untuk payload atau aksi berbeda.');
        }
        $surplus=DB::table('pur_v2_surplus_returns')->where('request_id',$doc->getKey())
            ->where(function($q) use ($old):void {
                $q->where('propose_event_id',$old->getKey())->orWhere('decision_event_id',$old->getKey())
                    ->orWhere('verify_event_id',$old->getKey())
                    ->orWhereExists(function($nested) use ($old):void {
                        $nested->selectRaw('1')->from('pur_v2_surplus_return_proofs as p')
                            ->whereColumn('p.surplus_return_id','pur_v2_surplus_returns.id')
                            ->where(function($wh) use ($old):void {
                                $wh->where('p.upload_event_id',$old->getKey())->orWhere('p.correction_event_id',$old->getKey());
                            });
                    });
            })->first();
        if (!$surplus) throw new DomainException('Data event idempotency tidak konsisten.');
        return $this->mutationResponse($doc,(string)$surplus->id,$old,true);
    }
    private function event(FundRequestV2 $doc,User $actor,string $action,string $next,string $key,string $fp,string $reason,array $metadata): FundRequestV2Event
    {
        $from=(string)$doc->status;
        $number=(int)$doc->lock_version+1;
        $event=new FundRequestV2Event();
        $event->forceFill(['request_id'=>(string)$doc->getKey(),'sequence_no'=>$number,'action_code'=>$action,
            'from_status'=>$from,'to_status'=>$next,'actor_user_id'=>(string)$actor->getKey(),
            'actor_snapshot'=>$this->actorSnapshot($actor),'reason'=>$reason!==''?$reason:null,
            'idempotency_key'=>$key,'operation_fingerprint'=>$fp,'metadata'=>$metadata,'occurred_at'=>now()])->save();
        $doc->forceFill(['status'=>$next,'lock_version'=>$number,'status_changed_at'=>now()])->save();
        return $event;
    }
    private function realization(FundRequestV2 $doc): object
    {
        $real=DB::table('pur_v2_realizations')->where('request_id',$doc->getKey())->first();
        if (!$real) throw new DomainException('Realisasi Dana belum ditemukan.');
        Contract::surplus((string)$real->released_amount,(string)$real->actual_total,
            (string)$real->difference_amount,(string)$real->classification);
        $release=DB::table('pur_v2_disbursements')->where('request_id',$doc->getKey())->first();
        if (!$release || (string)$release->status!=='RELEASED'
            || (string)$release->company_code!==(string)$doc->company_code
            || !Money::equal((string)$release->amount,(string)$real->released_amount)) {
            throw new DomainException('Saldo pencairan tidak sesuai dengan realisasi dana.');
        }
        return $real;
    }
    private function latest(FundRequestV2 $doc,bool $locked=false): ?object
    {
        $q=DB::table('pur_v2_surplus_returns')->where('request_id',$doc->getKey())->orderByDesc('round_no');
        return $locked?$q->lockForUpdate()->first():$q->first();
    }
    private function version(FundRequestV2 $doc,int $version): void
    {
        if ((int)$doc->lock_version!==$version) throw new DomainException('Versi request berubah. Muat ulang sebelum melanjutkan.');
    }
    private function bankSelectionReady(FundRequestV2 $doc,object $surplus,?FundRequestV2ApprovalTask $task): bool
    {
        if (!$task || (string)$task->request_id!==(string)$doc->getKey()
            || (int)$task->round_no!==(int)$surplus->round_no
            || (string)$task->assigned_role!=='FINANCE') return false;
        // The old path retains its real separate bank Approver decision.
        if ((string)$task->step_code==='SURPLUS_RETURN_APPROVAL') {
            return (string)$task->status==='APPROVED'
                && (string)$task->assigned_access_level==='APPROVER'
                && !empty($surplus->decision_event_id) && !empty($surplus->approved_by_user_id)
                && (string)$task->decided_by_user_id===(string)$surplus->approved_by_user_id;
        }
        // New path is explicitly a Reviewer selection, NOT an approval.
        if ((string)$task->step_code!=='SURPLUS_BANK_SELECTION'
            || (string)$task->status!=='COMPLETED'
            || (string)$task->assigned_access_level!=='REVIEWER'
            || (string)$task->decision!=='SELECT_BANK'
            || (string)$task->decided_by_user_id!==(string)$surplus->proposed_by_user_id
            || empty($task->decided_at) || !empty($surplus->approved_by_user_id)
            || !empty($surplus->decision_event_id)) return false;
        $metadata=(array)($task->metadata??[]);
        if (($metadata['surplus_id']??'')!==(string)$surplus->id
            || ($metadata['company_code']??'')!==(string)$doc->company_code) return false;
        $event=FundRequestV2Event::query()->whereKey((string)$surplus->propose_event_id)
            ->where('request_id',(string)$doc->getKey())->where('action_code','CLASSIFY_SURPLUS')->first();
        return $event && (string)$event->actor_user_id===(string)$surplus->proposed_by_user_id;
    }
    private function verifiedAccount(string $company,string $id): object
    {
        if (!Schema::hasTable('finance_treasury_accounts')||!Schema::hasTable('finance_chart_of_accounts')) {
            throw new DomainException('Master rekening Finance belum tersedia.');
        }
        $account=DB::table('finance_treasury_accounts as a')
            ->join('finance_chart_of_accounts as c','c.id','=','a.finance_coa_id')
            ->where('a.id',$id)->where('a.company_code',$company)->where('a.is_active',true)
            ->where('a.account_type','BANK')->where('c.is_active',true)->where('c.is_postable',true)
            ->where('c.is_header',false)->first(['a.id','a.company_code','a.code','a.name',
                'a.bank_name','a.account_number','c.code as coa_code']);
        if (!$account) throw new DomainException('Rekening pengembalian tidak aktif atau berbeda PT.');
        if (!preg_match('/^[0-9]{6,24}$/D',preg_replace('/\s+/', '', (string)$account->account_number))) {
            throw new DomainException('Nomor rekening resmi PT belum valid untuk pengembalian.');
        }
        return $account;
    }
    private function accounts(string $company): array
    {
        if (!Schema::hasTable('finance_treasury_accounts')||!Schema::hasTable('finance_chart_of_accounts')) return [];
        return DB::table('finance_treasury_accounts as a')
            ->join('finance_chart_of_accounts as c','c.id','=','a.finance_coa_id')
            ->where('a.company_code',$company)->where('a.is_active',true)->where('a.account_type','BANK')
            ->where('c.is_active',true)->where('c.is_postable',true)->where('c.is_header',false)
            ->orderBy('a.code')->limit(200)->get(['a.id','a.code','a.name','a.bank_name','a.account_number'])
            ->map(fn($a)=>['id'=>(string)$a->id,'code'=>(string)$a->code,'name'=>(string)$a->name,
                'bank_name'=>(string)($a->bank_name??''),
                'account_masked'=>$a->account_number?'••••'.substr((string)$a->account_number,-4):''])->all();
    }
    private function accountSnapshot(object $a): array
    {
        return ['id'=>(string)$a->id,'code'=>(string)$a->code,'name'=>(string)$a->name,
            'bank_name'=>(string)($a->bank_name??''),
            'account_masked'=>$a->account_number?'••••'.substr((string)$a->account_number,-4):'',
            'coa_code'=>(string)$a->coa_code];
    }
    private function summary(FundRequestV2 $doc,object $real,?object $surplus): array
    {
        return ['id'=>(string)$doc->getKey(),'request_number'=>(string)$doc->request_number,
            'requester'=>['name'=>(string)$doc->requester_name_snapshot,'nisj'=>(string)$doc->requester_nisj_snapshot],
            'company_code'=>(string)$doc->company_code,'source_chamber'=>(string)$doc->source_chamber,
            'category_code'=>(string)$doc->category_code,'status'=>(string)$doc->status,
            'lock_version'=>(int)$doc->lock_version,
            'realization'=>['classification'=>(string)$real->classification,
                'initial_release'=>(string)$real->released_amount,'actual_total'=>(string)$real->actual_total,
                'difference_amount'=>(string)$real->difference_amount],
            'surplus_status'=>$surplus?(string)$surplus->status:null];
    }
    private function surplusSummary(object $row): array
    {
        $account=json_decode((string)$row->receiving_account_snapshot,true);
        return ['id'=>(string)$row->id,'round_no'=>(int)$row->round_no,
            'status'=>(string)$row->status,'surplus_amount'=>(string)$row->surplus_amount,
            'receiving_account'=>is_array($account)?$account:null,
            'reviewer_note'=>(string)($row->reviewer_note??''),
            'decision_note'=>(string)($row->decision_note??''),
            'latest_proof_id'=>$row->latest_proof_id?(string)$row->latest_proof_id:null,
            'proof_attempts'=>(int)$row->proof_attempts,
            'verified_amount'=>$row->verified_amount===null?null:(string)$row->verified_amount,
            'received_on'=>(string)($row->received_on??''),
            'bank_statement_reference'=>(string)($row->bank_statement_reference??''),
            'verified_at'=>(string)($row->verified_at??'')];
    }
    private function allowed(FundRequestV2 $doc,User $actor,string $action): bool
    {
        try { $this->access->authorize($doc,$action,(string)$actor->getKey());return true; }
        catch (AuthorizationException|DomainException) { return false; }
    }
    private function actorSnapshot(User $actor): array
    {
        return ['user_id'=>(string)$actor->getKey(),'name'=>(string)($actor->name??''),
            'nisj'=>(string)($actor->nisj??'')];
    }
    private function mutationResponse(FundRequestV2 $doc,string $id,FundRequestV2Event $event,bool $replayed): array
    {
        return ['replayed'=>$replayed,'event_id'=>(string)$event->getKey(),
            'surplus_id'=>$id,'status'=>(string)$doc->status,'lock_version'=>(int)$doc->lock_version];
    }
    private function fingerprint(array $payload): string
    {
        return Money::eventFingerprint($payload);
    }
    private function fileMeta(UploadedFile $file): array
    {
        if (!$file->isValid() || !$file->getRealPath() || $file->getSize()<1
            || $file->getSize()>(int)config('purchasing_v2_i12.max_proof_bytes',10485760)) {
            throw new DomainException('Bukti transfer harus valid dan maksimal 10MB.');
        }
        $mime=(string)$file->getMimeType();
        $ext=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null;
        if (!$ext) throw new DomainException('Tipe bukti hanya PDF/JPG/PNG/WebP.');
        $sha=hash_file('sha256',(string)$file->getRealPath());
        if (!$sha) throw new DomainException('Bukti gagal diperiksa.');
        $name=basename(str_replace('\\','/',(string)$file->getClientOriginalName()));
        $stem=preg_replace('/[^\pL\pN ._-]+/u','_',pathinfo($name,PATHINFO_FILENAME))?:'bukti';
        $stem=function_exists('mb_substr')?mb_substr($stem,0,180):substr($stem,0,180);
        return ['mime'=>$mime,'ext'=>$ext,'sha'=>$sha,'name'=>$stem.'.'.$ext,'size'=>(int)$file->getSize()];
    }
    private function saveFile(string $id,UploadedFile $file,string $ext): string
    {
        $path=Storage::disk('local')->putFileAs('purchasing-v2/surplus/'.$id.'/proofs',
            $file,(string)Str::ulid().'.'.$ext);
        if (!$path) throw new DomainException('Bukti gagal disimpan privat.');
        return $path;
    }
    private function enabled(): void
    {
        if (config('purchasing_v2_i12.surplus_enabled')!==true) {
            throw new AuthorizationException('Alur Pengembalian Dana belum diaktifkan.');
        }
    }
}
