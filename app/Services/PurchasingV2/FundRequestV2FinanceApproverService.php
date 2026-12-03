<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2OrderContract as OrderContract;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\PurchasingV2\FundRequestV2ApprovalTask;
use App\Models\PurchasingV2\FundRequestV2Event;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** I08 approval + immutable PO + provisional AP sidecar. No legacy GL or treasury DML. */
final class FundRequestV2FinanceApproverService
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $access) {}

    public function queue(User $actor, ?string $company = null, ?string $chamber = null, bool $rework = false): array
    {
        $this->enabled($rework);
        $company = strtoupper(trim((string) $company));
        $chamber = strtoupper(trim((string) $chamber));
        if ($company !== '' && !in_array($company, ['BKJB','MDMF','APB'], true)) throw new DomainException('PT tidak valid.');
        if ($chamber !== '' && !isset(\App\Support\PurchasingV2\FundRequestV2PermissionCatalog::CHAMBERS[$chamber])) {
            throw new DomainException('Chamber tidak valid.');
        }
        $status = $rework ? 'REJECTED_BY_APPROVER' : 'FINANCE_APPROVAL';
        $step = $rework ? 'FINANCE_REWORK' : 'FINANCE_APPROVAL';
        $permission = $rework ? 'purchasing_v2.approval.finance_reviewer.process'
            : 'purchasing_v2.approval.finance_approver.process';
        if (!$actor->can($permission)) return ['items'=>[], 'has_more'=>false];
        $query = FundRequestV2::query()->where('mode', 'PENGAJUAN')->where('status', $status)
            ->whereHas('approvalTasks', fn ($q) => $q->where('step_code', $step)->where('status','PENDING'));
        if ($company !== '') $query->where('company_code', $company);
        if ($chamber !== '') $query->where('source_chamber', $chamber);
        $limit = max(20, min(400, (int) config('purchasing_v2_i08.queue_scan_limit', 400)));
        if (!$rework) $query->with(['approvalTasks','events']);
        $rows = $query->orderBy('status_changed_at')->orderBy('id')->limit($limit + 1)->get();
        $items = [];
        foreach ($rows->take($limit) as $doc) {
            if ($this->mayAct($actor, $doc, $rework ? 'REVIEWER_REWORK' : 'APPROVER_APPROVE')
                && ($rework || app(FundRequestV2V7I07FinanceProofService::class)->inspect($doc,'FINANCE_APPROVAL',(string)$actor->getKey())['ready'])) {
                $items[] = $this->summary($doc);
            }
        }
        return ['items'=>$items, 'has_more'=>$rows->count() > $limit];
    }

    public function show(User $actor, string $id, bool $rework = false): array
    {
        $this->enabled($rework);
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access->assertCanView($doc, $actor);
        $this->access->authorize($doc, $rework ? 'REVIEWER_REWORK' : 'APPROVER_APPROVE', (string) $actor->getKey());
        $doc->load(['items'=>fn ($q) => $q->orderBy('line_no'), 'events'=>fn ($q) => $q->orderBy('sequence_no')]);
        $proof = !$rework && (string)$doc->status === 'FINANCE_APPROVAL'
            ? app(FundRequestV2V7I07FinanceProofService::class)->inspect($doc,'FINANCE_APPROVAL',(string)$actor->getKey())
            : ['ready'=>false,'path'=>'','reason'=>'Dokumen bukan Finance Approval aktif.'];
        $pendingStep = $rework ? 'FINANCE_REWORK' : 'FINANCE_APPROVAL';
        $pending = $doc->approvalTasks()->where('step_code',$pendingStep)->where('status','PENDING')->first(['id','round_no']);
        $review = DB::table('pur_v2_finance_reviews')->where('request_id',$id)->where('decision','APPROVE')
            ->orderByDesc('decided_at')->orderByDesc('created_at')->first();
        $order = DB::table('pur_v2_purchase_orders')->where('request_id',$id)->first();
        $ap = $order ? DB::table('pur_v2_ap_liabilities')->where('purchase_order_id',$order->id)->first() : null;
        $attachments = DB::table('pur_v2_request_attachments')->where('request_id',$id)
            ->get(['id','original_name','document_type','mime_type']);
        $snapshot = $review ? json_decode((string) ($review->funding_account_snapshot ?? '{}'),true) : null;
        return [
            ...$this->summary($doc),
            'pending_task' => $pending && ($rework || $proof['ready']) ? ['id'=>(string)$pending->id, 'round_no'=>(int)$pending->round_no] : null,
            'handoff' => $proof,
            'request_note' => (string) (($doc->context_snapshot ?? [])['request_note'] ?? ''),
            'items' => $doc->items->map(fn ($line) => [
                'line_no'=>(int)$line->line_no, 'item_name'=>(string)$line->item_name,
                'qty'=>(string)$line->qty,'uom'=>(string)$line->uom,
                'estimated_unit_price'=>$line->estimated_unit_price === null ? null : (string)$line->estimated_unit_price,
                'estimated_total'=>$line->estimated_total === null ? null : (string)$line->estimated_total,
            ])->all(),
            'documents' => $attachments->map(fn ($a) => ['id'=>(string)$a->id,'name'=>(string)$a->original_name,
                'type'=>(string)$a->document_type])->all(),
            'review' => $review ? [
                'id'=>(string)$review->id, 'reviewer_user_id'=>(string)$review->reviewer_user_id,
                'needed_on'=>(string)$review->needed_on,
                'estimated_payment_on'=>(string)$review->estimated_payment_on,
                'funding_treasury_account_id'=>(string)$review->funding_treasury_account_id,
                'account' => is_array($snapshot) ? [
                    'code'=>(string)($snapshot['code'] ?? ''),
                    'name'=>(string)($snapshot['name'] ?? ''),
                    'bank_name'=>(string)($snapshot['bank_name'] ?? ''),
                    'finance_coa_code'=>(string)($snapshot['finance_coa_code'] ?? ''),
                ] : null,
                'note'=>(string)($review->reviewer_note ?? ''),
            ] : null,
            'po' => $order ? ['number'=>(string)$order->order_number, 'estimated_total'=>(string)$order->estimated_total,
                'issued_at'=>(string)$order->issued_at, 'status'=>(string)$order->status] : null,
            'liability' => $ap ? ['number'=>(string)$ap->liability_number,
                'provisional_amount'=>(string)$ap->provisional_amount, 'status'=>(string)$ap->status,
                'gl_posting_status'=>(string)$ap->gl_posting_status] : null,
            'timeline' => $doc->events->map(fn ($e) => [
                'action'=>(string)$e->action_code, 'status'=>(string)$e->to_status,
                'from_status'=>(string)$e->from_status, 'actor'=>(array)($e->actor_snapshot ?? []),
                'reason'=>(string)($e->reason ?? ''), 'at'=>$e->occurred_at?->toIso8601String(),
            ])->all(),
        ];
    }

    public function decide(User $actor, string $id, array $input): array
    {
        $this->enabled();
        $decision = strtoupper(trim((string)($input['decision'] ?? '')));
        if (!in_array($decision, ['APPROVE','REJECT'], true)) throw new DomainException('Keputusan tidak valid.');
        $reason = trim((string)($input['reason'] ?? ''));
        if (mb_strlen($reason) > 2000 || ($decision === 'REJECT' && mb_strlen($reason) < 5)) {
            throw new DomainException('Alasan penolakan wajib minimal 5 karakter, maksimal 2000.');
        }
        $version = (int)($input['expected_version'] ?? -1);
        $key = (string)($input['idempotency_key'] ?? '');
        FundRequestV2FinanceReviewerService::assertRequestInput($id, $version, $key);
        $action = $decision === 'APPROVE' ? 'APPROVER_APPROVE' : 'APPROVER_REJECT';
        $fingerprint = self::fingerprint([$id, $action, (string)$actor->getKey(), $reason]);
        return DB::transaction(function () use ($actor,$id,$decision,$reason,$version,$key,$action,$fingerprint): array {
            $doc = FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->access->assertCanView($doc, $actor);
            $this->access->authorize($doc, $action, (string)$actor->getKey());
            $old = FundRequestV2Event::query()->where('request_id',$id)->where('idempotency_key',$key)->first();
            if ($old) {
                if (!hash_equals((string)$old->operation_fingerprint,$fingerprint)
                    || (string)$old->actor_user_id !== (string)$actor->getKey()) {
                    throw new DomainException('Idempotency key telah dipakai untuk payload lain.');
                }
                return ['replayed'=>true,'event_id'=>(string)$old->getKey(), 'request'=>$this->summary($doc)];
            }
            if ((int)$doc->lock_version !== $version) throw new DomainException('Versi request berubah. Muat ulang.');
            if ((string)$doc->mode !== 'PENGAJUAN' || (string)$doc->status !== 'FINANCE_APPROVAL') {
                throw new DomainException('Pengajuan tidak berada pada tahap Finance Approver.');
            }
            // Fail closed before PO/AP creation; under locked transaction.
            app(FundRequestV2V7I07FinanceProofService::class)->assertReady($doc,'FINANCE_APPROVAL',(string)$actor->getKey(),true);
            $tasks = FundRequestV2ApprovalTask::query()->where('request_id',$id)
                ->where('step_code','FINANCE_APPROVAL')->where('status','PENDING')->lockForUpdate()->get();
            if ($tasks->count() !== 1) throw new DomainException('Task approval sudah diproses atau ambigu.');
            $task = $tasks->first();
            if (!\App\Domain\PurchasingV2\FundRequestV2I20FinanceApproverContract::pendingTask((string)$task->assigned_role, (string)$task->assigned_access_level) // ERP-PD-FIX-V1-I20
                || ($task->assigned_user_id && (string)$task->assigned_user_id !== (string)$actor->getKey())) {
                throw new AuthorizationException('Task Finance Approver tidak sesuai.');
            }
            $reviewId = (string)(($task->metadata ?? [])['review_id'] ?? '');
            $review = DB::table('pur_v2_finance_reviews')->where('id',$reviewId)->where('request_id',$id)
                ->where('decision','APPROVE')->first();
            if (!$review) throw new DomainException('Hasil review Finance tidak ditemukan.');
            $account = OrderContract::assertReviewerSnapshot($review,$task,$id,(string)$doc->company_code);
            if ((string)$review->reviewer_user_id === (string)$actor->getKey()) {
                throw new AuthorizationException('Reviewer tidak boleh menjadi Approver untuk pengajuan yang sama.');
            }
            // Ensure source BANK is still valid at the time of approval, even if it was active at review time.
            if ($decision === 'APPROVE') {
                $this->verifyFundingAccount($doc,(string)$review->funding_treasury_account_id);
            }
            $orderData = $decision === 'APPROVE' ? OrderContract::snapshot($doc->items()->orderBy('line_no')->get()) : null;
            $poId = $decision === 'APPROVE' ? (string)Str::ulid() : null;
            $task->forceFill([
                'status'=>$decision === 'APPROVE' ? 'APPROVED' : 'REJECTED',
                'decision'=>$decision, 'decision_reason'=>$reason !== '' ? $reason : null,
                'decided_by_user_id'=>(string)$actor->getKey(), 'actor_snapshot'=>$this->actorSnapshot($actor),
                'decided_at'=>now(),
            ])->save();
            $next = Machine::next((string)$doc->status,$action,(string)$doc->category_code,(string)$doc->mode);
            $event = $this->transition($doc,$actor,$action,$next,$key,$fingerprint,$reason,
                ['finance_review_id'=>$reviewId,'approval_task_id'=>(string)$task->getKey(),'po_id'=>$poId]);
            if ($decision === 'APPROVE') {
                $poNumber = app(ErpFixPrI04DocumentNumberService::class)
                    ->next('PO', 'PENGAJUAN', (string)$doc->category_code, (string)$doc->source_chamber);
                $liabilityId = (string)Str::ulid();
                DB::table('pur_v2_purchase_orders')->insert([
                    'id'=>$poId,'request_id'=>$id,'order_number'=>$poNumber,
                    'company_code'=>(string)$doc->company_code,'source_chamber'=>(string)$doc->source_chamber,
                    'category_code'=>(string)$doc->category_code,'currency'=>'IDR',
                    'estimated_total'=>$orderData['total'],
                    'item_snapshot'=>json_encode($orderData['lines'],JSON_THROW_ON_ERROR),
                    'review_snapshot'=>json_encode([
                        'review_id'=>$reviewId,'needed_on'=>(string)$review->needed_on,
                        'estimated_payment_on'=>(string)$review->estimated_payment_on,
                        'funding_account'=>$account,'reviewer_user_id'=>(string)$review->reviewer_user_id,
                        'request_number'=>(string)$doc->request_number,
                        'requester_name'=>(string)$doc->requester_name_snapshot,
                        'requester_nisj'=>(string)$doc->requester_nisj_snapshot,
                        'scope_type'=>(string)$doc->scope_type, 'outlet_id'=>$doc->outlet_id,
                    ],JSON_THROW_ON_ERROR),
                    'finance_review_id'=>$reviewId,'approver_user_id'=>(string)$actor->getKey(),
                    'approval_task_id'=>(string)$task->getKey(), 'issue_event_id'=>(string)$event->getKey(),
                    'status'=>'ISSUED','issued_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
                ]);
                DB::table('pur_v2_ap_liabilities')->insert([
                    'id'=>$liabilityId,'request_id'=>$id,'purchase_order_id'=>$poId,
                    'liability_number'=>'AP-V2-' . strtoupper(substr($liabilityId,-12)),
                    'source_key'=>'PUR_V2:PO:'.$poId,'company_code'=>(string)$doc->company_code,
                    'currency'=>'IDR','provisional_amount'=>$orderData['total'],'settled_amount'=>'0.00',
                    'status'=>'PROVISIONAL_UNPAID','gl_posting_status'=>'NOT_POSTED',
                    'gl_posting_source_key'=>'PUR_V2:GL:AP:'.$poId,
                    'recognized_by_event_id'=>(string)$event->getKey(), 'recognized_at'=>now(),
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
                // ERP_RA_V1_I20B: stage PO accrual only after the source approval commits.
                // A missing mapping must not roll back the authorized PO/AP event.
                DB::afterCommit(static function () use ($doc, $id, $actor): void {
                    app(\App\Services\ErpRaV1\ErpRaV1I20bPoAccrualDraftService::class)
                        ->afterIssue((string) $doc->company_code, $id, (string) $actor->getKey());
                });
            } else {
                $round = (int)FundRequestV2ApprovalTask::query()->where('request_id',$id)
                    ->where('step_code','FINANCE_REWORK')->max('round_no') + 1;
                $nextTask = new FundRequestV2ApprovalTask();
                $nextTask->forceFill([
                    'request_id'=>$id,'step_code'=>'FINANCE_REWORK','round_no'=>$round,
                    'status'=>'PENDING','assigned_role'=>'FINANCE','assigned_access_level'=>'REVIEWER',
                    'metadata'=>['rejected_event_id'=>(string)$event->getKey(),
                        'approval_task_id'=>(string)$task->getKey(),'company_code'=>(string)$doc->company_code,
                        'source_chamber'=>(string)$doc->source_chamber],
                ])->save();
            }
            return [
                'replayed'=>false,'event_id'=>(string)$event->getKey(), 'request'=>$this->summary($doc),
                'po_number'=>$poNumber ?? null,
                'ap_status'=>$decision === 'APPROVE' ? 'PROVISIONAL_UNPAID' : null,
                'gl_posting_status'=>$decision === 'APPROVE' ? 'NOT_POSTED' : null,
            ];
        },3);
    }

    /** After approver rejection, the reviewer acknowledges reason and re-opens review, not the requester. */
    public function reviewerRework(User $actor,string $id,int $version,string $key,string $note = ''): array
    {
        $this->enabled(true);
        FundRequestV2FinanceReviewerService::assertRequestInput($id,$version,$key);
        $note = trim($note);
        if (mb_strlen($note) > 2000) throw new DomainException('Catatan terlalu panjang.');
        $fp = self::fingerprint([$id,'REVIEWER_REWORK',(string)$actor->getKey(),$note]);
        return DB::transaction(function () use ($actor,$id,$version,$key,$note,$fp):array {
            $doc = FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->access->assertCanView($doc,$actor);
            $this->access->authorize($doc,'REVIEWER_REWORK',(string)$actor->getKey());
            $old = FundRequestV2Event::query()->where('request_id',$id)->where('idempotency_key',$key)->first();
            if ($old) {
                if (!hash_equals((string)$old->operation_fingerprint,$fp)
                    || (string)$old->actor_user_id !== (string)$actor->getKey()) {
                    throw new DomainException('Idempotency key telah digunakan untuk permintaan berbeda.');
                }
                return ['replayed'=>true,'event_id'=>(string)$old->getKey(),'request'=>$this->summary($doc)];
            }
            if ((int)$doc->lock_version !== $version || $doc->status !== 'REJECTED_BY_APPROVER') {
                throw new DomainException('Request sudah berubah atau bukan penolakan Approver.');
            }
            $tasks = FundRequestV2ApprovalTask::query()->where('request_id',$id)
                ->where('step_code','FINANCE_REWORK')->where('status','PENDING')->lockForUpdate()->get();
            if ($tasks->count() !== 1) throw new DomainException('Tugas perbaikan reviewer tidak tersedia atau ambigu.');
            $task = $tasks->first();
            if ($task->assigned_role !== 'FINANCE' || $task->assigned_access_level !== 'REVIEWER'
                || ($task->assigned_user_id && (string)$task->assigned_user_id !== (string)$actor->getKey())) {
                throw new AuthorizationException('Penugasan Finance Reviewer tidak sesuai.');
            }
            $task->forceFill(['status'=>'APPROVED','decision'=>'ACK_REWORK', 'decision_reason'=>$note ?: null,
                'decided_by_user_id'=>(string)$actor->getKey(), 'actor_snapshot'=>$this->actorSnapshot($actor),
                'decided_at'=>now()])->save();
            $next=Machine::next((string)$doc->status,'REVIEWER_REWORK',(string)$doc->category_code,(string)$doc->mode);
            $event=$this->transition($doc,$actor,'REVIEWER_REWORK',$next,$key,$fp,$note,
                ['rework_task_id'=>(string)$task->getKey()]);
            $round=(int)FundRequestV2ApprovalTask::query()->where('request_id',$id)
                ->where('step_code','FINANCE_REVIEW')->max('round_no') + 1;
            $newTask=new FundRequestV2ApprovalTask();
            $newTask->forceFill(['request_id'=>$id,'step_code'=>'FINANCE_REVIEW','round_no'=>$round,
                'status'=>'PENDING','assigned_role'=>'FINANCE','assigned_access_level'=>'REVIEWER',
                'metadata'=>['rework_event_id'=>(string)$event->getKey(),
                    'company_code'=>(string)$doc->company_code,'source_chamber'=>(string)$doc->source_chamber]])->save();
            return ['replayed'=>false,'event_id'=>(string)$event->getKey(),'request'=>$this->summary($doc)];
        },3);
    }

    public function sourcePr(User $actor,string $requestId): FundRequestV2
    {
        $this->show($actor,$requestId);
        $doc=FundRequestV2::query()->whereKey($requestId)->firstOrFail();
        $doc->load(['items'=>fn ($q)=>$q->orderBy('line_no')]);
        return $doc;
    }

    public function privateAttachment(User $actor,string $requestId,string $attachmentId): object
    {
        $this->show($actor,$requestId);
        $file=DB::table('pur_v2_request_attachments')
            ->where('request_id',$requestId)->where('id',$attachmentId)
            ->first(['storage_path','original_name','mime_type']);
        if (!$file || !\Illuminate\Support\Facades\Storage::disk('local')->exists($file->storage_path)) {
            throw new DomainException('Lampiran tidak ditemukan.');
        }
        return $file;
    }

    public function purchaseOrder(User $actor,string $requestId): object
    {
        $doc=FundRequestV2::query()->whereKey($requestId)->firstOrFail();
        $this->access->assertCanView($doc,$actor);
        if ((string)$doc->requester_user_id !== (string)$actor->getKey()) {
            // Only actual Finance Approver or Reviewer with matrix permission can download after issuance.
            $action = $this->mayAct($actor,$doc,'APPROVER_APPROVE') ? 'APPROVER_APPROVE' : 'REVIEWER_APPROVE';
            $this->access->authorize($doc,$action,(string)$actor->getKey());
        }
        $order=DB::table('pur_v2_purchase_orders')->where('request_id',$requestId)->first();
        if (!$order) throw new DomainException('Dokumen PO belum diterbitkan.');
        // ERP_RA_V1_I19A read-only snapshots of final four signers.
        $order->i19_signers = app(\App\Support\PurchasingV2\FundRequestV2PoSigners::class)->forOrder($order);
        return $order;
    }

    private function enabled(bool $rework=false): void
    {
        $flag = $rework ? 'reviewer_rework_enabled' : 'finance_approver_enabled';
        if (config('purchasing_v2_i08.'.$flag) !== true) {
            throw new AuthorizationException('Persetujuan Purchase Order sedang dinonaktifkan.');
        }
    }

    private function verifyFundingAccount(FundRequestV2 $doc,string $accountId): void
    {
        if (!Schema::hasTable('finance_treasury_accounts') || !Schema::hasTable('finance_chart_of_accounts')) {
            throw new DomainException('Master rekening Finance tidak tersedia.');
        }
        $exists=DB::table('finance_treasury_accounts as a')
            ->join('finance_chart_of_accounts as c','a.finance_coa_id','=','c.id')
            ->where('a.id',$accountId)->where('a.company_code',(string)$doc->company_code)
            ->where('a.is_active',true)->where('a.account_type','BANK')
            ->where('c.is_active',true)->where('c.is_postable',true)->where('c.is_header',false)->exists();
        if (!$exists) throw new DomainException('Rekening sumber dana sudah tidak aktif atau berbeda PT. Tolak ke reviewer untuk koreksi.');
    }

    private function mayAct(User $actor,FundRequestV2 $doc,string $action): bool
    {
        try {$this->access->assertCanView($doc,$actor);$this->access->authorize($doc,$action,(string)$actor->getKey()); return true;}
        catch (AuthorizationException|DomainException) {return false;}
    }
    private function actorSnapshot(User $actor):array
    {
        return ['user_id'=>(string)$actor->getKey(),'name'=>(string)($actor->name ?? ''),
            'nisj'=>(string)($actor->nisj ?? '')];
    }
    private function summary(FundRequestV2 $doc):array
    {
        return ['id'=>(string)$doc->getKey(),'request_number'=>(string)$doc->request_number,
            'requester'=>['name'=>(string)$doc->requester_name_snapshot,'nisj'=>(string)$doc->requester_nisj_snapshot],
            'source_chamber'=>(string)$doc->source_chamber,'company_code'=>(string)$doc->company_code,
            'category_code'=>(string)$doc->category_code,'scope_type'=>(string)$doc->scope_type,
            'outlet_id'=>$doc->outlet_id,'status'=>(string)$doc->status,
            'lock_version'=>(int)$doc->lock_version];
    }
    private static function fingerprint(array $data):string
    {
        return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
    }
    private function transition(FundRequestV2 $doc,User $actor,string $action,string $next,
        string $key,string $fingerprint,string $reason,array $metadata):FundRequestV2Event
    {
        $previous=(string)$doc->status;
        $sequence=(int)$doc->lock_version + 1;
        $doc->forceFill(['status'=>$next,'lock_version'=>$sequence,'status_changed_at'=>now()])->save();
        $event=new FundRequestV2Event();
        $event->forceFill(['request_id'=>$doc->getKey(),'sequence_no'=>$sequence,
            'action_code'=>$action,'from_status'=>$previous,'to_status'=>$next,
            'actor_user_id'=>(string)$actor->getKey(),'actor_snapshot'=>$this->actorSnapshot($actor),
            'reason'=>$reason !== '' ? $reason : null,'idempotency_key'=>$key,
            'operation_fingerprint'=>$fingerprint,'metadata'=>$metadata,'occurred_at'=>now()])->save();
        return $event;
    }
}
