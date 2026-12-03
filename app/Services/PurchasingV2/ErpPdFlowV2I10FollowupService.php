<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\PurchasingV2\{FundRequestV2,FundRequestV2Event};
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Crypt,DB,Schema,Storage};
use Illuminate\Support\Str;

/** I10: owner follow-up and bank capture, no transfer, no amendment of I10 originals/GP. */
final class ErpPdFlowV2I10FollowupService
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $matrix) {}

    public function show(User $actor,string $id):array
    {
        $this->schema();
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $role=$this->access($doc,$actor);
        $real=DB::table('pur_v2_realizations')->where('request_id',$id)->first();
        if (!$real||(string)$real->company_code!==(string)$doc->company_code) throw new DomainException('Realisasi requester belum tersedia.');
        $bank=DB::table('pur_v2_i10_beneficiaries')->where('request_id',$id)->first();
        $review=DB::table('pur_v2_i09_reviewer_snapshots')->where('request_id',$id)
            ->orderByDesc('revision')->first();
        $response=$review?DB::table('pur_v2_i10_correction_responses')
            ->where('request_id',$id)->where('i09_snapshot_id',$review->id)->first():null;
        $tax=DB::table('pur_v2_tax_reviews')->where('request_id',$id)->first();
        $reqDocs=[];
        if ($tax) {
            $types=json_decode((string)$tax->required_document_types,true)?:[];
            foreach ($types as $type) {
                $row=DB::table('pur_v2_tax_documents')->where('tax_review_id',$tax->id)
                    ->where('review_round',$tax->review_round)->where('document_type',$type)
                    ->orderByDesc('version_no')->first();
                $reqDocs[]=['type'=>(string)$type,'status'=>$row?(string)$row->status:'MISSING'];
            }
        }
        $classification=(string)$real->classification;
        $status=(string)$doc->status;
        $short=$classification==='KURANG'?DB::table('pur_v2_shortfalls')->where('request_id',$id)->orderByDesc('round_no')->first():null;
        $surplus=$classification==='LEBIH'?DB::table('pur_v2_surplus_returns')->where('request_id',$id)->orderByDesc('round_no')->first():null;
        $editable=$role==='REQUESTER' && $classification==='KURANG'
            && in_array($status,['REALIZATION_SUBMITTED','SHORTFALL_APPROVAL'],true)
            && (!$short||!in_array((string)$short->status,['RELEASED','CONFIRMED'],true));
        $canVerify=$role==='FINANCE_REVIEWER' && $bank && (string)$bank->status==='PENDING_REVIEW'
            && in_array($status,['REALIZATION_SUBMITTED','SHORTFALL_APPROVAL'],true);
        $canShowFullBank=$role==='FINANCE_REVIEWER' && $bank
            && $classification==='KURANG'
            && in_array($status,['REALIZATION_SUBMITTED','SHORTFALL_APPROVAL'],true);
        $correctionRequired=$review && (string)$review->status==='CORRECTION_REQUIRED'
            && $status==='REALIZATION_SUBMITTED';
        return ['request_id'=>$id,'request_number'=>(string)$doc->request_number,
            'company_code'=>(string)$doc->company_code,'status'=>$status,
            'lock_version'=>(int)$doc->lock_version,'actor_role'=>$role,
            'realization'=>['classification'=>$classification,'released_amount'=>(string)$real->released_amount,
                'actual_total'=>(string)$real->actual_total,'difference_amount'=>(string)$real->difference_amount],
            'bank'=>$bank?[
                'bank_name'=>(string)$bank->bank_name,'account_holder'=>(string)$bank->account_holder,
                'account_number_masked'=>(string)$bank->account_number_masked,
                'account_number_for_verification'=>$canShowFullBank?Crypt::decryptString((string)$bank->account_number_ciphertext):null,
                'status'=>(string)$bank->status,'verified_at'=>(string)($bank->verified_at??''),
            ]:null,
            'review'=>$review?['id'=>(string)$review->id,'revision'=>(int)$review->revision,
                'status'=>(string)$review->status,'reviewed_actual_total'=>(string)$review->reviewed_actual_total,
                'note'=>(string)($review->reviewer_note??''),
                'required_documents'=>json_decode((string)$review->required_document_types,true)?:[]]:null,
            'correction_response'=>$response?[
                'id'=>(string)$response->id,'decision'=>(string)$response->decision,
                'status'=>(string)$response->status,'note'=>(string)$response->requester_note,
                'proof_name'=>(string)($response->original_name??''),
            ]:null,
            'required_documents'=>$reqDocs,
            'tax_status'=>$tax?(string)$tax->status:null,
            'can_save_bank'=>$editable,'can_verify_bank'=>$canVerify,
            'can_respond_correction'=>$role==='REQUESTER'&&$correctionRequired&&!$response,
            'can_open_tax_documents'=>$role==='REQUESTER'&&$tax && (string)$tax->status==='AWAITING_DOCUMENTS',
            'can_open_shortfall'=>$role==='REQUESTER'&&$classification==='KURANG'
                && in_array($status,['SHORTFALL_APPROVAL','SHORTFALL_RELEASED','FINAL_REVIEW','SETTLED'],true),
            'can_open_surplus'=>$role==='REQUESTER'&&$classification==='LEBIH'
                && in_array($status,['SURPLUS_RETURN_PENDING','SURPLUS_RETURN_VERIFICATION','FINAL_REVIEW','SETTLED'],true),
        ];
    }

    public function saveBank(User $actor,string $id,array $input):array
    {
        [$version,$key]=$this->common($id,$input);
        $bank=trim((string)($input['bank_name']??''));
        $holder=trim((string)($input['account_holder']??''));
        $number=preg_replace('/[\s-]+/','',trim((string)($input['account_number']??'')));
        if (strlen($bank)<2||strlen($bank)>100||strlen($holder)<3||strlen($holder)>150
            ||!preg_match('/^\d{6,24}$/D',$number)) throw new DomainException('Bank, nama pemilik, atau nomor rekening tidak valid.');
        $masked=str_repeat('•',max(4,min(12,strlen($number)-4))).substr($number,-4);
        $fingerprint=hash_hmac('sha256',$number,(string)config('app.key'));
        $fp=$this->fp([$id,'I10_BANK_SAVE',(string)$actor->getKey(),$bank,$holder,$fingerprint]);
        return DB::transaction(function() use($actor,$id,$version,$key,$bank,$holder,$number,$masked,$fingerprint,$fp) {
            $doc=$this->locked($actor,$id,'REALIZATION_CONFIRM',true);
            if ($old=$this->replay($doc,$actor,$key,$fp,'I10_BANK_SAVE')) return $old;
            $this->version($doc,$version);
            $real=$this->real($doc);
            $short=DB::table('pur_v2_shortfalls')->where('request_id',$id)->orderByDesc('round_no')->first();
            if ((string)$real->classification!=='KURANG'
                ||!in_array((string)$doc->status,['REALIZATION_SUBMITTED','SHORTFALL_APPROVAL'],true)
                ||($short&&in_array((string)$short->status,['RELEASED','CONFIRMED'],true))) {
                throw new DomainException('Rekening tujuan tambahan dana hanya dapat diubah sebelum transfer release.');
            }
            $event=$this->event($doc,$actor,'I10_BANK_SAVE',$key,$fp,
                ['bank_name'=>$bank,'account_masked'=>$masked,'account_fingerprint'=>$fingerprint]);
            $row=['company_code'=>(string)$doc->company_code,'bank_name'=>$bank,
                'account_holder'=>$holder,'account_number_ciphertext'=>Crypt::encryptString($number),
                'account_number_masked'=>$masked,'account_fingerprint'=>$fingerprint,
                'status'=>'PENDING_REVIEW','saved_by_user_id'=>(string)$actor->getKey(),
                'save_event_id'=>(string)$event->getKey(),'verified_by_user_id'=>null,
                'verify_event_id'=>null,'verification_note'=>null,'verified_at'=>null,'updated_at'=>now()];
            $oldBank=DB::table('pur_v2_i10_beneficiaries')->where('request_id',$id)->lockForUpdate()->first();
            if ($oldBank) DB::table('pur_v2_i10_beneficiaries')->where('id',$oldBank->id)->update($row);
            else DB::table('pur_v2_i10_beneficiaries')->insert(['id'=>(string)Str::ulid(),'request_id'=>$id,
                'created_at'=>now(),...$row]);
            return $this->result($doc,$event,false);
        },3);
    }

    public function verifyBank(User $actor,string $id,array $input):array
    {
        [$version,$key]=$this->common($id,$input);
        $note=trim((string)($input['verification_note']??''));
        if (strlen($note)<5||strlen($note)>1000) throw new DomainException('Catatan verifikasi Finance minimal 5 karakter.');
        $fp=$this->fp([$id,'I10_BANK_VERIFY',(string)$actor->getKey(),$note]);
        return DB::transaction(function() use($actor,$id,$version,$key,$note,$fp) {
            $doc=$this->locked($actor,$id,'CLASSIFY_SHORTFALL',false);
            if ($old=$this->replay($doc,$actor,$key,$fp,'I10_BANK_VERIFY')) return $old;
            $this->version($doc,$version);
            $real=$this->real($doc);
            if ((string)$real->classification!=='KURANG'
                ||!in_array((string)$doc->status,['REALIZATION_SUBMITTED','SHORTFALL_APPROVAL'],true)
                ||(string)$doc->requester_user_id===(string)$actor->getKey()) {
                throw new DomainException('Verifikasi rekening hanya tersedia sebelum transfer dan bukan oleh requester.');
            }
            $bank=DB::table('pur_v2_i10_beneficiaries')->where('request_id',$id)->lockForUpdate()->first();
            if (!$bank||(string)$bank->status!=='PENDING_REVIEW'
                ||(string)$bank->company_code!==(string)$doc->company_code) {
                throw new DomainException('Tidak ada rekening tujuan pending untuk verifikasi.');
            }
            $event=$this->event($doc,$actor,'I10_BANK_VERIFY',$key,$fp,
                ['bank_id'=>(string)$bank->id,'account_fingerprint'=>(string)$bank->account_fingerprint]);
            DB::table('pur_v2_i10_beneficiaries')->where('id',$bank->id)->update([
                'status'=>'VERIFIED','verified_by_user_id'=>(string)$actor->getKey(),
                'verify_event_id'=>(string)$event->getKey(),'verification_note'=>$note,
                'verified_at'=>now(),'updated_at'=>now(),
            ]);
            return $this->result($doc,$event,false);
        },3);
    }

    public function respondCorrection(User $actor,string $id,array $input,?UploadedFile $proof):array
    {
        [$version,$key]=$this->common($id,$input);
        $decision=(string)($input['decision']??'');
        $note=trim((string)($input['requester_note']??''));
        $snapshotId=(string)($input['i09_snapshot_id']??'');
        if (!in_array($decision,['ACKNOWLEDGE','DISPUTE'],true)||strlen($note)<10||strlen($note)>2000) {
            throw new DomainException('Keputusan atau alasan koreksi requester tidak valid (minimal 10 karakter).');
        }
        $meta=$proof?$this->fileMeta($proof):null;
        if ($decision==='ACKNOWLEDGE'&&!$meta) throw new DomainException('Koreksi yang diakui wajib disertai bukti pendukung baru.');
        $fp=$this->fp([$id,'I10_CORRECTION_RESPONSE',(string)$actor->getKey(),$snapshotId,
            $decision,$note,$meta['sha']??null]);
        $path=null;$committed=false;
        try {
            if ($proof) $path=Storage::disk('local')->putFileAs('purchasing-v2/i10-corrections/'.$id,
                $proof,(string)Str::ulid().'.'.$meta['ext']);
            if ($proof&&!$path) throw new DomainException('Bukti koreksi gagal disimpan.');
            $result=DB::transaction(function() use($actor,$id,$version,$key,$snapshotId,$decision,$note,$meta,$path,$fp) {
                $doc=$this->locked($actor,$id,'DOCUMENTS_SUPPLIED',true);
                if ($old=$this->replay($doc,$actor,$key,$fp,'I10_CORRECTION_RESPONSE')) return $old;
                $this->version($doc,$version);
                $this->real($doc);
                if ((string)$doc->status!=='REALIZATION_SUBMITTED') throw new DomainException('Tahap koreksi requester sudah tertutup.');
                $review=DB::table('pur_v2_i09_reviewer_snapshots')->where('request_id',$id)
                    ->orderByDesc('revision')->first();
                if (!$review||(string)$review->id!==$snapshotId
                    ||(string)$review->status!=='CORRECTION_REQUIRED') throw new DomainException('Snapshot review sudah berganti. Muat ulang.');
                if (DB::table('pur_v2_i10_correction_responses')->where('i09_snapshot_id',$snapshotId)->exists()) {
                    throw new DomainException('Respon koreksi ini sudah dikirim.');
                }
                if (DB::table('pur_v2_shortfalls')->where('request_id',$id)->exists()
                    ||DB::table('pur_v2_surplus_returns')->where('request_id',$id)->exists()
                    ||DB::table('pur_v2_tax_reviews')->where('request_id',$id)->exists()) {
                    throw new DomainException('Koreksi tidak dapat dicatat sesudah settlement/review Finance berjalan.');
                }
                $event=$this->event($doc,$actor,'I10_CORRECTION_RESPONSE',$key,$fp,
                    ['i09_snapshot_id'=>$snapshotId,'decision'=>$decision,'proof_sha256'=>$meta['sha']??null]);
                DB::table('pur_v2_i10_correction_responses')->insert([
                    'id'=>(string)Str::ulid(),'request_id'=>$id,'i09_snapshot_id'=>$snapshotId,
                    'company_code'=>(string)$doc->company_code,'decision'=>$decision,'status'=>'PENDING_REVIEW',
                    'requester_note'=>$note,'storage_disk'=>$path?'local':null,'storage_path'=>$path,
                    'original_name'=>$meta['name']??null,'mime_type'=>$meta['mime']??null,
                    'size_bytes'=>$meta['size']??null,'sha256'=>$meta['sha']??null,
                    'submitted_by_user_id'=>(string)$actor->getKey(),
                    'submit_event_id'=>(string)$event->getKey(),
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
                return $this->result($doc,$event,false);
            },3);
            $committed=!$result['replayed'];return $result;
        } finally {
            if (!$committed&&$path) Storage::disk('local')->delete($path);
        }
    }

    public function privateProof(User $actor,string $id,string $responseId):object
    {
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access($doc,$actor);
        $row=DB::table('pur_v2_i10_correction_responses')->where('request_id',$id)->where('id',$responseId)->first();
        if (!$row || (string)$row->storage_disk!=='local'
            ||!str_starts_with((string)$row->storage_path,'purchasing-v2/i10-corrections/'.$id.'/')
            ||!Storage::disk('local')->exists((string)$row->storage_path)) throw new DomainException('Bukti koreksi tidak tersedia.');
        return (object)['storage_path'=>(string)$row->storage_path,'original_name'=>(string)$row->original_name,
            'mime_type'=>(string)$row->mime_type];
    }

    private function schema():void
    {
        foreach (['pur_v2_i09_reviewer_snapshots','pur_v2_i10_beneficiaries','pur_v2_i10_correction_responses'] as $table) {
            if (!Schema::hasTable($table)) throw new DomainException("Schema {$table} belum siap; migrate I09/I10 dahulu.");
        }
    }
    private function real(FundRequestV2 $doc):object
    {
        $real=DB::table('pur_v2_realizations')->where('request_id',$doc->getKey())->first();
        if (!$real||(string)$real->company_code!==(string)$doc->company_code) throw new DomainException('Realisasi tidak valid.');
        return $real;
    }
    private function access(FundRequestV2 $doc,User $actor):string
    {
        $this->matrix->assertCanView($doc,$actor);
        if ((string)$doc->requester_user_id===(string)$actor->getKey()) {
            $this->matrix->authorize($doc,'DOCUMENTS_SUPPLIED',(string)$actor->getKey());return 'REQUESTER';
        }
        try {$this->matrix->authorize($doc,'CLASSIFY_SHORTFALL',(string)$actor->getKey());return 'FINANCE_REVIEWER';}
        catch (AuthorizationException|DomainException) {throw new AuthorizationException('Follow-up hanya untuk requester atau Finance Reviewer berwenang.');}
    }
    private function locked(User $actor,string $id,string $action,bool $owner):FundRequestV2
    {
        $this->schema();
        $doc=FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        $this->matrix->assertCanView($doc,$actor);
        if ($owner && (string)$doc->requester_user_id!==(string)$actor->getKey()) throw new AuthorizationException('Hanya requester pemilik.');
        $this->matrix->authorize($doc,$action,(string)$actor->getKey());
        return $doc;
    }
    private function common(string $id,array $input):array
    {
        $this->schema();
        $version=(int)($input['expected_version']??-1);
        $key=(string)($input['idempotency_key']??'');
        FundRequestV2FinanceReviewerService::assertRequestInput($id,$version,$key);
        return [$version,$key];
    }
    private function version(FundRequestV2 $doc,int $expected):void
    {
        if ((int)$doc->lock_version!==$expected) throw new DomainException('Versi berubah. Muat ulang terlebih dahulu.');
    }
    private function event(FundRequestV2 $doc,User $actor,string $action,string $key,string $fingerprint,array $metadata):FundRequestV2Event
    {
        $version=(int)$doc->lock_version+1;
        $event=new FundRequestV2Event();
        $event->forceFill(['request_id'=>(string)$doc->getKey(),'sequence_no'=>$version,
            'action_code'=>$action,'from_status'=>(string)$doc->status,'to_status'=>(string)$doc->status,
            'actor_user_id'=>(string)$actor->getKey(),'actor_snapshot'=>[
                'user_id'=>(string)$actor->getKey(),'name'=>(string)($actor->name??''),'nisj'=>(string)($actor->nisj??'')],
            'idempotency_key'=>$key,'operation_fingerprint'=>$fingerprint,'metadata'=>$metadata,'occurred_at'=>now()])->save();
        $doc->forceFill(['lock_version'=>$version])->save();
        return $event;
    }
    private function replay(FundRequestV2 $doc,User $actor,string $key,string $fp,string $action):?array
    {
        $old=FundRequestV2Event::query()->where('request_id',$doc->getKey())->where('idempotency_key',$key)->first();
        if (!$old) return null;
        if ((string)$old->action_code!==$action||(string)$old->actor_user_id!==(string)$actor->getKey()
            ||!hash_equals((string)$old->operation_fingerprint,$fp)) throw new DomainException('Idempotency key dipakai untuk data berbeda.');
        return $this->result($doc,$old,true);
    }
    private function result(FundRequestV2 $doc,FundRequestV2Event $event,bool $replayed):array
    {
        return ['replayed'=>$replayed,'status'=>(string)$doc->status,
            'lock_version'=>(int)$doc->lock_version,'event_id'=>(string)$event->getKey()];
    }
    private function fp(array $data):string
    {
        return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }
    private function fileMeta(UploadedFile $file):array
    {
        if (!$file->isValid()||!$file->getRealPath()||$file->getSize()<1||$file->getSize()>10485760) {
            throw new DomainException('Bukti harus valid maksimal 10MB.');
        }
        $mime=(string)$file->getMimeType();
        $ext=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null;
        if (!$ext) throw new DomainException('Bukti hanya PDF/JPG/PNG/WebP.');
        $name=basename(str_replace('\\','/',(string)$file->getClientOriginalName()));
        $stem=preg_replace('/[^\pL\pN ._-]+/u','_',pathinfo($name,PATHINFO_FILENAME))?:'document';
        $stem=function_exists('mb_substr')?mb_substr($stem,0,170):substr($stem,0,170);
        return ['sha'=>hash_file('sha256',(string)$file->getRealPath()),'ext'=>$ext,'mime'=>$mime,
            'name'=>$stem.'.'.$ext,'size'=>(int)$file->getSize()];
    }
}
