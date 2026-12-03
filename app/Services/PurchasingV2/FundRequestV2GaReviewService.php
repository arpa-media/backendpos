<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2GaContract as Ga;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\PurchasingV2\FundRequestV2ApprovalTask;
use App\Models\PurchasingV2\FundRequestV2Event;
use App\Models\User;
use App\Support\PurchasingV2\FundRequestV2Estimate;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class FundRequestV2GaReviewService
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $access,
        private readonly FundRequestV2GaDelegationGuard $delegate) {}

    private function enabled():void
    {
        if (config('purchasing_v2_i15.ga_enabled')!==true) throw new AuthorizationException('Review General Affair belum diaktifkan.');
    }

    public function queue(User $actor,?string $company=null):array
    {
        $this->enabled();
        $company=strtoupper(trim((string)$company));
        if ($company!=='' && !in_array($company,['BKJB','MDMF','APB'],true)) throw new DomainException('PT tidak valid.');
        $limit=max(20,min(300,(int)config('purchasing_v2_i15.queue_scan_limit',300)));
        $q=FundRequestV2::query()->where('mode','PENGAJUAN')->whereIn('category_code',['ASSET','SERVICE'])
            ->whereIn('status',['GA_REVIEW','FINANCE_REVIEW','FINANCE_APPROVAL','PO_ISSUED',
                'FUNDS_RELEASED','REALIZATION_SUBMITTED','SHORTFALL_APPROVAL','SHORTFALL_RELEASED',
                'SURPLUS_RETURN_PENDING','SURPLUS_RETURN_VERIFICATION','FINAL_REVIEW','FINAL_APPROVAL',
                'GR_COMPLETED','SETTLED']);
        if ($company!=='') $q->where('company_code',$company);
        $rows=$q->orderByDesc('status_changed_at')->limit($limit+1)->get();
        $items=[];
        foreach($rows->take($limit) as $doc) {
            try {
                $this->access->assertCanView($doc,$actor);
                if ($doc->status==='GA_REVIEW') {
                    $this->access->authorize($doc,'GA_SUBMIT',(string)$actor->getKey());
                    app(FundRequestV2V7I07FinanceProofService::class)->assertReady($doc, 'GA_REVIEW', (string)$actor->getKey());
                }
                else if (!$this->delegate->canExecute($doc,$actor)) continue;
                $items[]=$this->summary($doc);
            }catch(AuthorizationException|DomainException) { /* No cross-PT leakage. */ }
        }
        return ['items'=>$items,'has_more'=>$rows->count()>$limit];
    }

    public function show(User $actor,string $id):array
    {
        $this->enabled();
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access->assertCanView($doc,$actor);
        Ga::assertEligible((string)$doc->mode,(string)$doc->category_code);
        $owner=(string)$doc->requester_user_id===(string)$actor->getKey();
        $ga=$this->canReview($doc,$actor);
        $gaProof = (string)$doc->status === 'GA_REVIEW'
            ? app(FundRequestV2V7I07FinanceProofService::class)->inspect($doc,'GA_REVIEW',(string)$actor->getKey())
            : ['ready'=>false,'path'=>'','reason'=>'Review GA belum aktif.'];
        $executor=$this->delegate->canExecute($doc,$actor);
        if (!$owner && !$ga && !$executor) throw new AuthorizationException('Akses GA tidak diizinkan.');
        $review=DB::table('pur_v2_ga_reviews')->where('request_id',$id)->first();
        $task=FundRequestV2ApprovalTask::query()->where('request_id',$id)->where('step_code','GA')
            ->orderByDesc('created_at')->first();
        $snap=(array)($doc->context_snapshot??[]);
        $items=$doc->items()->orderBy('line_no')->get(['id','line_no','item_name','qty','uom','estimated_unit_price','estimated_total']);
        $events=$doc->events()->orderBy('sequence_no')->get(['action_code','to_status','actor_snapshot','reason','occurred_at']);
        return [...$this->summary($doc),
            'requester'=>['name'=>(string)$doc->requester_name_snapshot,'nisj'=>(string)$doc->requester_nisj_snapshot],
            'request_note'=>(string)($snap['request_note']??''),
            'ga_ticket_reference'=>(string)($snap['ga_ticket_reference']??''),
            'outlet_id'=>$doc->outlet_id,
            'items'=>$items->map(fn($i)=>['id'=>(string)$i->id,'line_no'=>(int)$i->line_no,
                'item_name'=>(string)$i->item_name,'qty'=>(string)$i->qty,'uom'=>(string)$i->uom,
                'estimated_unit_price'=>$i->estimated_unit_price===null?null:(string)$i->estimated_unit_price,
                'estimated_total'=>$i->estimated_total===null?null:(string)$i->estimated_total])->all(),
            'ga_review'=>$review ? [
                'id'=>(string)$review->id,'vendor_name'=>(string)$review->vendor_name,
                'estimated_total'=>(string)$review->estimated_total,
                'executor_user_id'=>(string)$review->ga_executor_user_id,
                'warranty_months'=>(int)$review->warranty_months,
                'warranty_note'=>(string)$review->warranty_note,'ga_notes'=>(string)$review->ga_notes,
                'ticket_number'=>(string)($review->ga_ticket_number??''),'status'=>(string)$review->status,
                'submitted_at'=>(string)$review->submitted_at,
                'requester_confirmed_at'=>$review->requester_confirmed_at ? (string)$review->requester_confirmed_at : null,
            ]:null,
            'can_review'=>$ga && $gaProof['ready'] && (string)$doc->status==='GA_REVIEW' && $task && $task->status==='PENDING' && !$review,
            'can_realize'=>$executor && (string)$doc->status==='FUNDS_RELEASED',
            'can_confirm'=>$owner && in_array((string)$doc->status,['GR_COMPLETED','SETTLED'],true)
                && $review && !$review->requester_confirmed_at,
            'timeline'=>$events->map(fn($e)=>['action'=>(string)$e->action_code,'status'=>(string)$e->to_status,
                'actor'=>(array)($e->actor_snapshot??[]),'reason'=>(string)($e->reason??''),
                'at'=>$e->occurred_at?->toIso8601String()])->all(),
        ];
    }

    /** @param array<string,mixed> $in */
    public function decide(User $actor,string $id,array $in):array
    {
        $this->enabled();
        $decision=strtoupper((string)($in['decision']??''));
        if(!in_array($decision,['SUBMIT','RETURN'],true)) throw new DomainException('Keputusan GA harus SUBMIT/RETURN.');
        $version=(int)($in['expected_version']??-1);$key=(string)($in['idempotency_key']??'');
        FundRequestV2FinanceReviewerService::assertRequestInput($id,$version,$key);
        $reason=trim((string)($in['reason']??''));
        if($decision==='RETURN' && strlen($reason)<5) throw new DomainException('Alasan pengembalian GA wajib minimal 5 karakter.');
        if(strlen($reason)>2000) throw new DomainException('Alasan terlalu panjang.');
        $data=null;
        if ($decision==='SUBMIT') {
            $vendor=Ga::vendor((string)($in['vendor_name']??''),(string)($in['warranty_note']??''),
                (int)($in['warranty_months']??0),(string)($in['ga_notes']??''));
            $data=['vendor'=>$vendor,'items'=>$in['items']??[]];
        }
        $action=$decision==='SUBMIT'?'GA_SUBMIT':'GA_RETURN';
        $fp=hash('sha256',json_encode([$id,$action,(string)$actor->getKey(),$reason,$data],JSON_THROW_ON_ERROR));
        return DB::transaction(function()use($actor,$id,$version,$key,$decision,$action,$reason,$data,$fp):array {
            $doc=FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->access->assertCanView($doc,$actor);
            $this->access->authorize($doc,$action,(string)$actor->getKey());
            Ga::assertEligible((string)$doc->mode,(string)$doc->category_code);
            $old=$this->oldEvent($doc,$actor,$key,$fp,$action);
            if($old) return ['replayed'=>true,'status'=>(string)$doc->status,'lock_version'=>(int)$doc->lock_version];
            if((int)$doc->lock_version!==$version || (string)$doc->status!=='GA_REVIEW') throw new DomainException('Versi/status review GA berubah.');
            $tasks=FundRequestV2ApprovalTask::query()->where('request_id',$id)
                ->where('step_code','GA')->where('status','PENDING')->lockForUpdate()->get();
            // Verified under the root lock: no forged GA_REVIEW or orphan Executive task.
            app(FundRequestV2V7I07FinanceProofService::class)->assertReady($doc,'GA_REVIEW',(string)$actor->getKey(),true);
            if($tasks->count()!==1) throw new DomainException('Task GA tidak tersedia atau ambigu.');
            $task=$tasks->first();
            if((string)$task->assigned_role!=='GENERAL_AFFAIR'
                || ($task->assigned_user_id && (string)$task->assigned_user_id!==(string)$actor->getKey())) {
                throw new AuthorizationException('Penugasan GA tidak cocok.');
            }
            $priced=null;$ticket=null;
            if($decision==='SUBMIT') {
                if(DB::table('pur_v2_ga_reviews')->where('request_id',$id)->exists()) throw new DomainException('Review GA sudah dikirim.');
                $priced=Ga::pricedItems($data['items'],$doc->items()->orderBy('line_no')->lockForUpdate()->get());
                $ref=trim((string)(($doc->context_snapshot??[])['ga_ticket_reference']??''));
                $ticket=$this->validateTicket($doc,$ref);
            }
            $next=Machine::next((string)$doc->status,$action,(string)$doc->category_code,(string)$doc->mode);
            $task->forceFill(['status'=>$decision==='SUBMIT'?'APPROVED':'REJECTED',
                'decision'=>$decision,'decision_reason'=>$reason?:null,'decided_by_user_id'=>(string)$actor->getKey(),
                'actor_snapshot'=>$this->actorSnapshot($actor),'decided_at'=>now()])->save();
            $event=$this->event($doc,$actor,$action,$next,$key,$fp,$reason,[
                'ga_task_id'=>(string)$task->getKey(),
                'estimated_total'=>$priced['total']??null,'ticket_id'=>$ticket?->id,
                'delegated_executor_user_id'=>$decision==='SUBMIT'?(string)$actor->getKey():null,
            ]);
            if($decision==='SUBMIT') {
                foreach($priced['items'] as $line) {
                    $doc->items()->whereKey($line['request_item_id'])->update([
                        'estimated_unit_price'=>$line['estimated_unit_price'],
                        'estimated_total'=>$line['estimated_total'],
                        'updated_at'=>now(),
                    ]);
                }
                $reviewId=(string)Str::ulid();
                DB::table('pur_v2_ga_reviews')->insert([
                    'id'=>$reviewId,'request_id'=>$id,'company_code'=>(string)$doc->company_code,
                    'category_code'=>(string)$doc->category_code,'ga_task_id'=>(string)$task->getKey(),
                    'ga_executor_user_id'=>(string)$actor->getKey(),'vendor_name'=>$data['vendor']['vendor_name'],
                    'ga_ticket_number'=>$ticket?->ticket_no,'ga_ticket_id'=>$ticket?->id,
                    'warranty_months'=>$data['vendor']['warranty_months'],
                    'warranty_note'=>$data['vendor']['warranty_note'],
                    'ga_notes'=>$data['vendor']['ga_notes'],'estimated_total'=>$priced['total'],
                    'estimated_items_snapshot'=>json_encode($priced['items'],JSON_THROW_ON_ERROR),
                    'status'=>'SUBMITTED','submit_event_id'=>(string)$event->getKey(),
                    'submitted_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
                ]);
                $round=(int)FundRequestV2ApprovalTask::query()->where('request_id',$id)
                    ->where('step_code','FINANCE_REVIEW')->max('round_no')+1;
                $newTask=new FundRequestV2ApprovalTask();
                $newTask->forceFill(['request_id'=>$id,'step_code'=>'FINANCE_REVIEW',
                    'round_no'=>$round,'status'=>'PENDING',
                    'assigned_role'=>'FINANCE','assigned_access_level'=>'REVIEWER',
                    'metadata'=>['source_chamber'=>(string)$doc->source_chamber,
                        'company_code'=>(string)$doc->company_code,'ga_review_id'=>$reviewId]])->save();
            }
            return ['replayed'=>false,'status'=>$next,'lock_version'=>(int)$doc->lock_version,
                'estimated_total'=>$priced['total']??null];
        },3);
    }

    public function reopen(User $actor,string $id,array $in):array
    {
        $this->enabled();
        $version=(int)($in['expected_version']??-1);$key=(string)($in['idempotency_key']??'');
        FundRequestV2FinanceReviewerService::assertRequestInput($id,$version,$key);
        $action='REVISE_REQUEST';$fp=hash('sha256',json_encode([$id,$action,(string)$actor->getKey(),'GA_RETURN'],JSON_THROW_ON_ERROR));
        return DB::transaction(function()use($actor,$id,$version,$key,$action,$fp):array{
            $doc=FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->access->assertCanView($doc,$actor);
            if((string)$doc->requester_user_id!==(string)$actor->getKey()) throw new AuthorizationException('Hanya requester dapat membuka revisi GA.');
            $this->access->authorize($doc,$action,(string)$actor->getKey());
            $old=$this->oldEvent($doc,$actor,$key,$fp,$action);
            if($old) return ['replayed'=>true,'status'=>(string)$doc->status,'lock_version'=>(int)$doc->lock_version];
            if((int)$doc->lock_version!==$version || (string)$doc->status!=='REVISION_REQUIRED') throw new DomainException('Versi/status revisi GA berubah.');
            $last=FundRequestV2Event::query()->where('request_id',$id)->orderByDesc('sequence_no')->first();
            if(!$last || $last->action_code!=='GA_RETURN') throw new DomainException('Tidak ada pengembalian GA yang valid.');
            $next=Machine::next('REVISION_REQUIRED',$action,(string)$doc->category_code,(string)$doc->mode);
            $this->event($doc,$actor,$action,$next,$key,$fp,'',['reopened_after'=>'GA_RETURN']);
            return ['replayed'=>false,'status'=>$next,'lock_version'=>(int)$doc->lock_version];
        },3);
    }

    public function confirmCompletion(User $actor,string $id,array $in):array
    {
        $this->enabled();
        $version=(int)($in['expected_version']??-1);$key=(string)($in['idempotency_key']??'');
        FundRequestV2FinanceReviewerService::assertRequestInput($id,$version,$key);
        $note=trim((string)($in['note']??''));
        if(strlen($note)>2000) throw new DomainException('Catatan konfirmasi terlalu panjang.');
        $action='GA_REQUESTER_CONFIRM';
        $fp=hash('sha256',json_encode([$id,$action,(string)$actor->getKey(),$note],JSON_THROW_ON_ERROR));
        return DB::transaction(function()use($actor,$id,$version,$key,$note,$action,$fp):array{
            $doc=FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->access->assertCanView($doc,$actor);
            if(!$actor->is_active || (string)$doc->requester_user_id!==(string)$actor->getKey()) throw new AuthorizationException('Hanya requester asli dapat konfirmasi pekerjaan GA.');
            Ga::assertEligible((string)$doc->mode,(string)$doc->category_code);
            $old=$this->oldEvent($doc,$actor,$key,$fp,$action);
            if($old) return ['replayed'=>true,'status'=>(string)$doc->status];
            if((int)$doc->lock_version!==$version || !in_array((string)$doc->status,['GR_COMPLETED','SETTLED'],true)) throw new DomainException('Konfirmasi GA hanya setelah GR selesai.');
            $review=DB::table('pur_v2_ga_reviews')->where('request_id',$id)->lockForUpdate()->first();
            if(!$review || (string)$review->status!=='SUBMITTED' || $review->requester_confirmed_at) throw new DomainException('Delegasi GA tidak tersedia atau sudah dikonfirmasi.');
            $i12Done=Schema::hasTable('pur_v2_i12_completions')
                &&DB::table('pur_v2_i12_completions')->where('request_id',$id)->where('status','COMPLETED')->exists(); // ERP_PD_FLOW_V2_I12_GA_CONFIRM
            if(!$i12Done&&!DB::table('pur_v2_goods_receipts')->where('request_id',$id)->where('status','COMPLETED')->exists()) throw new DomainException('Dokumen GR/SA final belum tersedia.');
            $real=DB::table('pur_v2_realizations')->where('request_id',$id)->first();
            if(!$real || (string)$real->submitted_by_user_id!==(string)$review->ga_executor_user_id) throw new DomainException('Realisasi tidak dilakukan oleh executor GA yang sah.');
            $event=$this->event($doc,$actor,$action,(string)$doc->status,$key,$fp,$note,
                ['ga_review_id'=>(string)$review->id,'completion_after_gr'=>true]);
            DB::table('pur_v2_ga_reviews')->where('id',$review->id)->update([
                'status'=>'CONFIRMED','requester_confirmed_by_user_id'=>(string)$actor->getKey(),
                'requester_confirmation_event_id'=>(string)$event->getKey(),
                'requester_confirmation_note'=>$note?:null,'requester_confirmed_at'=>now(),'updated_at'=>now(),
            ]);
            return ['replayed'=>false,'status'=>(string)$doc->status,'confirmed'=>true];
        },3);
    }

    private function validateTicket(FundRequestV2 $doc,string $ref):?object
    {
        if($ref==='') return null;
        if(strlen($ref)>80 || !Schema::hasTable('ga_tickets')) throw new DomainException('Referensi Ticketing GA tidak valid.');
        $ticket=DB::table('ga_tickets')->where('ticket_no',$ref)->whereNull('deleted_at')->first();
        if(!$ticket || (string)$ticket->requester_user_id!==(string)$doc->requester_user_id) throw new DomainException('Nomor ticket tidak ditemukan atau bukan milik requester.');
        if($doc->scope_type==='OUTLET' && (string)$ticket->outlet_id!==(string)$doc->outlet_id) throw new DomainException('Outlet Ticketing GA berbeda dengan pengajuan.');
        if($ticket->outlet_id && Schema::hasTable('finance_outlet_company_mappings')) {
            $valid=DB::table('finance_outlet_company_mappings')->where('outlet_id',$ticket->outlet_id)
                ->where('company_code',(string)$doc->company_code)->where('is_active',true)->exists();
            if(!$valid) throw new DomainException('Ticket GA tidak cocok dengan PT yang diajukan.');
        }
        return $ticket;
    }

    private function canReview(FundRequestV2 $doc,User $actor):bool
    {
        try { $this->access->authorize($doc,'GA_SUBMIT',(string)$actor->getKey()); return true; }
        catch(AuthorizationException|DomainException) {return false;}
    }
    private function summary(FundRequestV2 $doc):array
    {
        return ['id'=>(string)$doc->getKey(),'request_number'=>(string)$doc->request_number,
            'company_code'=>(string)$doc->company_code,'source_chamber'=>(string)$doc->source_chamber,
            'category_code'=>(string)$doc->category_code,'status'=>(string)$doc->status,
            'lock_version'=>(int)$doc->lock_version,'requester_name'=>(string)$doc->requester_name_snapshot];
    }
    private function actorSnapshot(User $user):array
    {
        return ['user_id'=>(string)$user->getKey(),'name'=>(string)($user->name??''),
            'nisj'=>(string)($user->nisj??'')];
    }
    private function oldEvent(FundRequestV2 $doc,User $actor,string $key,string $fp,string $action):?FundRequestV2Event
    {
        $old=FundRequestV2Event::query()->where('request_id',$doc->id)->where('idempotency_key',$key)->first();
        if($old && (!hash_equals((string)$old->operation_fingerprint,$fp)
            || (string)$old->action_code!==$action || (string)$old->actor_user_id!==(string)$actor->getKey())) {
            throw new DomainException('Idempotency key telah dipakai oleh aksi berbeda.');
        }
        return $old;
    }
    private function event(FundRequestV2 $doc,User $actor,string $action,string $next,string $key,string $fp,string $reason,array $meta):FundRequestV2Event
    {
        $previous=(string)$doc->status;
        $seq=(int)$doc->lock_version+1;
        $doc->forceFill(['status'=>$next,'lock_version'=>$seq,'status_changed_at'=>now()])->save();
        $event=new FundRequestV2Event();
        $event->forceFill(['request_id'=>$doc->id,'sequence_no'=>$seq,'action_code'=>$action,
            'from_status'=>$previous,'to_status'=>$next,'actor_user_id'=>(string)$actor->getKey(),
            'actor_snapshot'=>$this->actorSnapshot($actor),'reason'=>$reason?:null,
            'idempotency_key'=>$key,'operation_fingerprint'=>$fp,'metadata'=>$meta,
            'occurred_at'=>now()])->save();
        return $event;
    }
}
