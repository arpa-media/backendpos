<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2ShortfallContract as Contract;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\PurchasingV2\FundRequestV2Event;
use App\Models\PurchasingV2\FundRequestV2ApprovalTask;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** I11 shortfall advance only. Does NOT post AP/GL, GR, inventory, or settle invoice. */
final class FundRequestV2ShortfallService
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $access) {}

    public function queue(User $actor,string $role,?string $company=null): array
    {
        $this->enabled();
        $action=$role==='reviewer'?'CLASSIFY_SHORTFALL':($role==='approver'?'SHORTFALL_REJECT':'');
        if (!$action) throw new DomainException('Peran antrean tidak dikenal.');
        $company=strtoupper(trim((string)$company));
        if ($company!==''&&!in_array($company,['BKJB','MDMF','APB'],true)) throw new DomainException('PT tidak valid.');
        $limit=max(20,min(400,(int)config('purchasing_v2_i11.queue_scan_limit',400)));
        $status=$role==='reviewer'?['REALIZATION_SUBMITTED','SHORTFALL_APPROVAL']:['SHORTFALL_APPROVAL'];
        $query=FundRequestV2::query()->where('mode','PENGAJUAN')->whereIn('status',$status);
        if ($company!=='') $query->where('company_code',$company);
        $rows=$query->orderBy('status_changed_at')->orderBy('id')->limit($limit+1)->get();
        $items=[];
        foreach ($rows->take($limit) as $doc) {
            try {
                $this->access->assertCanView($doc,$actor);
                $this->access->authorize($doc,$action,(string)$actor->getKey());
                $real=$this->realization($doc);
                $short=$this->latest($doc);
                if ($role==='reviewer' && (string)$doc->status==='REALIZATION_SUBMITTED'
                    && (!$short || (string)$short->status==='REJECTED')) {
                    $items[]=$this->summary($doc,$real,$short);continue;
                }
                if ($role==='reviewer' && (string)$doc->status==='SHORTFALL_APPROVAL'
                    && $short && (string)$short->status==='APPROVED') {
                    $items[]=$this->summary($doc,$real,$short);continue;
                }
                if ($role==='approver' && $short && (string)$short->status==='PENDING_APPROVAL') {
                    $items[]=$this->summary($doc,$real,$short);
                }
            } catch (AuthorizationException|DomainException) { /* Never leak other PT requests */ }
        }
        return ['items'=>$items,'has_more'=>$rows->count()>$limit];
    }

    public function show(User $actor,string $requestId): array
    {
        $this->enabled();
        $doc=FundRequestV2::query()->whereKey($requestId)->firstOrFail();
        $this->access->assertCanView($doc,$actor);
        $real=$this->realization($doc);
        $short=$this->latest($doc);
        $isOwner=(string)$doc->requester_user_id===(string)$actor->getKey();
        $canReview=$this->allowed($doc,$actor,'CLASSIFY_SHORTFALL');
        $canApprove=$this->allowed($doc,$actor,'SHORTFALL_REJECT');
        $canRelease=$this->allowed($doc,$actor,'SHORTFALL_RELEASE');
        $canConfirm=$isOwner&&$this->allowed($doc,$actor,'REALIZATION_CONFIRM');
        $category=(string)$doc->category_code;
        $isEligible=$real && (string)$real->classification==='KURANG'
            && !in_array($category,['ASSET','SERVICE'],true) && (string)$doc->mode==='PENGAJUAN';
        $accounts=($canReview && $isEligible && in_array((string)$doc->status,['REALIZATION_SUBMITTED','SHORTFALL_APPROVAL'],true))
            ? $this->accounts((string)$doc->company_code) : [];
        $realLines=DB::table('pur_v2_realization_lines')->where('realization_id',$real->id)
            ->orderBy('line_no')->get(['item_name_snapshot','actual_qty','uom_snapshot','actual_amount','note']);
        $realDocs=DB::table('pur_v2_realization_documents')->where('realization_id',$real->id)
            ->get(['id','document_type','original_name','mime_type','size_bytes']);
        $events=FundRequestV2Event::query()->where('request_id',$requestId)->orderBy('sequence_no')
            ->get(['action_code','to_status','actor_snapshot','reason','occurred_at']);
        return [
            ...$this->summary($doc,$real,$short),
            'shortfall'=>$short?$this->shortSummary($short):null,
            'realization_lines'=>$realLines->map(fn($line)=>[
                'name'=>(string)$line->item_name_snapshot,'qty'=>(string)$line->actual_qty,
                'uom'=>(string)$line->uom_snapshot,'amount'=>(string)$line->actual_amount,
                'note'=>(string)($line->note??'')])->all(),
            'realization_documents'=>$realDocs->map(fn($row)=>[
                'id'=>(string)$row->id,'type'=>(string)$row->document_type,
                'name'=>(string)$row->original_name,'mime'=>(string)$row->mime_type,
                'size_bytes'=>(int)$row->size_bytes])->all(),
            'accounts'=>$accounts,
            'can_propose'=>$isEligible && (string)$doc->status==='REALIZATION_SUBMITTED'
                && (!$short || (string)$short->status==='REJECTED') && $canReview,
            'can_decide'=>$isEligible && (string)$doc->status==='SHORTFALL_APPROVAL'
                && $short && (string)$short->status==='PENDING_APPROVAL' && $canApprove,
            'can_release'=>$isEligible && (string)$doc->status==='SHORTFALL_APPROVAL'
                && $short && (string)$short->status==='APPROVED' && $canRelease,
            'can_confirm'=>$isEligible && (string)$doc->status==='SHORTFALL_RELEASED'
                && $short && (string)$short->status==='RELEASED' && $canConfirm,
            'timeline'=>$events->map(fn($e)=>['action'=>(string)$e->action_code,
                'status'=>(string)$e->to_status,'actor'=>(array)($e->actor_snapshot??[]),
                'reason'=>(string)($e->reason??''),'at'=>$e->occurred_at?->toIso8601String()])->all(),
        ];
    }

    public function propose(User $actor,string $id,array $input): array
    {
        $this->enabled();
        [$version,$key]=$this->requestInput($id,$input);
        $accountId=strtoupper(trim((string)($input['funding_treasury_account_id']??'')));
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD',$accountId)) throw new DomainException('Rekening sumber dana wajib diisi.');
        $note=$this->note($input['reviewer_note']??'',2000);
        $fp=Contract::eventFingerprint([$id,'CLASSIFY_SHORTFALL',(string)$actor->getKey(),$accountId,$note]);
        return DB::transaction(function() use ($actor,$id,$version,$key,$accountId,$note,$fp):array {
            $doc=$this->lockedAuthorized($actor,$id,'CLASSIFY_SHORTFALL');
            if ($old=$this->replay($doc,$actor,$key,$fp,'CLASSIFY_SHORTFALL')) return $old;
            $real=$this->realization($doc);
            // ERP_PD_FLOW_V2_I10_SHORTFALL_REVIEW_GATE: no settlement on disputed I09 actuals.
            if (Schema::hasTable('pur_v2_i09_reviewer_snapshots')) {
                $review=DB::table('pur_v2_i09_reviewer_snapshots')->where('request_id',$id)
                    ->orderByDesc('revision')->first();
                if ($review && (string)$review->status==='CORRECTION_REQUIRED') {
                    throw new DomainException('Respons koreksi I10 belum diselesaikan dengan snapshot I09 yang sesuai; tambahan dana ditahan.');
                }
            }
            Contract::assertStage('PROPOSE',(string)$doc->status,(string)$real->classification,(string)$doc->mode,(string)$doc->category_code);
            $this->version($doc,$version);
            $latest=$this->latest($doc,true);
            if ($latest && (string)$latest->status!=='REJECTED') throw new DomainException('Permintaan tambahan sebelumnya masih berjalan.');
            $amount=Contract::shortfall((string)$real->released_amount,(string)$real->actual_total,
                (string)$real->difference_amount,(string)$real->classification);
            $account=$this->verifiedAccount((string)$doc->company_code,$accountId);
            $round=$latest?(int)$latest->round_no+1:1;
            $shortId=(string)Str::ulid();
            $next=Machine::next((string)$doc->status,'CLASSIFY_SHORTFALL',(string)$doc->category_code,(string)$doc->mode);
            $event=$this->event($doc,$actor,'CLASSIFY_SHORTFALL',$next,$key,$fp,$note,
                ['shortfall_id'=>$shortId,'round_no'=>$round,'amount'=>$amount,'account_id'=>$accountId]);
            $task=new FundRequestV2ApprovalTask();
            $task->forceFill(['request_id'=>$id,'step_code'=>'SHORTFALL_APPROVAL','round_no'=>$round,
                'status'=>'PENDING','assigned_role'=>'FINANCE','assigned_access_level'=>'APPROVER',
                'metadata'=>['shortfall_id'=>$shortId,'company_code'=>(string)$doc->company_code,
                    'source_chamber'=>(string)$doc->source_chamber,'amount'=>$amount]])->save();
            DB::table('pur_v2_shortfalls')->insert([
                'id'=>$shortId,'request_id'=>$id,'realization_id'=>(string)$real->id,'round_no'=>$round,
                'company_code'=>(string)$doc->company_code,'currency'=>'IDR',
                'initial_released_amount'=>(string)$real->released_amount,
                'realization_actual_total'=>(string)$real->actual_total,'shortfall_amount'=>$amount,
                'funding_treasury_account_id'=>$accountId,
                'funding_account_snapshot'=>json_encode($this->accountSnapshot($account),JSON_THROW_ON_ERROR),
                'status'=>'PENDING_APPROVAL','reviewer_note'=>$note!==''?$note:null,
                'proposed_by_user_id'=>(string)$actor->getKey(),'approval_task_id'=>(string)$task->getKey(),
                'propose_event_id'=>(string)$event->getKey(),'proposed_at'=>now(),
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            return $this->mutationResponse($doc,$shortId,$event,false);
        },3);
    }

    public function decide(User $actor,string $id,array $input): array
    {
        $this->enabled();
        [$version,$key]=$this->requestInput($id,$input);
        $decision=strtoupper(trim((string)($input['decision']??'')));
        if (!in_array($decision,['APPROVE','REJECT'],true)) throw new DomainException('Keputusan harus APPROVE/REJECT.');
        $reason=$this->note($input['reason']??'',2000);
        if ($decision==='REJECT' && strlen($reason)<5) throw new DomainException('Alasan penolakan minimal lima karakter.');
        $action=$decision==='APPROVE'?'SHORTFALL_APPROVE':'SHORTFALL_REJECT';
        $fp=Contract::eventFingerprint([$id,$action,(string)$actor->getKey(),$reason]);
        return DB::transaction(function() use ($actor,$id,$version,$key,$decision,$reason,$action,$fp):array {
            // SHORTFALL_REJECT is the approver authorization class in the existing I03 matrix.
            $doc=$this->lockedAuthorized($actor,$id,'SHORTFALL_REJECT');
            if ($old=$this->replay($doc,$actor,$key,$fp,$action)) return $old;
            $real=$this->realization($doc);
            Contract::assertStage('DECIDE',(string)$doc->status,(string)$real->classification,(string)$doc->mode,(string)$doc->category_code);
            $this->version($doc,$version);
            $short=$this->latest($doc,true);
            if (!$short || (string)$short->status!=='PENDING_APPROVAL') throw new DomainException('Tidak ada permintaan kekurangan yang menunggu approval.');
            if ((string)$short->proposed_by_user_id===(string)$actor->getKey()) throw new AuthorizationException('Reviewer tidak boleh menyetujui sendiri.');
            $task=FundRequestV2ApprovalTask::query()->whereKey((string)$short->approval_task_id)->lockForUpdate()->first();
            if (!$task || (string)$task->request_id!==$id || (string)$task->step_code!=='SHORTFALL_APPROVAL'
                || (int)$task->round_no!==(int)$short->round_no || (string)$task->status!=='PENDING'
                || (string)$task->assigned_role!=='FINANCE' || (string)$task->assigned_access_level!=='APPROVER'
                || ($task->assigned_user_id!==null && (string)$task->assigned_user_id!==(string)$actor->getKey())) {
                throw new AuthorizationException('Task Approver tidak valid atau sudah diputuskan.');
            }
            if ($decision==='APPROVE') $this->verifiedAccount((string)$doc->company_code,(string)$short->funding_treasury_account_id);
            $next=$decision==='APPROVE'?'SHORTFALL_APPROVAL':Machine::next((string)$doc->status,'SHORTFALL_REJECT',(string)$doc->category_code,(string)$doc->mode);
            $event=$this->event($doc,$actor,$action,$next,$key,$fp,$reason,
                ['shortfall_id'=>(string)$short->id,'round_no'=>(int)$short->round_no,'decision'=>$decision]);
            $task->forceFill(['status'=>$decision==='APPROVE'?'APPROVED':'REJECTED',
                'decision'=>$decision,'decision_reason'=>$reason!==''?$reason:null,
                'decided_by_user_id'=>(string)$actor->getKey(),
                'actor_snapshot'=>$this->actorSnapshot($actor),'decided_at'=>now()])->save();
            DB::table('pur_v2_shortfalls')->where('id',$short->id)->update([
                'status'=>$decision==='APPROVE'?'APPROVED':'REJECTED',
                'approved_by_user_id'=>$decision==='APPROVE'?(string)$actor->getKey():null,
                'decision_event_id'=>(string)$event->getKey(),'decision_note'=>$reason!==''?$reason:null,
                'decided_at'=>now(),'updated_at'=>now(),
            ]);
            return $this->mutationResponse($doc,(string)$short->id,$event,false);
        },3);
    }

    public function release(User $actor,string $id,array $input,UploadedFile $proof): array
    {
        $this->enabled();
        [$version,$key]=$this->requestInput($id,$input);
        $amount=Contract::amount((string)($input['amount']??''));
        $date=FundRequestV2FinanceReviewerService::date((string)($input['transferred_on']??''));
        if (!$date || $date>now('Asia/Makassar')->toDateString()) throw new DomainException('Tanggal transfer tidak valid atau di masa depan.');
        $bankRef=Contract::transferRef((string)($input['bank_transfer_reference']??''));
        $note=$this->note($input['note']??'',1000);
        $meta=$this->fileMeta($proof);
        $fp=Contract::eventFingerprint([$id,'SHORTFALL_RELEASE',(string)$actor->getKey(),$amount,$date,$bankRef,$note,$meta['sha']]);
        $path=$this->saveFile($id,'transfer',$proof,$meta['ext']);
        $committed=false;
        try {
            $result=DB::transaction(function() use ($actor,$id,$version,$key,$amount,$date,$bankRef,$note,$meta,$path,$fp):array {
                $doc=$this->lockedAuthorized($actor,$id,'SHORTFALL_RELEASE');
                if ($old=$this->replay($doc,$actor,$key,$fp,'SHORTFALL_RELEASE')) return $old;
                $real=$this->realization($doc);
                Contract::assertStage('RELEASE',(string)$doc->status,(string)$real->classification,(string)$doc->mode,(string)$doc->category_code);
                $this->version($doc,$version);
                $short=$this->latest($doc,true);
                if (!$short || (string)$short->status!=='APPROVED' || !$short->decision_event_id || !$short->approved_by_user_id) {
                    throw new DomainException('Tambahan dana belum disetujui Approver.');
                }
                $task=FundRequestV2ApprovalTask::query()->whereKey((string)$short->approval_task_id)->first();
                if (!$task || $task->status!=='APPROVED'||(string)$task->decided_by_user_id!==(string)$short->approved_by_user_id) {
                    throw new DomainException('Approval task tambahan dana tidak konsisten.');
                }
                if (!Contract::equal($amount,(string)$short->shortfall_amount)) {
                    throw new DomainException('Nilai transfer harus persis sesuai kekurangan yang disetujui.');
                }
                $this->verifiedAccount((string)$doc->company_code,(string)$short->funding_treasury_account_id);
                // ERP_PD_FLOW_V2_I10_BENEFICIARY_GATE: stop fund release to an unverified recipient.
                if (!Schema::hasTable('pur_v2_i10_beneficiaries')) {
                    throw new DomainException('Schema rekening tujuan I10 belum siap. Transfer tambahan ditahan.');
                }
                $beneficiary=DB::table('pur_v2_i10_beneficiaries')->where('request_id',$id)
                    ->lockForUpdate()->first();
                if (!$beneficiary || (string)$beneficiary->company_code!==(string)$doc->company_code
                    || (string)$beneficiary->status!=='VERIFIED' || !$beneficiary->verified_by_user_id
                    || !$beneficiary->account_number_ciphertext) {
                    throw new DomainException('Rekening tujuan tambahan dana belum diverifikasi Finance I10. Transfer ditahan.');
                }
                $exists=DB::table('pur_v2_disbursements')->where('company_code',(string)$doc->company_code)
                    ->where('funding_treasury_account_id',(string)$short->funding_treasury_account_id)
                    ->where('bank_transfer_reference',$bankRef)->exists();
                $existsShort=DB::table('pur_v2_shortfalls')->where('company_code',(string)$doc->company_code)
                    ->where('funding_treasury_account_id',(string)$short->funding_treasury_account_id)
                    ->where('bank_transfer_reference',$bankRef)->exists();
                if ($exists || $existsShort) throw new DomainException('Referensi transfer sudah digunakan.');
                $next=Machine::next((string)$doc->status,'SHORTFALL_RELEASE',(string)$doc->category_code,(string)$doc->mode);
                $event=$this->event($doc,$actor,'SHORTFALL_RELEASE',$next,$key,$fp,$note,
                    ['shortfall_id'=>(string)$short->id,'amount'=>$amount,'bank_reference'=>$bankRef,'proof_sha256'=>$meta['sha']]);
                DB::table('pur_v2_shortfalls')->where('id',$short->id)->update([
                    'status'=>'RELEASED','transferred_on'=>$date,'bank_transfer_reference'=>$bankRef,
                    'proof_storage_path'=>$path,'proof_original_name'=>$meta['name'],
                    'proof_mime_type'=>$meta['mime'],'proof_size_bytes'=>$meta['size'],'proof_sha256'=>$meta['sha'],
                    'released_by_user_id'=>(string)$actor->getKey(),'release_event_id'=>(string)$event->getKey(),
                    'released_at'=>now(),'updated_at'=>now(),
                ]);
                return $this->mutationResponse($doc,(string)$short->id,$event,false);
            },3);
            $committed=!$result['replayed'];
            return $result;
        } finally {
            if (!$committed) Storage::disk('local')->delete($path);
        }
    }

    public function confirm(User $actor,string $id,array $input,?UploadedFile $proof=null): array
    {
        $this->enabled();
        [$version,$key]=$this->requestInput($id,$input);
        $confirmed=filter_var($input['confirmed']??false,FILTER_VALIDATE_BOOLEAN);
        if (!$confirmed) throw new DomainException('Requester wajib mengonfirmasi dana tambahan diterima.');
        $amount=Contract::amount((string)($input['received_amount']??''));
        $note=$this->note($input['note']??'',2000);
        $meta=$proof?$this->fileMeta($proof):null;
        $fp=Contract::eventFingerprint([$id,'REALIZATION_CONFIRM',(string)$actor->getKey(),$amount,$note,$meta['sha']??null]);
        $path=$proof?$this->saveFile($id,'confirmation',$proof,$meta['ext']):null;
        $committed=false;
        try {
            $result=DB::transaction(function() use ($actor,$id,$version,$key,$amount,$note,$meta,$path,$fp):array {
                $doc=$this->lockedAuthorized($actor,$id,'REALIZATION_CONFIRM');
                if ((string)$doc->requester_user_id!==(string)$actor->getKey()) {
                    throw new AuthorizationException('Hanya requester asal dapat mengonfirmasi.');
                }
                if ($old=$this->replay($doc,$actor,$key,$fp,'REALIZATION_CONFIRM')) return $old;
                $real=$this->realization($doc);
                Contract::assertStage('CONFIRM',(string)$doc->status,(string)$real->classification,(string)$doc->mode,(string)$doc->category_code);
                $this->version($doc,$version);
                $short=$this->latest($doc,true);
                if (!$short || (string)$short->status!=='RELEASED' || !$short->proof_sha256 || !$short->release_event_id) {
                    throw new DomainException('Transfer tambahan belum dicatat Finance Reviewer.');
                }
                if (!Contract::equal($amount,(string)$short->shortfall_amount)) {
                    throw new DomainException('Nominal diterima harus cocok dengan dana tambahan yang release.');
                }
                // Confirmation does not alter I10 actual quantities or invoices; reviewer audits later.
                $next=Machine::next((string)$doc->status,'REALIZATION_CONFIRM',(string)$doc->category_code,(string)$doc->mode);
                $event=$this->event($doc,$actor,'REALIZATION_CONFIRM',$next,$key,$fp,$note,
                    ['shortfall_id'=>(string)$short->id,'received_amount'=>$amount,
                        'optional_document_sha256'=>$meta['sha']??null]);
                DB::table('pur_v2_shortfalls')->where('id',$short->id)->update([
                    'status'=>'CONFIRMED','confirmed_amount'=>$amount,'confirmed_by_user_id'=>(string)$actor->getKey(),
                    'confirmation_note'=>$note!==''?$note:null,
                    'confirmation_proof_path'=>$path,'confirmation_proof_name'=>$meta['name']??null,
                    'confirmation_proof_mime'=>$meta['mime']??null,'confirmation_proof_size'=>$meta['size']??null,
                    'confirmation_proof_sha256'=>$meta['sha']??null,
                    'confirmation_event_id'=>(string)$event->getKey(),'confirmed_at'=>now(),'updated_at'=>now(),
                ]);
                return $this->mutationResponse($doc,(string)$short->id,$event,false);
            },3);
            $committed=!$result['replayed'];return $result;
        } finally {
            if (!$committed && $path) Storage::disk('local')->delete($path);
        }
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

    public function privateProof(User $actor,string $id,string $type): object
    {
        $this->enabled();
        if (!in_array($type,['transfer','confirmation'],true)) throw new DomainException('Jenis bukti tidak dikenal.');
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access->assertCanView($doc,$actor);
        $short=$this->latest($doc);
        if (!$short) throw new DomainException('Bukti belum tersedia.');
        $path=(string)($type==='transfer'?$short->proof_storage_path:$short->confirmation_proof_path);
        $name=(string)($type==='transfer'?$short->proof_original_name:$short->confirmation_proof_name);
        $mime=(string)($type==='transfer'?$short->proof_mime_type:$short->confirmation_proof_mime);
        if (!$path || !str_starts_with($path,'purchasing-v2/shortfall/'.$id.'/') || !Storage::disk('local')->exists($path)) {
            throw new DomainException('File bukti privat tidak ditemukan.');
        }
        return (object)['storage_path'=>$path,'original_name'=>$name,'mime_type'=>$mime];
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
            throw new DomainException('Idempotency key digunakan untuk aksi/payload berbeda.');
        }
        $short=DB::table('pur_v2_shortfalls')->where('request_id',$doc->getKey())
            ->where(function($q) use ($old):void {
                $q->where('propose_event_id',$old->getKey())->orWhere('decision_event_id',$old->getKey())
                  ->orWhere('release_event_id',$old->getKey())->orWhere('confirmation_event_id',$old->getKey());
            })->first();
        if (!$short) throw new DomainException('Data idempotency lama tidak konsisten.');
        return $this->mutationResponse($doc,(string)$short->id,$old,true);
    }
    private function event(FundRequestV2 $doc,User $actor,string $action,string $next,string $key,string $fp,string $reason,array $metadata): FundRequestV2Event
    {
        $from=(string)$doc->status;$number=(int)$doc->lock_version+1;
        $event=new FundRequestV2Event();
        $event->forceFill(['request_id'=>(string)$doc->getKey(),'sequence_no'=>$number,
            'action_code'=>$action,'from_status'=>$from,'to_status'=>$next,
            'actor_user_id'=>(string)$actor->getKey(),'actor_snapshot'=>$this->actorSnapshot($actor),
            'reason'=>$reason!==''?$reason:null,'idempotency_key'=>$key,
            'operation_fingerprint'=>$fp,'metadata'=>$metadata,'occurred_at'=>now()])->save();
        $doc->forceFill(['status'=>$next,'lock_version'=>$number,'status_changed_at'=>now()])->save();
        return $event;
    }
    private function realization(FundRequestV2 $doc): object
    {
        $real=DB::table('pur_v2_realizations')->where('request_id',$doc->getKey())->first();
        if (!$real) throw new DomainException('Realisasi Dana tidak ditemukan.');
        Contract::shortfall((string)$real->released_amount,(string)$real->actual_total,
            (string)$real->difference_amount,(string)$real->classification);
        $release=DB::table('pur_v2_disbursements')->where('request_id',$doc->getKey())->first();
        if (!$release || (string)$release->status!=='RELEASED'
            || (string)$release->company_code!==(string)$doc->company_code
            || !Contract::equal((string)$release->amount,(string)$real->released_amount)) {
            throw new DomainException('Realisasi tidak cocok dengan pencairan awal.');
        }
        return $real;
    }
    private function latest(FundRequestV2 $doc,bool $lock=false): ?object
    {
        $query=DB::table('pur_v2_shortfalls')->where('request_id',$doc->getKey())->orderByDesc('round_no');
        return $lock?$query->lockForUpdate()->first():$query->first();
    }
    private function version(FundRequestV2 $doc,int $version): void
    {
        if ((int)$doc->lock_version!==$version) throw new DomainException('Versi request berubah. Muat ulang halaman.');
    }
    private function verifiedAccount(string $company,string $id): object
    {
        if (!Schema::hasTable('finance_treasury_accounts')||!Schema::hasTable('finance_chart_of_accounts')) {
            throw new DomainException('Master Finance Treasury belum tersedia.');
        }
        $account=DB::table('finance_treasury_accounts as a')
            ->join('finance_chart_of_accounts as c','c.id','=','a.finance_coa_id')
            ->where('a.id',$id)->where('a.company_code',$company)->where('a.is_active',true)
            ->where('a.account_type','BANK')->where('c.is_active',true)
            ->where('c.is_postable',true)->where('c.is_header',false)
            ->first(['a.id','a.company_code','a.code','a.name','a.bank_name','a.account_number',
                'c.code as coa_code']);
        if (!$account) throw new DomainException('Rekening sumber dana tidak aktif atau berbeda PT.');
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
    private function note(mixed $value,int $max): string
    {
        $note=trim((string)$value);
        if (strlen($note)>$max) throw new DomainException('Catatan terlalu panjang.');
        return $note;
    }
    private function fileMeta(UploadedFile $file): array
    {
        if (!$file->isValid() || !$file->getRealPath() || $file->getSize()<1
            || $file->getSize()>(int)config('purchasing_v2_i11.max_proof_bytes',10485760)) {
            throw new DomainException('Bukti harus berukuran 1 byte–10 MB dan valid.');
        }
        $mime=(string)$file->getMimeType();
        $ext=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null;
        if (!$ext) throw new DomainException('Format bukti hanya PDF/JPG/PNG/WebP.');
        $sha=hash_file('sha256',(string)$file->getRealPath());
        if (!$sha) throw new DomainException('Bukti gagal dibaca.');
        $name=basename(str_replace('\\','/',(string)$file->getClientOriginalName()));
        $stem=preg_replace('/[^\pL\pN ._-]+/u','_',pathinfo($name,PATHINFO_FILENAME))?:'bukti';
        $stem=function_exists('mb_substr')?mb_substr($stem,0,180):substr($stem,0,180);
        return ['mime'=>$mime,'ext'=>$ext,'sha'=>$sha,'name'=>$stem.'.'.$ext,'size'=>(int)$file->getSize()];
    }
    private function saveFile(string $requestId,string $type,UploadedFile $file,string $ext): string
    {
        $folder='purchasing-v2/shortfall/'.$requestId.'/'.$type;
        $path=Storage::disk('local')->putFileAs($folder,$file,(string)Str::ulid().'.'.$ext);
        if (!$path) throw new DomainException('Bukti gagal disimpan ke storage privat.');
        return $path;
    }
    private function enabled(): void
    {
        if (config('purchasing_v2_i11.shortfall_enabled')!==true) {
            throw new AuthorizationException('Alur Tambahan Dana belum diaktifkan.');
        }
    }
    private function allowed(FundRequestV2 $doc,User $actor,string $action): bool
    {
        try {$this->access->authorize($doc,$action,(string)$actor->getKey());return true;}
        catch (AuthorizationException|DomainException) {return false;}
    }
    private function summary(FundRequestV2 $doc,object $real,?object $short): array
    {
        return ['id'=>(string)$doc->getKey(),'request_number'=>(string)$doc->request_number,
            'requester'=>['name'=>(string)$doc->requester_name_snapshot,'nisj'=>(string)$doc->requester_nisj_snapshot],
            'company_code'=>(string)$doc->company_code,'source_chamber'=>(string)$doc->source_chamber,
            'category_code'=>(string)$doc->category_code,'status'=>(string)$doc->status,
            'lock_version'=>(int)$doc->lock_version,
            'realization'=>['classification'=>(string)$real->classification,
                'initial_release'=>(string)$real->released_amount,'actual_total'=>(string)$real->actual_total,
                'difference_amount'=>(string)$real->difference_amount],
            'shortfall_status'=>$short?(string)$short->status:null];
    }
    private function shortSummary(object $row): array
    {
        $snapshot=json_decode((string)$row->funding_account_snapshot,true);
        return ['id'=>(string)$row->id,'round_no'=>(int)$row->round_no,'status'=>(string)$row->status,
            'shortfall_amount'=>(string)$row->shortfall_amount,
            'funding_account'=>is_array($snapshot)?$snapshot:null,
            'reviewer_note'=>(string)($row->reviewer_note??''),'decision_note'=>(string)($row->decision_note??''),
            'transferred_on'=>(string)($row->transferred_on??''),
            'bank_transfer_reference'=>(string)($row->bank_transfer_reference??''),
            'proof_available'=>(bool)$row->proof_sha256,
            'confirmation_proof_available'=>(bool)$row->confirmation_proof_sha256,
            'confirmed_amount'=>$row->confirmed_amount===null?null:(string)$row->confirmed_amount,
            'confirmation_note'=>(string)($row->confirmation_note??'')];
    }
    private function actorSnapshot(User $actor): array
    {
        return ['user_id'=>(string)$actor->getKey(),'name'=>(string)($actor->name??''),
            'nisj'=>(string)($actor->nisj??'')];
    }
    private function mutationResponse(FundRequestV2 $doc,string $shortId,FundRequestV2Event $event,bool $replayed): array
    {
        return ['replayed'=>$replayed,'event_id'=>(string)$event->getKey(),'shortfall_id'=>$shortId,
            'status'=>(string)$doc->status,'lock_version'=>(int)$doc->lock_version];
    }
}
