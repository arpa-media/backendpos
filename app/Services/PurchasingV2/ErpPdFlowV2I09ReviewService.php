<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\ErpPdFlowV2I09ReviewContract as Contract;
use App\Models\PurchasingV2\{FundRequestV2,FundRequestV2Event};
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\{DB,Schema};
use Illuminate\Support\Str;

/** I09 reviewer proposal: append-only audit, never rewrites I10 or creates GP/GL. */
final class ErpPdFlowV2I09ReviewService
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $matrix) {}

    public function show(User $actor,string $id): array
    {
        $this->schema();
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->canRead($doc,$actor);
        $real=DB::table('pur_v2_realizations')->where('request_id',$id)->first();
        if (!$real || (string)$real->company_code!==(string)$doc->company_code) {
            throw new DomainException('Realisasi I10 belum tersedia untuk review.');
        }
        $latest=$this->latest($id);
        $items=$doc->items()->orderBy('line_no')->get(['id','line_no','item_name','qty','uom']);
        $actual=DB::table('pur_v2_realization_lines')->where('realization_id',$real->id)
            ->get(['request_item_id','actual_qty','actual_amount','note'])->keyBy('request_item_id');
        $canEdit=false;
        if ((string)$doc->status==='REALIZATION_SUBMITTED'
            && !DB::table('pur_v2_tax_reviews')->where('request_id',$id)
                ->whereNotIn('status',['REJECTED'])->exists()) {
            $canEdit=$this->can($doc,$actor,'REQUEST_TAX_DOCUMENTS');
        }
        $saved=$latest?json_decode((string)$latest->lines_snapshot,true):null;
        $byId=[];
        foreach (is_array($saved)?$saved:[] as $row) $byId[(string)$row['request_item_id']]=$row;
        return ['request_id'=>$id,'request_number'=>(string)$doc->request_number,
            'company_code'=>(string)$doc->company_code,'source_chamber'=>(string)$doc->source_chamber,
            'status'=>(string)$doc->status,'lock_version'=>(int)$doc->lock_version,
            'can_edit'=>$canEdit,'requester_actual_total'=>(string)$real->actual_total,
            'latest'=>$latest?$this->summary($latest):null,
            'lines'=>$items->map(function($item) use ($byId,$actual) {
                $id=(string)$item->id;
                $old=$actual->get($id);
                $stored=$byId[$id]??null;
                return ['request_item_id'=>$id,'line_no'=>(int)$item->line_no,
                    'item_name'=>(string)$item->item_name,'uom'=>(string)$item->uom,
                    'requested_qty'=>(string)$item->qty,
                    'requester_qty'=>(string)($old->actual_qty??'0'),
                    'requester_amount'=>(string)($old->actual_amount??'0.00'),
                    'actual_qty'=>(string)($stored['actual_qty']??$old->actual_qty??'0'),
                    'adjusted_amount'=>(string)($stored['adjusted_amount']??$old->actual_amount??'0.00'),
                    'note'=>(string)($stored['note']??''),
                ];
            })->all()];
    }

    public function save(User $actor,string $id,array $input): array
    {
        $this->schema();
        $version=(int)($input['expected_version']??-1);
        $key=(string)($input['idempotency_key']??'');
        FundRequestV2FinanceReviewerService::assertRequestInput($id,$version,$key);
        return DB::transaction(function() use($actor,$id,$input,$version,$key) {
            $doc=FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->matrix->assertCanView($doc,$actor);
            $this->matrix->authorize($doc,'REQUEST_TAX_DOCUMENTS',(string)$actor->getKey());
            if ((string)$doc->status!=='REALIZATION_SUBMITTED'
                || (string)$doc->mode!=='PENGAJUAN'
                || !in_array((string)$doc->category_code,['PURCHASE','TRANSPORT_ACCOMMODATION','RESEARCH_TRAINING'],true)) {
                throw new DomainException('I09 hanya untuk realisasi non-GA yang menunggu Finance Reviewer.');
            }
            $real=DB::table('pur_v2_realizations')->where('request_id',$id)->first();
            if (!$real || (string)$real->company_code!==(string)$doc->company_code) {
                throw new DomainException('Realisasi I10 belum valid.');
            }
            $originalLines=DB::table('pur_v2_realization_lines')->where('realization_id',$real->id)->get();
            $normalized=Contract::normalize($input,$doc->items()->orderBy('line_no')->get(),
                (string)$real->actual_total,$originalLines);
            $fingerprint=hash('sha256',json_encode([$id,(string)$actor->getKey(),$normalized],
                JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
            $old=FundRequestV2Event::query()->where('request_id',$id)->where('idempotency_key',$key)->first();
            if ($old) {
                if ((string)$old->action_code!=='I09_REVIEW_ADJUSTMENT'
                    || (string)$old->actor_user_id!==(string)$actor->getKey()
                    || !hash_equals((string)$old->operation_fingerprint,$fingerprint)) {
                    throw new DomainException('Idempotency key dipakai untuk aksi atau payload berbeda.');
                }
                $snapshot=DB::table('pur_v2_i09_reviewer_snapshots')->where('review_event_id',$old->getKey())->first();
                if (!$snapshot) throw new DomainException('Revisi I09 tidak konsisten.');
                return ['replayed'=>true,'lock_version'=>(int)$doc->lock_version,'review'=>$this->summary($snapshot)];
            }
            if ((int)$doc->lock_version!==$version) throw new DomainException('Versi berubah, muat ulang sebelum menyimpan I09.');
            if (DB::table('pur_v2_tax_reviews')->where('request_id',$id)
                ->whereNotIn('status',['REJECTED'])->exists()) {
                throw new DomainException('Review pajak I13 sudah berjalan; snapshot I09 tidak dapat diubah.');
            }
            $last=$this->latest($id);
            $revision=$last?(int)$last->revision+1:1;
            if ($revision>100) throw new DomainException('Batas revisi I09 tercapai (100).');
            $sequence=(int)$doc->lock_version+1;
            $event=new FundRequestV2Event();
            $event->forceFill([
                'request_id'=>$id,'sequence_no'=>$sequence,'action_code'=>'I09_REVIEW_ADJUSTMENT',
                'from_status'=>(string)$doc->status,'to_status'=>(string)$doc->status,
                'actor_user_id'=>(string)$actor->getKey(),
                'actor_snapshot'=>['user_id'=>(string)$actor->getKey(),
                    'name'=>(string)($actor->name??''),'nisj'=>(string)($actor->nisj??'')],
                'reason'=>$normalized['reviewer_note']?:null,
                'idempotency_key'=>$key,'operation_fingerprint'=>$fingerprint,
                'metadata'=>['revision'=>$revision,'result'=>$normalized['status'],
                    'requester_actual_total'=>$normalized['requester_actual_total'],
                    'reviewed_actual_total'=>$normalized['reviewed_actual_total'],
                    'required_documents'=>$normalized['required_documents']],
                'occurred_at'=>now(),
            ])->save();
            $snapshotId=(string)Str::ulid();
            DB::table('pur_v2_i09_reviewer_snapshots')->insert([
                'id'=>$snapshotId,'request_id'=>$id,'realization_id'=>(string)$real->id,
                'company_code'=>(string)$doc->company_code,'revision'=>$revision,
                'status'=>$normalized['status'],
                'requester_actual_total'=>$normalized['requester_actual_total'],
                'reviewed_actual_total'=>$normalized['reviewed_actual_total'],
                'discount_amount'=>$normalized['discount_amount'],
                'deduction_amount'=>$normalized['deduction_amount'],
                'dpp'=>$normalized['dpp'],'ppn_rate_bps'=>$normalized['ppn_rate_bps'],
                'pph_rate_bps'=>$normalized['pph_rate_bps'],
                'ppn_amount'=>$normalized['ppn_amount'],'pph_amount'=>$normalized['pph_amount'],
                'net_after_withholding'=>$normalized['net_after_withholding'],
                'lines_snapshot'=>json_encode($normalized['lines'],JSON_THROW_ON_ERROR),
                'required_document_types'=>json_encode($normalized['required_documents'],JSON_THROW_ON_ERROR),
                'reviewer_note'=>$normalized['reviewer_note']?:null,
                'reviewer_user_id'=>(string)$actor->getKey(),
                'review_event_id'=>(string)$event->getKey(),
                'idempotency_key'=>$key,'operation_fingerprint'=>$fingerprint,
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            $doc->forceFill(['lock_version'=>$sequence])->save();
            return ['replayed'=>false,'lock_version'=>$sequence,
                'review'=>$this->summary(DB::table('pur_v2_i09_reviewer_snapshots')->where('id',$snapshotId)->first())];
        },3);
    }

    private function schema():void
    {
        if (!Schema::hasTable('pur_v2_i09_reviewer_snapshots')) {
            throw new DomainException('Migration I09 belum dijalankan; reviewer belum dapat menyimpan koreksi.');
        }
    }
    private function latest(string $id):?object
    {
        return DB::table('pur_v2_i09_reviewer_snapshots')->where('request_id',$id)
            ->orderByDesc('revision')->first();
    }
    private function canRead(FundRequestV2 $doc,User $actor):void
    {
        $this->matrix->assertCanView($doc,$actor);
        if ($this->can($doc,$actor,'REQUEST_TAX_DOCUMENTS')
            ||$this->can($doc,$actor,'FINAL_APPROVER_APPROVE')) return;
        if ((string)$doc->requester_user_id===(string)$actor->getKey()
            && $this->can($doc,$actor,'DOCUMENTS_SUPPLIED')) return;
        throw new AuthorizationException('Akses snapshot I09 hanya untuk requester dan Finance terotorisasi.');
    }
    private function can(FundRequestV2 $doc,User $actor,string $action):bool
    {
        try {$this->matrix->authorize($doc,$action,(string)$actor->getKey());return true;}
        catch (AuthorizationException|DomainException) {return false;}
    }
    private function summary(object $row):array
    {
        return ['id'=>(string)$row->id,'revision'=>(int)$row->revision,'status'=>(string)$row->status,
            'requester_actual_total'=>(string)$row->requester_actual_total,
            'reviewed_actual_total'=>(string)$row->reviewed_actual_total,
            'discount_amount'=>(string)$row->discount_amount,
            'deduction_amount'=>(string)$row->deduction_amount,
            'dpp'=>(string)$row->dpp,'ppn_rate_bps'=>(int)$row->ppn_rate_bps,
            'pph_rate_bps'=>(int)$row->pph_rate_bps,
            'ppn_amount'=>(string)$row->ppn_amount,
            'pph_amount'=>(string)$row->pph_amount,
            'net_after_withholding'=>(string)$row->net_after_withholding,
            'required_documents'=>json_decode((string)$row->required_document_types,true)?:[],
            'reviewer_note'=>(string)($row->reviewer_note??''),
            'reviewed_at'=>(string)$row->created_at];
    }
}
