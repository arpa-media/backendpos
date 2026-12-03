<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2ReimburseContract as Rules;
use App\Domain\PurchasingV2\FundRequestV2V7I06QueueContract as QueueContract;
use App\Models\PurchasingV2\{FundRequestV2,FundRequestV2ApprovalTask,FundRequestV2Event};
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Crypt,DB,Schema,Storage};
use Illuminate\Support\Str;
use Throwable;

/** I16: reimbursement only, with NO purchase order, GR, AP or GL mutation. */
final class FundRequestV2ReimburseService
{
    private const VALID_KINDS=['INVOICE','PERSONAL_PAYMENT','SUPPORT'];
    public function __construct(
        private readonly FundRequestV2LauncherContextService $launcher,
        private readonly FundRequestV2MatrixAccessService $matrix,
    ) {}

    public function create(User $actor,string $slug,array $input):array
    {
        $this->enabled();
        $data=$this->normalize($input);
        $this->assertLauncherScope($actor,$slug,$data);
        $key=$this->key((string)($input['client_request_key']??''));
        $external='I16:'.$actor->getKey().':'.$key;
        $fp=self::fp([$data,(string)$actor->getKey()]);
        $old=FundRequestV2::query()->where('external_source_key',$external)->first();
        if($old){
            $existing=(array)($old->context_snapshot??[]);
            if((string)$old->mode!=='REIMBURSE'||!hash_equals((string)($existing['create_fingerprint']??''),$fp)) throw new DomainException('Idempotency key sudah digunakan untuk data lain.');
            return $this->show($actor,(string)$old->id);
        }
        try{
            $id=DB::transaction(function()use($actor,$slug,$data,$key,$external,$fp):string {
                $ctx=$this->launcher->resolve($actor,$slug);
                $requestId=(string)Str::ulid();
                $doc=new FundRequestV2();
                $doc->forceFill([
                    'id'=>$requestId,'request_number'=>app(ErpFixPrI04DocumentNumberService::class)
                        ->next('PR', 'REIMBURSE', $data['category'], (string)$ctx['source_chamber']),
                    'external_source_key'=>$external,'mode'=>'REIMBURSE','category_code'=>$data['category'],
                    'source_chamber'=>(string)$ctx['source_chamber'],'filter_chamber'=>(string)$ctx['filter_chamber'],
                    'approval_chamber'=>(string)$ctx['approval_chamber'],
                    'company_code'=>$data['company_code'],'scope_type'=>$data['scope_type'],
                    'outlet_id'=>$data['outlet_id'],'requester_user_id'=>(string)$actor->getKey(),
                    'requester_name_snapshot'=>(string)$ctx['requester']['name'],
                    'requester_nisj_snapshot'=>(string)$ctx['requester']['nisj'],
                    'currency'=>'IDR','status'=>'DRAFT','lock_version'=>0,'status_changed_at'=>now(),
                    'context_snapshot'=>['create_fingerprint'=>$fp,'created_by'=>'PURCHASING_V2_I16','reimburse_flow'=>'P09'],
                ])->save();
                $this->saveReimbursement($requestId,$data,true);
                $this->writeEvent($doc,$actor,'CREATE_REIMBURSE','NONE','DRAFT',$key,$fp,'',[]);
                return $requestId;
            },3);
        }catch(QueryException $e){
            $retry=FundRequestV2::query()->where('external_source_key',$external)->first();
            if(!$retry) throw $e;
            $existing=(array)($retry->context_snapshot??[]);
            if(!hash_equals((string)($existing['create_fingerprint']??''),$fp)) throw new DomainException('Idempotency key berbenturan.');
            $id=(string)$retry->id;
        }
        return $this->show($actor,$id);
    }

    public function update(User $actor,string $id,array $input):array
    {
        $this->enabled();$data=$this->normalize($input);
        [$version,$key]=$this->common($input);
        $fp=self::fp(['UPDATE',$data,(string)$actor->getKey()]);
        DB::transaction(function()use($actor,$id,$version,$key,$fp,$data):void {
            $doc=$this->locked($id);
            $this->own($doc,$actor);
            if($this->replay($doc,$actor,$key,$fp)) return;
            $this->version($doc,$version);
            if($doc->status!=='DRAFT') throw new DomainException('Hanya draft yang dapat diperbarui.');
            if($doc->company_code!==$data['company_code']||$doc->scope_type!==$data['scope_type']
                ||(string)($doc->outlet_id??'')!==(string)($data['outlet_id']??'')) throw new AuthorizationException('PT dan scope tidak dapat diubah.');
            $slug=$this->slug($doc->source_chamber);
            $this->assertLauncherScope($actor,$slug,$data);
            $doc->category_code=$data['category'];$doc->save();
            DB::table('pur_v2_reimbursements')->where('request_id',$id)->increment('claim_revision');
            $this->saveReimbursement($id,$data,false);
            $this->writeEvent($doc,$actor,'UPDATE_REIMBURSE','DRAFT','DRAFT',$key,$fp,'',[]);
        },3);
        return $this->show($actor,$id);
    }

    public function upload(User $actor,string $id,string $kind,UploadedFile $file,array $input):array
    {
        $this->enabled();$kind=strtoupper($kind);
        if(!in_array($kind,self::VALID_KINDS,true)) throw new DomainException('Jenis dokumen tidak valid.');
        [$version,$key]=$this->common($input);
        $sha=hash_file('sha256',$file->getRealPath());
        $fp=self::fp(['UPLOAD',$kind,$sha,(string)$actor->getKey()]);
        $stored=null;
        try {
            DB::transaction(function()use($actor,$id,$kind,$file,$sha,$version,$key,$fp,&$stored):void {
                $doc=$this->locked($id);$this->own($doc,$actor);
                if($this->replay($doc,$actor,$key,$fp)) return;
                $this->version($doc,$version);
                if($doc->status!=='DRAFT' && !($this->p09($doc) && $doc->status==='REIMBURSE_CORRECTION' && $kind==='SUPPORT'))
                    throw new DomainException('Dokumen hanya dapat ditambah saat Draft atau koreksi Reimburse.');
                $from=(string)$doc->status;
                $revision=(int)DB::table('pur_v2_reimbursements')->where('request_id',$id)->value('claim_revision');
                $stored=$file->store('purchasing-v2/reimburse/'.$id.'/'.(string)Str::ulid(),'local');
                if(!$stored) throw new DomainException('Dokumen gagal disimpan.');
                $rowId=(string)Str::ulid();
                DB::table('pur_v2_reimbursement_documents')->insert([
                    'id'=>$rowId,'request_id'=>$id,'kind'=>$kind,'claim_revision'=>$revision,'disk'=>'local','path'=>$stored,
                    'original_name'=>substr((string)$file->getClientOriginalName(),0,255),
                    'mime'=>(string)$file->getMimeType(),'bytes'=>(int)$file->getSize(),
                    'sha256'=>$sha,'uploaded_by_user_id'=>(string)$actor->getKey(),
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
                $this->writeEvent($doc,$actor,'UPLOAD_REIMBURSE',$from,$from,$key,$fp,'',['document_id'=>$rowId,'kind'=>$kind]);
            },3);
        }catch(Throwable $e){if($stored) Storage::disk('local')->delete($stored);throw $e;}
        return $this->show($actor,$id);
    }

    public function submit(User $actor,string $id,array $input):array
    {
        $this->enabled();[$version,$key]=$this->common($input);
        $fp=self::fp(['SUBMIT',$id,(string)$actor->getKey()]);
        DB::transaction(function()use($actor,$id,$version,$key,$fp):void {
            $doc=$this->locked($id);$this->own($doc,$actor);
            if($this->replay($doc,$actor,$key,$fp)) return;
            $this->version($doc,$version);
            if((string)$doc->status!=='DRAFT') throw new DomainException('Reimburse sudah disubmit.');
            $revision=(int)DB::table('pur_v2_reimbursements')->where('request_id',$id)->value('claim_revision');
            $counts=DB::table('pur_v2_reimbursement_documents')->where('request_id',$id)->where('claim_revision',$revision)->select('kind',DB::raw('count(*) as total'))->groupBy('kind')->pluck('total','kind');
            if(($counts['INVOICE']??0)<1||($counts['PERSONAL_PAYMENT']??0)<1) throw new DomainException('Invoice dan bukti pembayaran pribadi wajib diunggah.');
            $data=DB::table('pur_v2_reimbursements')->where('request_id',$id)->first();
            if(!$data||Rules::cents((string)$data->total_paid)<1||!DB::table('pur_v2_reimbursement_lines')->where('request_id',$id)->exists()) throw new DomainException('Data dan nominal reimburse belum lengkap.');
            $this->matrix->authorize($doc,'SUBMIT',(string)$actor->getKey());
            $next=$this->p09($doc)?Rules::nextP09('DRAFT','SUBMIT'):Rules::next('DRAFT','SUBMIT',(string)$doc->category_code);
            $this->writeEvent($doc,$actor,'SUBMIT','DRAFT',$next,$key,$fp,'',['total'=>(string)$data->total_paid]);
            $doc->submitted_at=now();$doc->save();
            if($this->p09($doc)) $this->newTask($doc,'REIMBURSE_P09_TRANSFER','FINANCE','APPROVER');
            else $this->newTask($doc,'REIMBURSE_EXECUTIVE','EXECUTIVE',\App\Domain\PurchasingV2\FundRequestV2V7I04ExecutiveTaskContract::assignment($doc)['assigned_access_level']);
        },3);
        return $this->show($actor,$id);
    }

    public function decide(User $actor,string $id,string $role,array $input):array
    {
        $this->enabled();$role=strtoupper($role);
        $current=FundRequestV2::query()->whereKey($id)->firstOrFail();
        if($this->p09($current)) {
            $this->p09Decide($actor,$id,$role,$input);
            return $this->show($actor,$id);
        }
        $settings=[
            'EXECUTIVE'=>['SUBMITTED','REIMBURSE_EXECUTIVE','EXECUTIVE_APPROVE','EXECUTIVE_REJECT'],
            'GA'=>['GA_REVIEW','REIMBURSE_GA','GA_SUBMIT','GA_RETURN'],
            'REVIEWER'=>['FINANCE_REVIEW','REIMBURSE_FINANCE_REVIEW','REVIEWER_APPROVE','REVIEWER_REJECT'],
            'APPROVER'=>['FINANCE_APPROVAL','REIMBURSE_FINANCE_APPROVAL','APPROVER_APPROVE','APPROVER_REJECT'],
        ];
        if(!isset($settings[$role])) throw new DomainException('Role approval reimburse tidak tersedia.');
        [$status,$step,$approveAction,$rejectAction]=$settings[$role];
        $decision=strtoupper((string)($input['decision']??''));
        if(!in_array($decision,['APPROVE','REJECT'],true)) throw new DomainException('Decision harus APPROVE/REJECT.');
        $reason=trim((string)($input['reason']??''));
        if(strlen($reason)>2000||($decision==='REJECT'&&strlen($reason)<5)) throw new DomainException('Alasan penolakan wajib minimal 5 karakter.');
        if($role==='EXECUTIVE' && app(FundRequestV2V7I03DataScopeService::class)->isAdmin($actor)
            && strlen($reason)<10) throw new DomainException('Alasan Administrator minimal 10 karakter untuk keputusan Reimburse.');
        [$version,$key]=$this->common($input);
        $action=$decision==='APPROVE'?$approveAction:$rejectAction;
        $accountId=$role==='REVIEWER'&&$decision==='APPROVE'?(string)($input['treasury_account_id']??''):'';
        $paymentDate=$role==='REVIEWER'&&$decision==='APPROVE'?(string)($input['planned_transfer_on']??''):'';
        if($role==='REVIEWER'&&$decision==='APPROVE'){
            if(($input['payee_verified']??false)!==true) throw new DomainException('Reviewer wajib mengonfirmasi verifikasi rekening tujuan dan bukti pembayaran.');
            if($accountId==='') throw new DomainException('Rekening sumber pembayaran wajib dipilih.');
            $this->checkPlanDate($paymentDate);
        }
        $vendor=trim((string)($input['vendor_name']??''));
        if($role==='GA'&&$decision==='APPROVE'&&(strlen($vendor)<2||strlen($vendor)>180)) throw new DomainException('GA wajib memverifikasi nama vendor.');
        $fp=self::fp([$action,$id,(string)$actor->getKey(),$reason,$accountId,$paymentDate,$vendor,(bool)($input['payee_verified']??false)]);
        DB::transaction(function()use($actor,$id,$role,$status,$step,$action,$decision,$reason,$version,$key,$fp,$accountId,$paymentDate,$vendor):void {
            $doc=$this->locked($id);
            $this->matrix->assertCanView($doc,$actor);
            $this->matrix->authorize($doc,$action,(string)$actor->getKey());
            if($this->replay($doc,$actor,$key,$fp)) return;
            $this->version($doc,$version);
            if((string)$doc->status!==$status) throw new DomainException('Status approval reimburse berubah.');
            if(in_array($role,['GA','REVIEWER','APPROVER'],true)) {
                app(FundRequestV2V7I07FinanceProofService::class)->assertReady($doc,$status,(string)$actor->getKey(),true);
            }
            $task=$this->task($doc,$step);
            if($role==='EXECUTIVE'){
                \App\Domain\PurchasingV2\FundRequestV2V7I04ExecutiveTaskContract::assertPending($doc,[$task]);
            }
            if($task->assigned_user_id&&(string)$task->assigned_user_id!==(string)$actor->getKey()) throw new AuthorizationException('Task tidak ditugaskan ke akun ini.');
            if($decision==='APPROVE'&&$role==='REVIEWER'){
                $bank=$this->verifiedTreasury($doc,$accountId);
                $snapshot=['treasury_account_id'=>(string)$bank->id,'treasury_code'=>(string)$bank->code,
                    'treasury_coa'=>(string)$bank->coa_code,'total'=>(string)DB::table('pur_v2_reimbursements')->where('request_id',$id)->value('total_paid'),
                    'payee_account_hash'=>(string)DB::table('pur_v2_reimbursements')->where('request_id',$id)->value('payee_account_hash'),
                    'planned_transfer_on'=>$paymentDate,'reviewer_id'=>(string)$actor->getKey()];
                DB::table('pur_v2_reimbursements')->where('request_id',$id)->update([
                    'finance_treasury_account_id'=>$accountId,'finance_review_snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),
                    'finance_reviewer_user_id'=>(string)$actor->getKey(),'updated_at'=>now()]);
            }
            if($decision==='APPROVE'&&$role==='APPROVER'){
                $reim=DB::table('pur_v2_reimbursements')->where('request_id',$id)->lockForUpdate()->first();
                if(!$reim||!$reim->finance_review_snapshot) throw new DomainException('Snapshot Finance Reviewer belum tersedia.');
                $snap=json_decode((string)$reim->finance_review_snapshot,true,512,JSON_THROW_ON_ERROR);
                if((string)($snap['reviewer_id']??'')===(string)$actor->getKey()) throw new AuthorizationException('Reviewer tidak boleh approve pekerjaannya sendiri.');
                if((string)($snap['total']??'')!==(string)$reim->total_paid) throw new DomainException('Nominal review berubah.');
                $this->verifiedTreasury($doc,(string)$reim->finance_treasury_account_id);
                DB::table('pur_v2_reimbursements')->where('request_id',$id)->update([
                    'finance_approver_user_id'=>(string)$actor->getKey(),'approved_at'=>now(),'updated_at'=>now()]);
            }
            if($decision==='APPROVE'&&$role==='GA'){
                DB::table('pur_v2_reimbursements')->where('request_id',$id)->update(['vendor_name'=>$vendor,'updated_at'=>now()]);
            }
            $task->forceFill(['status'=>$decision==='APPROVE'?'APPROVED':'REJECTED','decision'=>$decision,
                'decision_reason'=>$reason?:null,'decided_by_user_id'=>(string)$actor->getKey(),
                'actor_snapshot'=>$this->actorSnapshot($actor),'decided_at'=>now()])->save();
            $next=Rules::next($status,$action,(string)$doc->category_code);
            $selfAdmin = $role === 'EXECUTIVE'
                && (string) $doc->requester_user_id === (string) $actor->getKey()
                && app(FundRequestV2V7I03DataScopeService::class)->isAdmin($actor);
            $this->writeEvent($doc,$actor,$action,$status,$next,$key,$fp,$reason,[
                'task_id'=>(string)$task->id,
                'decision_authority'=>$selfAdmin ? 'ADMIN_DEFAULT_SELF_APPROVAL' : 'STANDARD',
                'admin_self_approval'=>$selfAdmin,
            ]);
            if($decision==='APPROVE'){
                if($role==='EXECUTIVE'){
                    $route=in_array((string)$doc->category_code,['ASSET','SERVICE'],true)?'ROUTE_TO_GA':'ROUTE_TO_FINANCE';
                    $from=(string)$doc->status;
                    $to=Rules::next($from,$route,(string)$doc->category_code);
                    $this->writeEvent($doc,$actor,$route,$from,$to,'system-route-'.(string)$doc->id.'-'.(string)$doc->lock_version,
                        self::fp(['AUTO_ROUTE',$id,$route]),'',[]);
                    $this->newTask($doc,$to==='GA_REVIEW'?'REIMBURSE_GA':'REIMBURSE_FINANCE_REVIEW',
                        $to==='GA_REVIEW'?'GENERAL_AFFAIR':'FINANCE',$to==='GA_REVIEW'?null:'REVIEWER');
                }elseif($role==='GA') $this->newTask($doc,'REIMBURSE_FINANCE_REVIEW','FINANCE','REVIEWER');
                elseif($role==='REVIEWER') $this->newTask($doc,'REIMBURSE_FINANCE_APPROVAL','EXECUTIVE','APPROVER'); // ERP-PD-FIX-V1-I20-HF01
            }elseif($role==='APPROVER') $this->newTask($doc,'REIMBURSE_FINANCE_REVIEW','FINANCE','REVIEWER');
        },3);
        // ERP_RA_V1_I20D: approver event already committed; no source rollback for a GP gap.
        if ($role === 'APPROVER' && $decision === 'APPROVE') {
            app(\App\Services\ErpRaV1\ErpRaV1I20dFinalDraftService::class)
                ->afterEvent((string) DB::table('pur_v2_requests')->where('id', $id)->value('company_code'),
                    $id, 'REIMBURSE_ACCRUAL', (string) $actor->getKey());
        }
        return $this->show($actor,$id);
    }

    public function reopen(User $actor,string $id,array $input):array
    {
        $this->enabled();[$version,$key]=$this->common($input);
        $fp=self::fp(['REOPEN',$id,(string)$actor->getKey()]);
        DB::transaction(function()use($actor,$id,$version,$key,$fp):void {
            $doc=$this->locked($id);$this->own($doc,$actor);
            if($this->replay($doc,$actor,$key,$fp)) return;
            $this->version($doc,$version);
            if(!in_array((string)$doc->status,$this->p09($doc)?['REJECTED_BY_APPROVER']:['REJECTED_BY_EXECUTIVE','REJECTED_BY_GA','REJECTED_BY_REVIEWER'],true)) throw new DomainException('Revisi belum dapat dilakukan.');
            $next=$this->p09($doc)?Rules::nextP09((string)$doc->status,'REVISE_REQUEST'):Rules::next((string)$doc->status,'REVISE_REQUEST',(string)$doc->category_code);
            $this->writeEvent($doc,$actor,'REVISE_REQUEST',(string)$doc->status,$next,$key,$fp,'',[]);
        },3);
        return $this->show($actor,$id);
    }

    public function payout(User $actor,string $id,array $input,UploadedFile $proof):array
    {
        $current=FundRequestV2::query()->whereKey($id)->firstOrFail();
        if($this->p09($current)) {
            $this->p09Transfer($actor,$id,$input,$proof);
            return $this->show($actor,$id);
        }
        $this->enabled();[$version,$key]=$this->common($input);
        $ref=strtoupper(trim((string)($input['bank_reference']??'')));
        $on=$this->checkDate((string)($input['transferred_on']??''));
        if(strlen($ref)<5||strlen($ref)>120||!preg_match('/^[A-Z0-9._\/-]+$/D',$ref)) throw new DomainException('Referensi transfer tidak valid.');
        $proofSha=hash_file('sha256',$proof->getRealPath());
        $fp=self::fp(['PAYOUT',$id,(string)$actor->getKey(),$ref,$on,$proofSha]);
        $path=null;
        try{
            DB::transaction(function()use($actor,$id,$version,$key,$ref,$on,$proof,$proofSha,$fp,&$path):void {
                $doc=$this->locked($id);
                $this->matrix->assertCanView($doc,$actor);
                $this->matrix->authorize($doc,'RECORD_RELEASE',(string)$actor->getKey());
                if($this->replay($doc,$actor,$key,$fp)) return;
                $this->version($doc,$version);
                if($doc->status!=='APPROVED_FOR_PAYMENT') throw new DomainException('Reimburse belum disetujui untuk dibayarkan.');
                $r=DB::table('pur_v2_reimbursements')->where('request_id',$id)->lockForUpdate()->first();
                if(!$r||!$r->approved_at||!$r->finance_treasury_account_id) throw new DomainException('Approval Finance belum lengkap.');
                // ERP V8 I07: proof of Executive -> GA? -> Reviewer -> Approver
                // is mandatory before a reimbursement can be paid. Fail closed.
                app(ErpV8I07PayoutEvidenceService::class)->assertReady($doc, true);
                $this->verifiedTreasury($doc,(string)$r->finance_treasury_account_id);
                if(DB::table('pur_v2_reimbursement_payouts')->where('request_id',$id)->exists()) throw new DomainException('Penggantian dana sudah dibayarkan.');
                $path=$proof->store('purchasing-v2/reimburse/'.$id.'/payout-'.(string)Str::ulid(),'local');
                if(!$path) throw new DomainException('Bukti pembayaran gagal disimpan.');
                $next=Rules::next((string)$doc->status,'RECORD_RELEASE',(string)$doc->category_code);
                $event=$this->writeEvent($doc,$actor,'RECORD_RELEASE','APPROVED_FOR_PAYMENT',$next,$key,$fp,'',[
                    'bank_reference'=>$ref,'transfer_date'=>$on,'proof_sha256'=>$proofSha]);
                DB::table('pur_v2_reimbursement_payouts')->insert([
                    'id'=>(string)Str::ulid(),'request_id'=>$id,'company_code'=>(string)$doc->company_code,
                    'treasury_account_id'=>(string)$r->finance_treasury_account_id,'amount'=>(string)$r->total_paid,
                    'transferred_on'=>$on,'bank_reference'=>$ref,'proof_disk'=>'local','proof_path'=>$path,
                    'proof_sha256'=>$proofSha,'proof_mime'=>(string)$proof->getMimeType(),
                    'proof_name'=>substr((string)$proof->getClientOriginalName(),0,255),
                    'released_by_user_id'=>(string)$actor->getKey(),'release_event_id'=>(string)$event->getKey(),
                    'gl_status'=>'NOT_POSTED','gl_source_key'=>'PUR_V2:REIM:'.(string)$doc->id,
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
                $doc->closed_at=now();$doc->save();
            },3);
        }catch(Throwable $e){if($path) Storage::disk('local')->delete($path);throw $e;}
        // ERP_RA_V1_I20D: bank proof/payment is committed; stage GP reimbursement payment only.
        app(\App\Services\ErpRaV1\ErpRaV1I20dFinalDraftService::class)
            ->afterEvent((string) DB::table('pur_v2_requests')->where('id', $id)->value('company_code'),
                $id, 'REIMBURSE_PAYMENT', (string) $actor->getKey());
        return $this->show($actor,$id);
    }

    /** P09 transfer is performed by Finance Approver, before requester confirmation. */
    private function p09Transfer(User $actor,string $id,array $in,UploadedFile $proof):void
    {
        $this->enabled();[$version,$key]=$this->common($in);
        $ref=strtoupper(trim((string)($in['bank_reference']??'')));
        $date=$this->checkDate((string)($in['transferred_on']??''));
        $accountId=(string)($in['treasury_account_id']??'');
        if(($in['payee_verified']??false)!==true) throw new DomainException('Finance Approver wajib memeriksa invoice, pembayaran pribadi dan rekening penerima.');
        if(strlen($ref)<5||strlen($ref)>120||!preg_match('/^[A-Z0-9._\/-]+$/D',$ref)) throw new DomainException('Referensi transfer tidak valid.');
        if($accountId==='') throw new DomainException('Pilih rekening sumber dana.');
        $sha=hash_file('sha256',$proof->getRealPath());
        $fp=self::fp(['P09_TRANSFER',$id,$ref,$date,$accountId,$sha,(string)$actor->getKey(),true]);
        $stored=null;
        try{
            DB::transaction(function()use($actor,$id,$in,$proof,$version,$key,$ref,$date,$accountId,$sha,$fp,&$stored):void {
                $doc=$this->locked($id);if(!$this->p09($doc)) throw new DomainException('Hanya alur Reimburse baru.');
                $this->matrix->assertCanView($doc,$actor);
                $this->matrix->authorize($doc,'APPROVER_APPROVE',(string)$actor->getKey());
                $this->matrix->authorize($doc,'RECORD_RELEASE',(string)$actor->getKey());
                if($this->replay($doc,$actor,$key,$fp)) return;
                $this->version($doc,$version);
                if($doc->status!=='REIMBURSE_AWAITING_TRANSFER') throw new DomainException('Pencairan bukan tahap aktif.');
                $task=$this->task($doc,'REIMBURSE_P09_TRANSFER');
                if($task->assigned_user_id && (string)$task->assigned_user_id!==(string)$actor->getKey()) throw new AuthorizationException('Task bukan milik akun ini.');
                $bank=$this->verifiedTreasury($doc,$accountId);
                $r=DB::table('pur_v2_reimbursements')->where('request_id',$id)->lockForUpdate()->first();
                if(!$r||DB::table('pur_v2_reimbursement_payouts')->where('request_id',$id)->exists()) throw new DomainException('Transfer sudah tercatat.');
                $stored=$proof->store('purchasing-v2/reimburse/'.$id.'/p09-transfer-'.(string)Str::ulid(),'local');
                if(!$stored) throw new DomainException('Bukti transfer gagal disimpan.');
                $task->forceFill(['status'=>'APPROVED','decision'=>'APPROVE','decided_by_user_id'=>(string)$actor->getKey(),
                    'actor_snapshot'=>$this->actorSnapshot($actor),'decided_at'=>now()])->save();
                $to=Rules::nextP09((string)$doc->status,'TRANSFER');
                $event=$this->writeEvent($doc,$actor,'REIMBURSE_P09_TRANSFER','REIMBURSE_AWAITING_TRANSFER',$to,$key,$fp,'',[
                    'reference'=>$ref,'date'=>$date,'treasury_code'=>(string)$bank->code,'proof_sha256'=>$sha]);
                DB::table('pur_v2_reimbursement_payouts')->insert([
                    'id'=>(string)Str::ulid(),'request_id'=>$id,'company_code'=>(string)$doc->company_code,
                    'treasury_account_id'=>$accountId,'amount'=>(string)$r->total_paid,'transferred_on'=>$date,
                    'bank_reference'=>$ref,'proof_disk'=>'local','proof_path'=>$stored,'proof_sha256'=>$sha,
                    'proof_mime'=>(string)$proof->getMimeType(),'proof_name'=>substr((string)$proof->getClientOriginalName(),0,255),
                    'released_by_user_id'=>(string)$actor->getKey(),'release_event_id'=>(string)$event->id,
                    'gl_status'=>'NOT_POSTED','gl_source_key'=>'PUR_V2:REIM:'.(string)$doc->id,
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
                DB::table('pur_v2_reimbursements')->where('request_id',$id)->update([
                    'finance_treasury_account_id'=>$accountId,'finance_approver_user_id'=>(string)$actor->getKey(),
                    'updated_at'=>now(),
                ]);
            },3);
        }catch(Throwable $e){if($stored)Storage::disk('local')->delete($stored);throw $e;}
        // P09 deliberately does not invoke any Finance Posting/GL callbacks.
    }

    public function p09Confirm(User $actor,string $id,array $in):array
    {
        $this->enabled();[$version,$key]=$this->common($in);
        if(($in['received']??false)!==true) throw new DomainException('Konfirmasi penerimaan dana wajib dicentang.');
        $fp=self::fp(['P09_CONFIRM',$id,(string)$actor->getKey()]);
        DB::transaction(function()use($actor,$id,$version,$key,$fp):void {
            $doc=$this->locked($id);$this->own($doc,$actor);
            if(!$this->p09($doc)) throw new DomainException('Bukan Reimburse P09.');
            $this->matrix->authorize($doc,'SUBMIT',(string)$actor->getKey());
            if($this->replay($doc,$actor,$key,$fp)) return;
            $this->version($doc,$version);
            if($doc->status!=='REIMBURSE_AWAITING_CONFIRMATION') throw new DomainException('Tahap konfirmasi belum aktif.');
            $p=$this->p09Payout($doc);
            $this->writeEvent($doc,$actor,'REIMBURSE_P09_CONFIRM',(string)$doc->status,
                Rules::nextP09((string)$doc->status,'CONFIRM'),$key,$fp,'',[
                    'transfer_reference'=>(string)$p->bank_reference,'proof_sha256'=>(string)$p->proof_sha256]);
            $this->newTask($doc,'REIMBURSE_P09_REVIEW','FINANCE','REVIEWER');
        },3);
        return $this->show($actor,$id);
    }

    public function p09Resubmit(User $actor,string $id,array $in):array
    {
        $this->enabled();[$version,$key]=$this->common($in);
        $fp=self::fp(['P09_RESUBMIT',$id,(string)$actor->getKey()]);
        DB::transaction(function()use($actor,$id,$version,$key,$fp):void {
            $doc=$this->locked($id);$this->own($doc,$actor);
            if(!$this->p09($doc)) throw new DomainException('Bukan Reimburse P09.');
            $this->matrix->authorize($doc,'SUBMIT',(string)$actor->getKey());
            if($this->replay($doc,$actor,$key,$fp)) return;
            $this->version($doc,$version);
            if($doc->status!=='REIMBURSE_CORRECTION') throw new DomainException('Koreksi Reimburse belum dibuka.');
            $last=FundRequestV2Event::query()->where('request_id',$id)->where('action_code','REIMBURSE_P09_REVIEW_REJECT')
                ->orderByDesc('sequence_no')->firstOrFail();
            $uploaded=FundRequestV2Event::query()->where('request_id',$id)
                ->where('sequence_no','>',$last->sequence_no)->where('action_code','UPLOAD_REIMBURSE')->get()
                ->contains(fn($event)=>(string)($event->metadata['kind']??'')==='SUPPORT');
            if(!$uploaded) throw new DomainException('Unggah dokumen pendukung koreksi terbaru.');
            $this->p09Payout($doc);
            $this->writeEvent($doc,$actor,'REIMBURSE_P09_RESUBMIT',(string)$doc->status,
                Rules::nextP09((string)$doc->status,'RESUBMIT'),$key,$fp,'',[]);
            $this->newTask($doc,'REIMBURSE_P09_REVIEW','FINANCE','REVIEWER');
        },3);
        return $this->show($actor,$id);
    }

    private function p09Decide(User $actor,string $id,string $role,array $in):void
    {
        $this->enabled();[$version,$key]=$this->common($in);
        $decision=strtoupper((string)($in['decision']??''));
        $reason=trim((string)($in['reason']??''));
        if(!in_array($decision,['APPROVE','REJECT'],true)||strlen($reason)>2000
            ||($decision==='REJECT'&&strlen($reason)<5)) throw new DomainException('Keputusan atau alasan penolakan tidak valid.');
        $fp=self::fp(['P09_DECISION',$id,$role,$decision,$reason,(string)$actor->getKey(),(bool)($in['payee_verified']??false)]);
        DB::transaction(function()use($actor,$id,$role,$decision,$reason,$version,$key,$fp,$in):void {
            $doc=$this->locked($id);
            if(!$this->p09($doc)) throw new DomainException('Bukan Reimburse P09.');
            $this->matrix->assertCanView($doc,$actor);
            if($this->replay($doc,$actor,$key,$fp))return;
            $status=(string)$doc->status;
            if($status==='REIMBURSE_AWAITING_TRANSFER'&&$role==='APPROVER'&&$decision==='REJECT') {
                $action='APPROVER_REJECT';$step='REIMBURSE_P09_TRANSFER';$transition='REJECT';
                $event='REIMBURSE_P09_TRANSFER_REJECT';
            }elseif($status==='REIMBURSE_FINAL_REVIEW'&&$role==='REVIEWER'){
                $action=$decision==='APPROVE'?'FINAL_REVIEWER_APPROVE':'FINAL_REVIEWER_RETURN';
                $step='REIMBURSE_P09_REVIEW';$transition=$decision;
                $event=$decision==='APPROVE'?'REIMBURSE_P09_REVIEW_APPROVE':'REIMBURSE_P09_REVIEW_REJECT';
            }elseif($status==='REIMBURSE_FINAL_APPROVAL'&&$role==='APPROVER'){
                $action=$decision==='APPROVE'?'FINAL_APPROVER_APPROVE':'FINAL_APPROVER_REJECT';
                $step='REIMBURSE_P09_FINAL';$transition=$decision;
                $event=$decision==='APPROVE'?'REIMBURSE_P09_COMPLETE':'REIMBURSE_P09_FINAL_REJECT';
            }else throw new DomainException('Keputusan tidak sesuai tahap Reimburse.');
            $this->matrix->authorize($doc,$action,(string)$actor->getKey());
            $this->version($doc,$version);
            $task=$this->task($doc,$step);
            if($task->assigned_user_id&&(string)$task->assigned_user_id!==(string)$actor->getKey())
                throw new AuthorizationException('Task bukan milik akun ini.');
            $context=(array)($doc->context_snapshot??[]);
            $p09=(array)($context['p09']??[]);
            if($status==='REIMBURSE_FINAL_REVIEW'){
                if($decision==='APPROVE'){
                    if(($in['payee_verified']??false)!==true) throw new DomainException('Finance Reviewer wajib memverifikasi bukti dan nominal.');
                    $snapshot=$this->p09Snapshot($doc);
                    $p09['reviewer_id']=(string)$actor->getKey();
                    $p09['review_hash']=self::fp($snapshot);
                    $p09['reviewed_at']=now()->toIso8601String();
                }else{unset($p09['review_hash'],$p09['reviewer_id'],$p09['reviewed_at']);}
            }
            if($status==='REIMBURSE_FINAL_APPROVAL'&&$decision==='APPROVE'){
                if(($p09['reviewer_id']??'')===(string)$actor->getKey()||empty($p09['review_hash']))
                    throw new AuthorizationException('Persetujuan akhir memerlukan reviewer Finance yang berbeda.');
                $snapshot=$this->p09Snapshot($doc);
                if(!hash_equals((string)$p09['review_hash'],self::fp($snapshot)))
                    throw new DomainException('Bukti/nominal berubah sejak review Finance.');
                $p09['gr_number']=app(ErpFixPrI04DocumentNumberService::class)->next('GR','REIMBURSE',
                    (string)$doc->category_code,(string)$doc->source_chamber);
                $p09['receipt_snapshot']=$snapshot;
                $p09['receipt_hash']=self::fp($snapshot);
                $p09['completed_at']=now()->toIso8601String();
                $p09['approver_id']=(string)$actor->getKey();
            }
            $task->forceFill(['status'=>$decision==='APPROVE'?'APPROVED':'REJECTED','decision'=>$decision,
                'decision_reason'=>$reason?:null,'decided_by_user_id'=>(string)$actor->getKey(),
                'actor_snapshot'=>$this->actorSnapshot($actor),'decided_at'=>now()])->save();
            $next=Rules::nextP09($status,$transition);
            $this->writeEvent($doc,$actor,$event,$status,$next,$key,$fp,$reason,
                $decision==='APPROVE'&&$status==='REIMBURSE_FINAL_APPROVAL'?['gr_number'=>$p09['gr_number'],'receipt_hash'=>$p09['receipt_hash']]:[]);
            $context['p09']=$p09;$doc->context_snapshot=$context;
            if($next==='COMPLETE'){$doc->closed_at=now();
                DB::table('pur_v2_reimbursements')->where('request_id',$id)->update(['approved_at'=>now(),'updated_at'=>now()]);}
            $doc->save();
            if($next==='REIMBURSE_FINAL_APPROVAL')$this->newTask($doc,'REIMBURSE_P09_FINAL','FINANCE','APPROVER');
            elseif($next==='REIMBURSE_FINAL_REVIEW')$this->newTask($doc,'REIMBURSE_P09_REVIEW','FINANCE','REVIEWER');
        },3);
    }

    /** Immutable receipt source: never expose draft, failed integrity, or another PT's file. */
    public function p09Receipt(User $actor,string $id):array
    {
        $this->enabled();$doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->matrix->assertCanView($doc,$actor);
        if(!$this->p09($doc)||$doc->status!=='COMPLETE') throw new DomainException('Bukti akhir Reimburse belum terbit.');
        $p09=(array)(($doc->context_snapshot??[])['p09']??[]);
        $snapshot=$this->p09Snapshot($doc);
        $completion=FundRequestV2Event::query()->where('request_id',$id)
            ->where('action_code','REIMBURSE_P09_COMPLETE')->where('to_status','COMPLETE')->first();
        if(empty($p09['gr_number'])||!is_array($p09['receipt_snapshot']??null)
            ||!hash_equals((string)($p09['receipt_hash']??''),self::fp($snapshot))
            ||!hash_equals((string)$p09['receipt_hash'],self::fp($p09['receipt_snapshot']))
            ||!$completion ||(string)($completion->metadata['receipt_hash']??'')!==(string)$p09['receipt_hash']
            ||(string)($completion->metadata['gr_number']??'')!==(string)$p09['gr_number'])
            throw new DomainException('Integritas dokumen akhir Reimburse tidak sesuai.');
        return ['number'=>(string)$p09['gr_number'],'type'=>'REIMBURSE_RECEIPT',
            'company_code'=>(string)$doc->company_code,'request_number'=>(string)$doc->request_number,
            'completed_on'=>substr((string)$p09['completed_at'],0,10),'snapshot'=>$snapshot,
            'snapshot_sha256'=>(string)$p09['receipt_hash'],'note'=>'Transfer telah dikonfirmasi requester, diverifikasi Finance Reviewer, dan disetujui Finance Approver.'];
    }

    private function p09Snapshot(FundRequestV2 $doc):array
    {
        $id=(string)$doc->id;
        $r=DB::table('pur_v2_reimbursements')->where('request_id',$id)->first();
        if(!$r) throw new DomainException('Data reimburse hilang.');
        $p=$this->p09Payout($doc);
        if((string)$r->total_paid!==(string)$p->amount) throw new DomainException('Nominal pembayaran berbeda dari klaim.');
        $this->p09VerifyPrivateFile((string)$p->proof_disk,(string)$p->proof_path,(string)$p->proof_sha256);
        $docs=DB::table('pur_v2_reimbursement_documents')->where('request_id',$id)
            ->where('claim_revision',(int)$r->claim_revision)->orderBy('id')->get();
        if(!$docs->contains('kind','INVOICE')||!$docs->contains('kind','PERSONAL_PAYMENT'))
            throw new DomainException('Bukti realisasi belum lengkap.');
        foreach($docs as $d)$this->p09VerifyPrivateFile((string)$d->disk,(string)$d->path,(string)$d->sha256);
        $lines=DB::table('pur_v2_reimbursement_lines')->where('request_id',$id)->orderBy('line_no')->get();
        if($lines->isEmpty()) throw new DomainException('Rincian reimburse kosong.');
        return [
            'requester_name'=>(string)$doc->requester_name_snapshot,'category_code'=>(string)$doc->category_code,
            'payee_bank'=>(string)$r->payee_bank,'payee_name'=>(string)$r->payee_name,
            'payee_account_hash'=>(string)$r->payee_account_hash,'paid_by_requester_on'=>(string)$r->paid_by_requester_on,
            'claim_revision'=>(int)$r->claim_revision,'total_paid'=>(string)$r->total_paid,
            'bank_reference'=>(string)$p->bank_reference,'transferred_on'=>(string)$p->transferred_on,
            'treasury_account_id'=>(string)$p->treasury_account_id,'proof_sha256'=>(string)$p->proof_sha256,
            'lines'=>$lines->map(fn($l)=>['no'=>(int)$l->line_no,'name'=>(string)$l->item_name,
                'qty'=>(string)$l->qty,'uom'=>(string)$l->uom,'amount'=>(string)$l->paid_total])->all(),
            'documents'=>$docs->map(fn($d)=>['id'=>(string)$d->id,'type'=>(string)$d->kind,
                'name'=>(string)$d->original_name,'sha256'=>(string)$d->sha256])->all(),
        ];
    }

    private function p09Payout(FundRequestV2 $doc):object
    {
        $p=DB::table('pur_v2_reimbursement_payouts')->where('request_id',(string)$doc->id)->first();
        if(!$p)throw new DomainException('Bukti transfer Finance belum tersedia.');
        return $p;
    }

    private function p09VerifyPrivateFile(string $disk,string $path,string $expectedSha):void
    {
        if($disk!=='local'||!Storage::disk('local')->exists($path))
            throw new DomainException('Dokumen privat Reimburse tidak tersedia.');
        $actual=hash_file('sha256',Storage::disk('local')->path($path));
        if(!$actual||!hash_equals($expectedSha,$actual))
            throw new DomainException('Integritas dokumen Reimburse tidak sesuai.');
    }

    private function p09(FundRequestV2 $doc):bool
    {
        return (string)$doc->mode==='REIMBURSE'&&(($doc->context_snapshot??[])['reimburse_flow']??'')==='P09';
    }

    public function queue(User $actor,string $role,?string $company=null,?string $chamber=null):array
    {
        $this->enabled();$role=strtoupper($role);
        $allowed=['REQUESTER'=>null,'EXECUTIVE'=>'EXECUTIVE_APPROVE','GA'=>'GA_SUBMIT',
            'REVIEWER'=>'REVIEWER_APPROVE','APPROVER'=>'APPROVER_APPROVE','RELEASE'=>'RECORD_RELEASE'];
        if(!array_key_exists($role,$allowed)) throw new DomainException('Role antrean tidak tersedia.');
        $statuses=['EXECUTIVE'=>['SUBMITTED'],'GA'=>['GA_REVIEW'],
            'REVIEWER'=>['FINANCE_REVIEW','REIMBURSE_FINAL_REVIEW'],
            'APPROVER'=>['FINANCE_APPROVAL','REIMBURSE_AWAITING_TRANSFER','REIMBURSE_FINAL_APPROVAL'],
            'RELEASE'=>['APPROVED_FOR_PAYMENT']];
        $query=FundRequestV2::query()->where('mode','REIMBURSE');
        if($role==='REQUESTER') $query->where('requester_user_id',(string)$actor->getKey());
        else $query->whereIn('status',$statuses[$role]);
        $allowSelf = app(FundRequestV2V7I03DataScopeService::class)->isAdmin($actor)
            && (bool) config('erp_v11_i02.admin_self_approval_enabled', false);
        if($role==='EXECUTIVE') {
            $pairs = app(FundRequestV2V7I05ChamberApprovalGate::class)->candidatePairs($actor, false);
            if ($pairs->isEmpty()) return ['items'=>[], 'has_more'=>false, 'scan_truncated'=>false];
            if (!$allowSelf) $query->where('requester_user_id','<>',(string)$actor->getKey());
            $query->whereHas('approvalTasks',static fn($t)=>$t->where('step_code','REIMBURSE_EXECUTIVE')->where('status','PENDING'))
                ->where(static function($q)use($pairs):void {
                    foreach($pairs as $pair) $q->orWhere(static fn($pairQuery)=>$pairQuery
                        ->where('company_code',(string)$pair->company_code)
                        ->where('source_chamber',(string)$pair->chamber_code));
                });
        }
        if($company){if(!in_array($company,['BKJB','MDMF','APB'],true)) throw new DomainException('PT tidak valid.');$query->where('company_code',$company);}
        // I05: optional UI filter only. Each row STILL passes server-side Matrix and PT scope.
        if($chamber){
            if(!in_array($chamber,['OPERASIONAL','HUMAN_RESOURCE','GENERAL_AFFAIR','FINANCE','PURCHASING','BRAND','EXECUTIVE','WAREHOUSE'],true))
                throw new DomainException('Filter chamber tidak valid.');
            $query->where('source_chamber',$chamber);
        }
        $max=max(20,min(300,(int)config('purchasing_v2_i16.queue_scan_limit',300)));
        $scanCeiling=max($max,min(3000,(int)config('purchasing_v2_i16.queue_authorized_scan_ceiling',3000)));
        $batchSize=min(150,$max);
        $offset=0; $scanned=0; $items=[]; $hasMore=false; $truncated=false;
        if($role==='EXECUTIVE') {
            $query->with(['approvalTasks'=>static fn($task)=>$task
                ->where('step_code','REIMBURSE_EXECUTIVE')->where('status','PENDING')]);
        }
        do {
            $remaining=$scanCeiling-$scanned;
            if($remaining<=0)break;
            $batch=(clone $query)->orderByDesc('updated_at')->orderByDesc('id')
                ->skip($offset)->take(min($batchSize,$remaining))->get();
            if($batch->isEmpty())break;
            $offset+=$batch->count(); $scanned+=$batch->count();
            foreach($batch as $doc){
            try {
                $this->matrix->assertCanView($doc,$actor);
                // I05: View permits an Executive to inspect a reimbursement; Process is
                // checked separately for can_decide and again inside locked POST.
                if($role!=='REQUESTER' && $role!=='EXECUTIVE')
                    $this->matrix->authorize($doc,$allowed[$role],(string)$actor->getKey());
                if(!$this->p09($doc) && in_array($role,['GA','REVIEWER','APPROVER'],true)
                    && !app(FundRequestV2V7I07FinanceProofService::class)->inspect($doc,(string)$doc->status,(string)$actor->getKey())['ready']) continue;
                if($role==='EXECUTIVE'){
                    $tasks=$doc->approvalTasks;
                    if (QueueContract::pendingForActor($doc,$tasks,(string)$actor->getKey(),$allowSelf) === null) continue;
                }
                if(count($items)===$max){$hasMore=true;break 2;}
                $item=$this->summary($doc);
                if($role==='EXECUTIVE')
                    $item['can_decide']=$this->can($doc,$actor,'EXECUTIVE_APPROVE');
                $items[]=$item;
            }catch(AuthorizationException|DomainException){}
            }
            if($batch->count()<$batchSize)break;
        }while($scanned<$scanCeiling);
        if(!$hasMore && $scanned >= $scanCeiling) {
            $truncated=(clone $query)->skip($offset)->exists();
            $hasMore=$truncated;
        }
        return ['items'=>$items,'has_more'=>$hasMore,'scan_truncated'=>$truncated];
    }

    public function show(User $actor,string $id):array
    {
        $this->enabled();$doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->matrix->assertCanView($doc,$actor);
        if($doc->mode!=='REIMBURSE') throw new DomainException('Dokumen bukan Reimburse.');
        $r=DB::table('pur_v2_reimbursements')->where('request_id',$id)->first();
        if(!$r) throw new DomainException('Data Reimburse tidak ditemukan.');
        $actorId=(string)$actor->getKey();
        $stageProof = in_array((string)$doc->status,['GA_REVIEW','FINANCE_REVIEW','FINANCE_APPROVAL'],true)
            ? app(FundRequestV2V7I07FinanceProofService::class)->inspect($doc,(string)$doc->status,$actorId)
            : ['ready'=>false,'path'=>'','reason'=>'Bukan tahap Finance/GA aktif.'];
        $finance=$this->can($doc,$actor,'REVIEWER_APPROVE')||$this->can($doc,$actor,'APPROVER_APPROVE')||$this->can($doc,$actor,'RECORD_RELEASE');
        $p09=$this->p09($doc);
        $p09Context=(array)(($doc->context_snapshot??[])['p09']??[]);
        $full=$finance || (string)$doc->requester_user_id===(string)$actor->getKey()
            ? Crypt::decryptString((string)$r->payee_account_encrypted) : null;
        $docs=DB::table('pur_v2_reimbursement_documents')->where('request_id',$id)->orderBy('created_at')->get();
        $payout=DB::table('pur_v2_reimbursement_payouts')->where('request_id',$id)->first();
        return [...$this->summary($doc),
            'requester'=>['name'=>(string)$doc->requester_name_snapshot,'nisj'=>(string)($doc->requester_nisj_snapshot??'')],
            'outlet_id'=>$doc->outlet_id,
            'paid_by_requester_on'=>(string)$r->paid_by_requester_on,'purpose_note'=>(string)($r->purpose_note??''),
            'vendor_name'=>(string)($r->vendor_name??''),'payee_bank'=>(string)$r->payee_bank,
            'payee_name'=>(string)$r->payee_name,
            'payee_account_masked'=>'••••'.substr(Crypt::decryptString((string)$r->payee_account_encrypted),-4),
            'payee_account_number'=>$full,
            'lines'=>DB::table('pur_v2_reimbursement_lines')->where('request_id',$id)->orderBy('line_no')->get(['id','line_no','item_name','qty','uom','paid_unit_price','paid_total','notes'])->all(),
            'claim_revision'=>(int)$r->claim_revision,
            'documents'=>$docs->map(fn($d)=>['id'=>(string)$d->id,'kind'=>(string)$d->kind,'revision'=>(int)$d->claim_revision,'name'=>(string)$d->original_name,'bytes'=>(int)$d->bytes])->all(),
            'finance_review'=>$finance&&$r->finance_review_snapshot ? json_decode((string)$r->finance_review_snapshot,true):null,
            'handoff'=>$stageProof,
            'accounts'=>$finance&&($doc->status==='FINANCE_REVIEW'||($p09&&$doc->status==='REIMBURSE_AWAITING_TRANSFER'))?$this->accounts($doc):[],
            'flow_version'=>$p09?'P09':'LEGACY',
            'gr_number'=>$p09?(string)($p09Context['gr_number']??''):null,
            'payout'=>$payout?['amount'=>(string)$payout->amount,'transferred_on'=>(string)$payout->transferred_on,
                'bank_reference'=>(string)$payout->bank_reference,'gl_status'=>(string)$payout->gl_status]:null,
            'timeline'=>FundRequestV2Event::query()->where('request_id',$id)->orderBy('sequence_no')->get()->map(
                fn($e)=>['action'=>(string)$e->action_code,'status'=>(string)$e->to_status,
                    'reason'=>(string)($e->reason??''),'actor'=>(array)($e->actor_snapshot??[]),
                    'at'=>$e->occurred_at?->toIso8601String()])->all(),
            'can'=>[
                'edit'=>$doc->status==='DRAFT'&&$actorId===(string)$doc->requester_user_id,
                'submit'=>$doc->status==='DRAFT'&&$actorId===(string)$doc->requester_user_id,
                'reopen'=>in_array((string)$doc->status,$p09?['REJECTED_BY_APPROVER']:['REJECTED_BY_EXECUTIVE','REJECTED_BY_GA','REJECTED_BY_REVIEWER'],true)&&$actorId===(string)$doc->requester_user_id,
                // I05: detail can_decide matches the actor-bound pending task
                // used by the I16 queue and the locked decision transaction.
                'executive'=>$this->canExecutiveReimburse($doc,$actor),
                'ga'=>$doc->status==='GA_REVIEW'&&$stageProof['ready']&&$this->can($doc,$actor,'GA_SUBMIT'),
                'reviewer'=>($p09?$doc->status==='REIMBURSE_FINAL_REVIEW'&&$this->can($doc,$actor,'FINAL_REVIEWER_APPROVE'):
                    $doc->status==='FINANCE_REVIEW'&&$stageProof['ready']&&$this->can($doc,$actor,'REVIEWER_APPROVE')),
                'approver'=>($p09?$doc->status==='REIMBURSE_FINAL_APPROVAL'&&$this->can($doc,$actor,'FINAL_APPROVER_APPROVE'):
                    $doc->status==='FINANCE_APPROVAL'&&$stageProof['ready']&&$this->can($doc,$actor,'APPROVER_APPROVE')),
                'p09_transfer'=>$p09&&$doc->status==='REIMBURSE_AWAITING_TRANSFER'
                    &&$this->can($doc,$actor,'APPROVER_APPROVE')&&$this->can($doc,$actor,'RECORD_RELEASE'),
                'p09_transfer_reject'=>$p09&&$doc->status==='REIMBURSE_AWAITING_TRANSFER'&&$this->can($doc,$actor,'APPROVER_REJECT'),
                'p09_confirm'=>$p09&&$doc->status==='REIMBURSE_AWAITING_CONFIRMATION'&&$actorId===(string)$doc->requester_user_id,
                'p09_resubmit'=>$p09&&$doc->status==='REIMBURSE_CORRECTION'&&$actorId===(string)$doc->requester_user_id,
                'p09_receipt'=>$p09&&$doc->status==='COMPLETE'&&!empty($p09Context['gr_number']),
                'release'=>!$p09&&$doc->status==='APPROVED_FOR_PAYMENT'&&$this->can($doc,$actor,'RECORD_RELEASE')
                    && app(ErpV8I07PayoutEvidenceService::class)->inspect($doc)['ready'],
            ],
        ];
    }

    public function document(User $actor,string $id,string $documentId):array
    {
        $this->enabled();$doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->matrix->assertCanView($doc,$actor);
        if($doc->mode!=='REIMBURSE') throw new DomainException('Dokumen bukan Reimburse.');
        if($documentId==='payout'){
            $p=DB::table('pur_v2_reimbursement_payouts')->where('request_id',$id)->first();
            if(!$p) throw new DomainException('Bukti reimbursement belum tersedia.');
            return ['disk'=>(string)$p->proof_disk,'path'=>(string)$p->proof_path,'name'=>(string)$p->proof_name];
        }
        $d=DB::table('pur_v2_reimbursement_documents')->where('request_id',$id)->where('id',$documentId)->first();
        if(!$d) throw new DomainException('Dokumen tidak ditemukan.');
        return ['disk'=>(string)$d->disk,'path'=>(string)$d->path,'name'=>(string)$d->original_name];
    }

    private function normalize(array $in):array
    {
        $category=strtoupper((string)($in['category_code']??''));
        if(!in_array($category,Rules::CATEGORIES,true)) throw new DomainException('Kategori reimburse tidak dikenal.');
        $company=strtoupper(trim((string)($in['company_code']??'')));
        $scope=strtoupper(trim((string)($in['scope_type']??'')));
        $outlet=$scope==='OUTLET'?trim((string)($in['outlet_id']??'')):null;
        if(!in_array($company,['BKJB','MDMF','APB'],true)||!in_array($scope,['COMPANY','OUTLET'],true)||($scope==='OUTLET'&&!$outlet)) throw new DomainException('Scope perusahaan/outlet tidak valid.');
        $bank=trim((string)($in['payee_bank']??''));$name=trim((string)($in['payee_name']??''));
        $number=preg_replace('/\s+/', '',trim((string)($in['payee_account_number']??'')));
        if(strlen($bank)<2||strlen($bank)>120||strlen($name)<3||strlen($name)>180
            ||!preg_match('/^[0-9]{6,30}$/D',$number)) throw new DomainException('Rekening penerima reimburse tidak valid.');
        $paidDate=$this->checkDate((string)($in['paid_by_requester_on']??''));
        $purpose=trim((string)($in['purpose_note']??''));
        if(strlen($purpose)>2000) throw new DomainException('Catatan maksimal 2000 karakter.');
        $lines=Rules::lines((array)($in['lines']??[]));
        return ['category'=>$category,'company_code'=>$company,'scope_type'=>$scope,'outlet_id'=>$outlet,
            'payee_bank'=>$bank,'payee_name'=>$name,'payee_account_number'=>$number,
            'paid_by_requester_on'=>$paidDate,'purpose_note'=>$purpose,'lines'=>$lines['lines'],'total'=>$lines['total']];
    }
    private function saveReimbursement(string $id,array $d,bool $create):void
    {
        $payload=['total_paid'=>$d['total'],'payee_bank'=>$d['payee_bank'],'payee_name'=>$d['payee_name'],
            'payee_account_encrypted'=>Crypt::encryptString($d['payee_account_number']),
            'payee_account_hash'=>hash('sha256',$d['payee_account_number']),
            'paid_by_requester_on'=>$d['paid_by_requester_on'],'purpose_note'=>$d['purpose_note'],'updated_at'=>now()];
        if($create){$payload['request_id']=$id;$payload['created_at']=now();DB::table('pur_v2_reimbursements')->insert($payload);}
        else DB::table('pur_v2_reimbursements')->where('request_id',$id)->update($payload);
        DB::table('pur_v2_reimbursement_lines')->where('request_id',$id)->delete();
        foreach($d['lines'] as $line){
            DB::table('pur_v2_reimbursement_lines')->insert([...$line,'id'=>(string)Str::ulid(),
                'request_id'=>$id,'created_at'=>now(),'updated_at'=>now()]);
        }
    }
    private function assertLauncherScope(User $actor,string $slug,array $data):void
    {
        $ctx=$this->launcher->resolve($actor,$slug);
        $company=collect((array)$ctx['companies'])->firstWhere('code',$data['company_code']);
        if(!$company||empty($company['can_create'])) throw new AuthorizationException('PT tidak diizinkan membuat Reimburse.');
        if(!empty($ctx['scope_locked'])&&$data['scope_type']!=='COMPANY') throw new AuthorizationException('Scope chamber wajib PT.');
        if($data['scope_type']==='OUTLET'){
            $outlet=collect((array)($company['outlets']??[]))->firstWhere('id',$data['outlet_id']);
            if(!$outlet||empty($outlet['can_create'])) throw new AuthorizationException('Outlet tidak diizinkan.');
        }
        $this->matrix->assertCanCreate($actor,(string)$ctx['source_chamber'],$data['company_code'],
            $data['scope_type'],$data['outlet_id']);
    }
    private function checkedDoc(FundRequestV2 $doc):void
    {
        if($doc->mode!=='REIMBURSE') throw new DomainException('Hanya mode Reimburse.');
    }
    private function locked(string $id):FundRequestV2
    {
        $doc=FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();$this->checkedDoc($doc);return $doc;
    }
    private function own(FundRequestV2 $doc,User $actor):void
    {
        $this->matrix->assertCanView($doc,$actor);
        if((string)$doc->requester_user_id!==(string)$actor->getKey()) throw new AuthorizationException('Hanya requester asli.');
        $this->matrix->assertCanCreate($actor,(string)$doc->source_chamber,(string)$doc->company_code,
            (string)$doc->scope_type,$doc->outlet_id?(string)$doc->outlet_id:null);
    }
    private function task(FundRequestV2 $doc,string $step):FundRequestV2ApprovalTask
    {
        $rows=FundRequestV2ApprovalTask::query()->where('request_id',$doc->id)->where('step_code',$step)
            ->where('status','PENDING')->lockForUpdate()->get();
        if($rows->count()!==1) throw new DomainException('Task approval hilang/ambigu.');
        if($step==='REIMBURSE_EXECUTIVE'){
            \App\Domain\PurchasingV2\FundRequestV2V7I04ExecutiveTaskContract::assertPending($doc,$rows);
        }
        return $rows->first();
    }
    private function newTask(FundRequestV2 $doc,string $step,string $role,?string $level):void
    {
        $n=(int)FundRequestV2ApprovalTask::query()->where('request_id',$doc->id)->where('step_code',$step)->max('round_no')+1;
        if($n>65535) throw new DomainException('Maksimum revisi approval tercapai.');
        $isExecutive=$step==='REIMBURSE_EXECUTIVE';
        if($isExecutive && FundRequestV2ApprovalTask::query()->where('request_id',$doc->id)
            ->where('step_code',$step)->where('status','PENDING')->exists()) {
            throw new DomainException('Task Executive reimburse aktif sudah ada.');
        }
        $executiveAssignment=$isExecutive
            ? \App\Domain\PurchasingV2\FundRequestV2V7I04ExecutiveTaskContract::assignment($doc) : null;
        $task=new FundRequestV2ApprovalTask();$task->forceFill([
            'request_id'=>$doc->id,'step_code'=>$step,'round_no'=>$n,'status'=>'PENDING',
            'assigned_role'=>$isExecutive?$executiveAssignment['assigned_role']:$role,
            'assigned_access_level'=>$isExecutive?$executiveAssignment['assigned_access_level']:$level,
            'metadata'=>$isExecutive?$executiveAssignment['metadata']:
                ['mode'=>'REIMBURSE','company_code'=>$doc->company_code,'chamber'=>$doc->source_chamber],
        ])->save();
    }
    private function writeEvent(FundRequestV2 $doc,User $actor,string $action,string $from,string $to,
        string $key,string $fp,string $reason,array $meta):FundRequestV2Event
    {
        $seq=$from==='NONE'?0:((int)$doc->lock_version+1);
        if($from!=='NONE'){
            $doc->forceFill(['status'=>$to,'lock_version'=>$seq,'status_changed_at'=>now()])->save();
        }
        $event=new FundRequestV2Event();$event->forceFill([
            'request_id'=>$doc->id,'sequence_no'=>$seq,'action_code'=>$action,
            'from_status'=>$from,'to_status'=>$to,'actor_user_id'=>(string)$actor->getKey(),
            'actor_snapshot'=>$this->actorSnapshot($actor),'reason'=>$reason?:null,
            'idempotency_key'=>$key,'operation_fingerprint'=>$fp,'metadata'=>$meta,
            'occurred_at'=>now(),
        ])->save();
        return $event;
    }
    private function actorSnapshot(User $actor):array{return ['user_id'=>(string)$actor->getKey(),'name'=>(string)($actor->name??'')];}
    private function replay(FundRequestV2 $doc,User $actor,string $key,string $fp):bool
    {
        $old=FundRequestV2Event::query()->where('request_id',$doc->id)->where('idempotency_key',$key)->first();
        if(!$old)return false;
        if(!hash_equals((string)$old->operation_fingerprint,$fp)||(string)$old->actor_user_id!==(string)$actor->getKey()) throw new DomainException('Idempotency key telah digunakan untuk operasi lain.');
        return true;
    }
    private function version(FundRequestV2 $doc,int $version):void
    {
        if($version<0||(int)$doc->lock_version!==$version) throw new DomainException('Versi reimburse berubah, muat ulang.');
    }
    private function common(array $input):array
    {
        $v=$input['expected_version']??null;
        if(!is_numeric($v)||!preg_match('/^[0-9]{1,10}$/D',(string)$v)) throw new DomainException('Versi tidak valid.');
        return [(int)$v,$this->key((string)($input['idempotency_key']??''))];
    }
    private function key(string $key):string
    {
        if(strlen($key)<8||strlen($key)>100||!preg_match('/^[A-Za-z0-9._:-]+$/D',$key)) throw new DomainException('Idempotency key tidak valid.');
        return $key;
    }
    private static function fp(array $data):string{return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));}
    private function checkDate(string $value):string
    {
        $day=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if(!$day||$day->format('Y-m-d')!==$value||$value>now('Asia/Makassar')->toDateString()) throw new DomainException('Tanggal harus valid dan tidak boleh di masa depan.');
        return $value;
    }
    private function checkPlanDate(string $value):string
    {
        $day=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if(!$day||$day->format('Y-m-d')!==$value||$value<now('Asia/Makassar')->subDays(30)->toDateString()
            ||$value>now('Asia/Makassar')->addYear()->toDateString()) {
            throw new DomainException('Tanggal rencana transfer tidak valid (maksimal setahun mendatang).');
        }
        return $value;
    }
    private function verifiedTreasury(FundRequestV2 $doc,string $id):object
    {
        if(!Schema::hasTable('finance_treasury_accounts')||!Schema::hasTable('finance_chart_of_accounts')) throw new DomainException('Master Finance Treasury belum siap.');
        $account=DB::table('finance_treasury_accounts as t')->join('finance_chart_of_accounts as c','c.id','=','t.finance_coa_id')
            ->where('t.id',$id)->where('t.company_code',(string)$doc->company_code)->where('t.is_active',true)
            ->where('t.account_type','BANK')->where('c.is_active',true)->where('c.is_postable',true)->where('c.is_header',false)
            ->first(['t.id','t.code','t.name','t.bank_name','t.account_number','t.finance_coa_id','c.code as coa_code']);
        if(!$account) throw new DomainException('Rekening sumber tidak aktif/tidak sesuai PT.');
        return $account;
    }
    private function accounts(FundRequestV2 $doc):array
    {
        if(!Schema::hasTable('finance_treasury_accounts')||!Schema::hasTable('finance_chart_of_accounts')) return [];
        return DB::table('finance_treasury_accounts as t')->join('finance_chart_of_accounts as c','c.id','=','t.finance_coa_id')
            ->where('t.company_code',(string)$doc->company_code)->where('t.is_active',true)->where('t.account_type','BANK')
            ->where('c.is_active',true)->where('c.is_postable',true)->where('c.is_header',false)
            ->orderBy('t.code')->limit(200)->get(['t.id','t.code','t.name','t.bank_name','t.account_number'])
            ->map(fn($a)=>['id'=>(string)$a->id,'code'=>(string)$a->code,'name'=>(string)$a->name,
                'bank_name'=>(string)($a->bank_name??''),'masked'=>$a->account_number?'••••'.substr((string)$a->account_number,-4):''])->all();
    }
    /** I05: no approval button unless the exact pending task is usable by this actor. */
    private function canExecutiveReimburse(FundRequestV2 $doc,User $actor):bool
    {
        if((string)$doc->mode!=='REIMBURSE'||(string)$doc->status!=='SUBMITTED') return false;
        $tasks=FundRequestV2ApprovalTask::query()->where('request_id',(string)$doc->id)
            ->where('step_code','REIMBURSE_EXECUTIVE')->where('status','PENDING')->get();
        $allowSelf = app(FundRequestV2V7I03DataScopeService::class)->isAdmin($actor)
            && (bool) config('erp_v11_i02.admin_self_approval_enabled', false);
        return QueueContract::pendingForActor($doc,$tasks,(string)$actor->getKey(),$allowSelf)!==null
            && $this->can($doc,$actor,'EXECUTIVE_APPROVE');
    }

    private function can(FundRequestV2 $doc,User $actor,string $action):bool
    {
        try{$this->matrix->authorize($doc,$action,(string)$actor->getKey());return true;}
        catch(AuthorizationException|DomainException){return false;}
    }
    private function summary(FundRequestV2 $doc):array
    {
        return ['id'=>(string)$doc->id,'request_number'=>(string)$doc->request_number,
            'mode'=>'REIMBURSE','category_code'=>(string)$doc->category_code,'status'=>(string)$doc->status,
            'lock_version'=>(int)$doc->lock_version,'company_code'=>(string)$doc->company_code,
            'source_chamber'=>(string)$doc->source_chamber,'scope_type'=>(string)$doc->scope_type,
            'requester_name'=>(string)$doc->requester_name_snapshot,
            'total'=>(string)(DB::table('pur_v2_reimbursements')->where('request_id',$doc->id)->value('total_paid')??'0.00')];
    }
    private function slug(string $chamber):string
    {
        return ['OPERASIONAL'=>'operasional','HUMAN_RESOURCE'=>'human-resource','FINANCE'=>'finance',
            'GENERAL_AFFAIR'=>'general-affair','PURCHASING'=>'purchasing','BRAND'=>'brand','EXECUTIVE'=>'executive'][$chamber]??'invalid';
    }
    private function enabled():void
    {
        if(config('purchasing_v2_i16.enabled')!==true) throw new DomainException('Reimburse belum diaktifkan.');
    }
}
