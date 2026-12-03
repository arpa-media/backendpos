<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2RealizationContract as Contract;
use App\Domain\PurchasingV2\FundRequestV2ReleaseContract as ReleaseContract;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\PurchasingV2\FundRequestV2Event;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Requester/assigned GA realization evidence; no Finance GL/stock/settlement side effects. */
final class FundRequestV2RealizationService
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $matrix) {}

    public function show(User $actor,string $id): array
    {
        $this->enabled();
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->assertCanRead($doc,$actor);
        $release=DB::table('pur_v2_disbursements')->where('request_id',$id)->first();
        $ready=$release && (string)$release->status==='RELEASED';
        if (!$ready || !in_array((string)$doc->status,['FUNDS_RELEASED','REALIZATION_SUBMITTED','SHORTFALL_APPROVAL',
            'SHORTFALL_RELEASED','SURPLUS_RETURN_PENDING','SURPLUS_RETURN_VERIFICATION','FINAL_REVIEW',
            'FINAL_APPROVAL','GR_COMPLETED','SETTLED','TAX_DOCUMENTS_REQUIRED','REALIZATION_CORRECTION_REQUIRED'],true)) {
            throw new DomainException('Realisasi belum tersedia: dana PO belum release atau status tidak sesuai.');
        }
        $ga=in_array((string)$doc->category_code,['ASSET','SERVICE'],true);
        $items=$doc->items()->orderBy('line_no')->get(['id','line_no','item_name','qty','uom','estimated_total']);
        $real=DB::table('pur_v2_realizations')->where('request_id',$id)->first();
        $lines=$real ? DB::table('pur_v2_realization_lines')->where('realization_id',$real->id)
            ->orderBy('line_no')->get() : collect();
        $docs=$real ? DB::table('pur_v2_realization_documents')->where('realization_id',$real->id)
            ->get(['id','document_type','original_name','mime_type','size_bytes']) : collect();
        $timeline=FundRequestV2Event::query()->where('request_id',$id)->orderBy('sequence_no')
            ->get(['action_code','from_status','to_status','actor_snapshot','reason','occurred_at']);
        return [
            'id'=>(string)$doc->getKey(),'request_number'=>(string)$doc->request_number,
            'requester'=>['name'=>(string)$doc->requester_name_snapshot,
                'nisj'=>(string)$doc->requester_nisj_snapshot],
            'company_code'=>(string)$doc->company_code,'source_chamber'=>(string)$doc->source_chamber,
            'category_code'=>(string)$doc->category_code,'status'=>(string)$doc->status,
            'lock_version'=>(int)$doc->lock_version,
            'release'=>['amount'=>(string)$release->amount,'transferred_on'=>(string)$release->transferred_on,
                'bank_transfer_reference'=>(string)$release->bank_transfer_reference],
            'can_submit'=>(string)$doc->status==='FUNDS_RELEASED' && !$real && $this->canSubmit($doc,$actor),
            'realization_actor'=>$ga?'GENERAL_AFFAIR':'REQUESTER',
            'is_original_requester'=>(string)$doc->requester_user_id===(string)$actor->getKey(),
            'items'=>$items->map(fn($i)=>['id'=>(string)$i->id,'line_no'=>(int)$i->line_no,
                'item_name'=>(string)$i->item_name,'qty'=>(string)$i->qty,'uom'=>(string)$i->uom,
                'estimated_total'=>$i->estimated_total===null?null:(string)$i->estimated_total])->all(),
            'realization'=>$real ? [
                'id'=>(string)$real->id,'status'=>(string)$real->status,
                'classification'=>(string)$real->classification,'difference_amount'=>(string)$real->difference_amount,
                'released_amount'=>(string)$real->released_amount,'actual_total'=>(string)$real->actual_total,
                'requester_note'=>(string)($real->requester_note??''),
                'submitted_at'=>(string)$real->submitted_at,
                'lines'=>$lines->map(fn($line)=>['request_item_id'=>(string)$line->request_item_id,
                    'actual_qty'=>(string)$line->actual_qty,'actual_amount'=>(string)$line->actual_amount,
                    'note'=>(string)($line->note??'')])->all(),
                'documents'=>$docs->map(fn($d)=>['id'=>(string)$d->id,
                    'document_type'=>(string)$d->document_type,'original_name'=>(string)$d->original_name,
                    'mime_type'=>(string)$d->mime_type,'size_bytes'=>(int)$d->size_bytes])->all(),
            ] : null,
            'timeline'=>$timeline->map(fn($e)=>['action'=>(string)$e->action_code,
                'from_status'=>(string)$e->from_status,'status'=>(string)$e->to_status,
                'actor'=>(array)($e->actor_snapshot??[]),'reason'=>(string)($e->reason??''),
                'at'=>$e->occurred_at?->toIso8601String()])->all(),
        ];
    }

    /** @param array<string,mixed> $input @param array<string,UploadedFile> $attachments */
    public function submit(User $actor,string $id,array $input,array $attachments): array
    {
        $this->enabled();
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->assertSubmitter($doc,$actor);
        if ((string)$doc->mode!=='PENGAJUAN') throw new DomainException('Dokumen Reimburse tidak dapat direalisasikan melalui formulir ini.');
        $version=(int)($input['expected_version']??-1);
        $key=(string)($input['idempotency_key']??'');
        FundRequestV2FinanceReviewerService::assertRequestInput($id,$version,$key);
        $note=trim((string)($input['requester_note']??''));
        if (strlen($note)>2000) throw new DomainException('Catatan realisasi maksimal 2000 karakter.');
        $incoming=$input['lines']??[];
        if (!is_array($incoming)) throw new DomainException('Baris realisasi tidak valid.');
        $normalized=Contract::lines($incoming,$doc->items()->orderBy('line_no')->get());
        $release=DB::table('pur_v2_disbursements')->where('request_id',$id)->first();
        if (!$release || (string)$release->status!=='RELEASED'
            || (string)$release->company_code!==(string)$doc->company_code) {
            throw new DomainException('Bukti release awal belum valid.');
        }
        $delta=Contract::difference((string)$release->amount,$normalized['actual_total']);
        Contract::assertConfirmation($delta,(string)($input['classification']??''),
            (string)($input['difference_amount']??''));
        if ($delta['classification']==='KURANG' && strlen($note)<10) {
            throw new DomainException('Untuk kekurangan dana, tuliskan bank, nomor rekening dan nama penerima di catatan.');
        }
        $meta=[];
        foreach (['INVOICE'=>'invoice','SUPPORT'=>'support'] as $type=>$field) {
            $f=$attachments[$field]??null;
            if (!$f instanceof UploadedFile) throw new DomainException('Invoice dan dokumen pendukung wajib dilampirkan.');
            $meta[$type]=$this->validateFile($f);
        }
        if (hash_equals($meta['INVOICE']['sha'],$meta['SUPPORT']['sha'])) {
            throw new DomainException('Invoice dan bukti pendukung harus berupa dua berkas berbeda.');
        }
        $fingerprint=ReleaseContract::fingerprint([$id,'REALIZATION_SUBMIT',(string)$actor->getKey(),
            $normalized,$delta,$note,$meta['INVOICE']['sha'],$meta['SUPPORT']['sha']]);
        $saved=[];$committed=false;
        try {
            foreach (['INVOICE'=>'invoice','SUPPORT'=>'support'] as $type=>$field) {
                $filename=(string)Str::ulid().'.'.$meta[$type]['ext'];
                $path=Storage::disk('local')->putFileAs('purchasing-v2/realization/'.$id,$attachments[$field],$filename);
                if (!$path) throw new DomainException('Bukti realisasi gagal disimpan.');
                $saved[$type]=$path;
            }
            $result=DB::transaction(function () use ($actor,$id,$version,$key,$normalized,$delta,$note,
                $meta,$saved,$fingerprint): array {
                $doc=FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $this->assertSubmitter($doc,$actor);
                $old=FundRequestV2Event::query()->where('request_id',$id)->where('idempotency_key',$key)->first();
                if ($old) {
                    if ((string)$old->action_code!=='REALIZATION_SUBMIT'
                        || !hash_equals((string)$old->operation_fingerprint,$fingerprint)
                        || (string)$old->actor_user_id!==(string)$actor->getKey()) {
                        throw new DomainException('Idempotency key telah dipakai untuk data berbeda.');
                    }
                    $real=DB::table('pur_v2_realizations')->where('submit_event_id',$old->getKey())->first();
                    if (!$real) throw new DomainException('Realisasi lama tidak konsisten.');
                    return ['replayed'=>true,'event_id'=>(string)$old->getKey(),
                        'realization_id'=>(string)$real->id,'status'=>(string)$doc->status,
                        'classification'=>(string)$real->classification,'difference_amount'=>(string)$real->difference_amount,
                        'actual_total'=>(string)$real->actual_total];
                }
                if ((int)$doc->lock_version!==$version || (string)$doc->status!=='FUNDS_RELEASED') {
                    throw new DomainException('Versi/status realisasi berubah. Muat ulang halaman.');
                }
                if ((string)$doc->mode!=='PENGAJUAN') throw new DomainException('Kategori ini tidak menggunakan formulir realisasi dana.');
                $release=DB::table('pur_v2_disbursements')->where('request_id',$id)->lockForUpdate()->first();
                if (!$release || (string)$release->status!=='RELEASED'
                    || (string)$release->company_code!==(string)$doc->company_code) {
                    throw new DomainException('Release sudah berubah.');
                }
                $actual=Contract::lines($normalized['lines'],$doc->items()->orderBy('line_no')->get());
                $serverDelta=Contract::difference((string)$release->amount,$actual['actual_total']);
                if ($serverDelta!==$delta) throw new DomainException('Nilai realisasi/release berubah. Muat ulang halaman.');
                if (DB::table('pur_v2_realizations')->where('request_id',$id)->exists()) {
                    throw new DomainException('Realisasi pengajuan sudah dikirim.');
                }
                $next=Machine::next('FUNDS_RELEASED','REALIZATION_SUBMIT',(string)$doc->category_code,(string)$doc->mode);
                $nextVersion=(int)$doc->lock_version+1;
                $event=new FundRequestV2Event();
                $event->forceFill([
                    'request_id'=>$id,'sequence_no'=>$nextVersion,'action_code'=>'REALIZATION_SUBMIT',
                    'from_status'=>'FUNDS_RELEASED','to_status'=>$next,
                    'actor_user_id'=>(string)$actor->getKey(),
                    'actor_snapshot'=>['user_id'=>(string)$actor->getKey(),
                        'name'=>(string)($actor->name??''),'nisj'=>(string)($actor->nisj??'')],
                    'reason'=>$note!==''?$note:null,'idempotency_key'=>$key,
                    'operation_fingerprint'=>$fingerprint,
                    'metadata'=>['classification'=>$delta['classification'],'difference_amount'=>$delta['difference'],
                        'actual_total'=>$delta['actual_total'],'released_amount'=>$delta['released_amount'],
                        'invoice_sha256'=>$meta['INVOICE']['sha'],'support_sha256'=>$meta['SUPPORT']['sha']],
                    'occurred_at'=>now(),
                ]);$event->save();
                $realId=(string)Str::ulid();
                DB::table('pur_v2_realizations')->insert([
                    'id'=>$realId,'request_id'=>$id,'disbursement_id'=>(string)$release->id,
                    'company_code'=>(string)$doc->company_code,'currency'=>'IDR',
                    'released_amount'=>$delta['released_amount'],'actual_total'=>$delta['actual_total'],
                    'difference_amount'=>$delta['difference'],'classification'=>$delta['classification'],
                    'status'=>'SUBMITTED','requester_note'=>$note!==''?$note:null,
                    'submitted_by_user_id'=>(string)$actor->getKey(),
                    'submit_event_id'=>(string)$event->getKey(),'submitted_at'=>now(),
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
                foreach ($actual['lines'] as $line) {
                    DB::table('pur_v2_realization_lines')->insert([
                        'id'=>(string)Str::ulid(),'realization_id'=>$realId,
                        'request_item_id'=>$line['request_item_id'],'line_no'=>$line['line_no'],
                        'item_name_snapshot'=>$line['name'],'uom_snapshot'=>$line['uom'],
                        'requested_qty_snapshot'=>$line['requested_qty'],
                        'actual_qty'=>$line['actual_qty'],'actual_amount'=>$line['actual_amount'],
                        'note'=>$line['note']!==''?$line['note']:null,'created_at'=>now(),'updated_at'=>now(),
                    ]);
                }
                foreach (['INVOICE','SUPPORT'] as $type) {
                    DB::table('pur_v2_realization_documents')->insert([
                        'id'=>(string)Str::ulid(),'realization_id'=>$realId,'document_type'=>$type,
                        'storage_disk'=>'local','storage_path'=>$saved[$type],
                        'original_name'=>$meta[$type]['name'],'mime_type'=>$meta[$type]['mime'],
                        'size_bytes'=>$meta[$type]['size'],'sha256'=>$meta[$type]['sha'],
                        'uploaded_by_user_id'=>(string)$actor->getKey(),
                        'created_at'=>now(),'updated_at'=>now(),
                    ]);
                }
                $doc->forceFill(['status'=>$next,'lock_version'=>$nextVersion,'status_changed_at'=>now()])->save();
                return ['replayed'=>false,'event_id'=>(string)$event->getKey(),
                    'realization_id'=>$realId,'status'=>$next,'classification'=>$delta['classification'],
                    'difference_amount'=>$delta['difference'],'actual_total'=>$delta['actual_total']];
            },3);
            $committed=!$result['replayed'];
            return $result;
        } finally {
            if (!$committed) foreach ($saved as $path) Storage::disk('local')->delete($path);
        }
    }

    public function privateDocument(User $actor,string $id,string $documentId): object
    {
        $data=$this->show($actor,$id); // verifies original requester or assigned GA, PT and status
        if (!$data['realization']) throw new DomainException('Realisasi belum dikirim.');
        $row=DB::table('pur_v2_realization_documents as d')
            ->join('pur_v2_realizations as r','r.id','=','d.realization_id')
            ->where('r.request_id',$id)->where('d.id',$documentId)
            ->first(['d.storage_disk','d.storage_path','d.original_name','d.mime_type']);
        if (!$row || (string)$row->storage_disk!=='local'
            || !str_starts_with((string)$row->storage_path,'purchasing-v2/realization/'.$id.'/')
            || !Storage::disk('local')->exists((string)$row->storage_path)) {
            throw new DomainException('Dokumen realisasi tidak tersedia.');
        }
        return $row;
    }

    private function validateFile(UploadedFile $file): array
    {
        if (!$file->isValid() || !$file->getRealPath() || $file->getSize()<1
            || $file->getSize()>(int)config('purchasing_v2_i10.max_document_bytes',10485760)) {
            throw new DomainException('Invoice/dokumen pendukung tidak valid atau lebih dari 10 MB.');
        }
        $mime=(string)$file->getMimeType();
        $ext=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null;
        if (!$ext) throw new DomainException('Bukti wajib PDF/JPG/PNG/WebP.');
        $sha=hash_file('sha256',(string)$file->getRealPath());
        if (!$sha) throw new DomainException('Berkas bukti gagal dibaca.');
        $name=basename(str_replace('\\','/',(string)$file->getClientOriginalName()));
        $stem=pathinfo($name,PATHINFO_FILENAME);
        $stem=preg_replace('/[^\pL\pN ._-]+/u','_',$stem)?:'document';
        $stem=function_exists('mb_substr')?mb_substr($stem,0,180):substr($stem,0,180);
        return ['mime'=>$mime,'ext'=>$ext,'sha'=>$sha,'name'=>$stem.'.'.$ext,
            'size'=>(int)$file->getSize()];
    }
    private function enabled(): void
    {
        if (config('purchasing_v2_i10.realization_enabled')!==true
            || (string)config('purchasing_v2_i10.storage_disk','local')!=='local') {
            throw new AuthorizationException('Realisasi Dana sedang dinonaktifkan.');
        }
    }
    private function assertOwner(FundRequestV2 $doc,User $actor): void
    {
        if (!(bool)$actor->is_active || (string)$doc->requester_user_id!==(string)$actor->getKey()) {
            throw new AuthorizationException('Hanya requester pemilik pengajuan yang dapat membuka realisasi.');
        }
    }

    private function gaCategory(FundRequestV2 $doc): bool
    {
        return in_array((string)$doc->category_code,['ASSET','SERVICE'],true);
    }

    private function assertCanRead(FundRequestV2 $doc,User $actor): void
    {
        if ($this->gaCategory($doc) && (string)$doc->requester_user_id!==(string)$actor->getKey()) {
            app(FundRequestV2GaDelegationGuard::class)->assertExecutor($doc,$actor);
            return;
        }
        $this->assertOwner($doc,$actor);
        $this->matrix->assertCanView($doc,$actor);
    }

    private function assertSubmitter(FundRequestV2 $doc,User $actor): void
    {
        if ($this->gaCategory($doc)) {
            app(FundRequestV2GaDelegationGuard::class)->assertExecutor($doc,$actor);
            return;
        }
        $this->assertOwner($doc,$actor);
        $this->matrix->assertCanView($doc,$actor);
        $this->matrix->authorize($doc,'REALIZATION_SUBMIT',(string)$actor->getKey());
    }

    private function canSubmit(FundRequestV2 $doc,User $actor): bool
    {
        if ((string)$doc->mode!=='PENGAJUAN') return false;
        try { $this->assertSubmitter($doc,$actor); return true; }
        catch (AuthorizationException|DomainException) { return false; }
    }
}
