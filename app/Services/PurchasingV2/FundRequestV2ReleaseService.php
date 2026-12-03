<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2ReleaseContract as Contract;
use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\PurchasingV2\FundRequestV2Event;
use App\Models\User;
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Release of the initial PO advance only. No GL, AP settlement, stock or treasury mutation. */
final class FundRequestV2ReleaseService
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $access) {}

    public function queue(User $actor, ?string $company = null, ?string $chamber = null): array
    {
        $this->enabled();
        $company = strtoupper(trim((string) $company));
        $chamber = strtoupper(trim((string) $chamber));
        if ($company !== '' && !in_array($company, ['BKJB','MDMF','APB'], true)) throw new DomainException('PT tidak valid.');
        if ($chamber !== '' && !isset(Catalog::CHAMBERS[$chamber])) throw new DomainException('Chamber tidak valid.');
        // ERP_RA_V1_I08_QUEUE: fast Spatie precheck only; mayRelease() enforces Matrix+Spatie+PT per PO.
        if (!$actor->can('purchasing_v2.finance.release.view')
            || !$actor->can('purchasing_v2.finance.release.process')) return ['items'=>[], 'has_more'=>false];
        $query = FundRequestV2::query()->where('mode','PENGAJUAN')->where('status','PO_ISSUED')
            ->whereHas('events', fn ($q) => $q->where('action_code','APPROVER_APPROVE'));
        if ($company !== '') $query->where('company_code',$company);
        if ($chamber !== '') $query->where('source_chamber',$chamber);
        $limit = max(20, min(400, (int)config('purchasing_v2_i09.queue_scan_limit',400)));
        $rows = $query->orderBy('status_changed_at')->orderBy('id')->limit($limit+1)->get();
        $items = [];
        foreach ($rows->take($limit) as $row) {
            if ($this->mayRelease($actor,$row)) $items[] = $this->summary($row);
        }
        return ['items'=>$items, 'has_more'=>$items !== [] && $rows->count()>$limit]; // ERP_RA_V1_I08_QUEUE_SCOPE
    }

    public function show(User $actor, string $id): array
    {
        $this->enabled();
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access->assertFinanceReleaseGlobal($doc,$actor); // ERP_RA_V1_I18A_GLOBAL_FINANCE_RELEASE
        $po=DB::table('pur_v2_purchase_orders')->where('request_id',$id)->first();
        if (!$po) throw new DomainException('PO belum diterbitkan.');
        $snapshot=json_decode((string)$po->review_snapshot,true);
        $account = is_array($snapshot) ? ($snapshot['funding_account'] ?? []) : [];
        $release=DB::table('pur_v2_disbursements')->where('request_id',$id)->first();
        // I12: selected transfer bank gets a fresh BankGate recheck during locked RECORD_RELEASE.
        // ERP_RA_V1_I18C_HF04_ADVANCE_BANK_CHOICE: review snapshot bank is immutable history, not the only selectable payment source.
        // ERP_RA_V1_I18C_HF04_ADVANCE_BANK_CHOICE: transfer bank options use the same verified V11 treasury master.
        $banks=$this->transferBankOptions((string)$doc->company_code, $account);
        $payout=app(ErpV8I07PayoutEvidenceService::class)->inspect($doc);
        $waiting=$doc->status==='PO_ISSUED' && !$release;
        $blocker=!$waiting ? ($release ? 'Transfer PO ini sudah tercatat.' : 'PO belum pada tahap siap transfer.')
            : (!$payout['ready'] ? 'Persetujuan belum siap: '.$payout['reason']
                : (!$banks ? 'Belum ada rekening sumber BANK siap transfer di Treasury Bank Management.' : null));
        $timeline=FundRequestV2Event::query()->where('request_id',$id)->orderBy('sequence_no')->get();
        return [
            ...$this->summary($doc),
            'po'=>['id'=>(string)$po->id,'number'=>(string)$po->order_number,
                'estimated_total'=>(string)$po->estimated_total,'status'=>(string)$po->status],
            'review'=>['needed_on'=>(string)($snapshot['needed_on']??''),
                'estimated_payment_on'=>(string)($snapshot['estimated_payment_on']??''),
                'account'=>['id'=>(string)($account['id']??''), 'code'=>(string)($account['code']??''), 'name'=>(string)($account['name']??''), // ERP_RA_V1_I18C_HF03_R01_PO_BANK_SOURCE
                    'bank_name'=>(string)($account['bank_name']??''),
                    'finance_coa_code'=>(string)($account['finance_coa_code']??'')]],
            'release'=>$release ? $this->releaseSummary($release) : null,
            'can_release'=>$waiting && $payout['ready'] && count($banks)>0,
            'release_blocker'=>$blocker,
            'release_blocker_code'=>!$waiting ? 'STAGE'
                : (!$payout['ready'] ? (string)$payout['code'] : (!$banks ? 'BANK_SOURCE' : null)),
            'bank_options'=>$banks, // ERP_RA_V1_I18C_HF04_ADVANCE_BANK_CHOICE
            'timeline'=>$timeline->map(fn ($e)=>[
                'action'=>(string)$e->action_code, 'status'=>(string)$e->to_status,
                'actor'=>(array)($e->actor_snapshot ?? []), 'reason'=>(string)($e->reason??''),
                'at'=>$e->occurred_at?->toIso8601String(),
            ])->all(),
        ];
    }

    public function release(User $actor,string $id,array $input,UploadedFile $proof): array
    {
        $this->enabled();
        // Check access before accepting/copying potentially large evidence.
        $precheck=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access->assertFinanceReleaseGlobal($precheck,$actor); // ERP_RA_V1_I18A_GLOBAL_FINANCE_RELEASE
        $version=(int)($input['expected_version']??-1);
        $key=(string)($input['idempotency_key']??'');
        FundRequestV2FinanceReviewerService::assertRequestInput($id,$version,$key);
        $amount=(string)($input['amount']??'');
        $transferDate=Contract::date((string)($input['transferred_on']??''),now('Asia/Makassar')->toDateString());
        $ref=Contract::transferReference((string)($input['bank_transfer_reference']??''));
        $note=trim((string)($input['note']??''));
        // ERP_RA_V1_I18C_HF04_ADVANCE_BANK_CHOICE: explicit transfer authorization includes a selected BANK source.
        $transferBankId=strtoupper(trim((string)($input['funding_treasury_account_id']??'')));
        if ($transferBankId!=='' && !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D',$transferBankId)) {
            throw new DomainException('Pilih rekening sumber bank yang valid.');
        }
        if (mb_strlen($note)>1000) throw new DomainException('Catatan maksimal 1000 karakter.');
        if (!$proof->isValid() || !$proof->getRealPath() || $proof->getSize() < 1
            || $proof->getSize() > (int)config('purchasing_v2_i09.max_proof_bytes',10485760)) {
            throw new DomainException('Bukti transfer tidak valid atau terlalu besar.');
        }
        $mime=(string)$proof->getMimeType();
        $ext=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null;
        if (!$ext) throw new DomainException('Bukti transfer wajib PDF, JPG, PNG, atau WebP.');
        $sha=hash_file('sha256',(string)$proof->getRealPath());
        if (!$sha) throw new DomainException('Bukti transfer gagal dibaca.');
        $fingerprintParts=[$id,'RECORD_RELEASE',(string)$actor->getKey(),$amount,$transferDate,$ref,$note,$sha];
        if ($transferBankId!=='') $fingerprintParts[]=$transferBankId;
        $fp=Contract::fingerprint($fingerprintParts); // ERP_RA_V1_I18C_HF04_ADVANCE_BANK_CHOICE: legacy retry fingerprint unchanged if field omitted.
        // Store in private disk before SQL txn; on any transaction failure remove the unreferenced file.
        $disk=(string)config('purchasing_v2_i09.proof_disk','local');
        if ($disk !== 'local') throw new DomainException('Storage release wajib privat pada disk local.');
        $filename=(string)Str::ulid().'.'.$ext;
        $folder='purchasing-v2/release/'.$id;
        $stored=Storage::disk($disk)->putFileAs($folder,$proof,$filename);
        if (!$stored) throw new DomainException('Bukti transfer gagal disimpan.');
        $committed=false;
        try {
            $result=DB::transaction(function () use ($actor,$id,$version,$key,$amount,$transferDate,$ref,$note,
                $sha,$mime,$proof,$stored,$fp,$transferBankId,&$committed):array {
                $doc=FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $this->access->assertFinanceReleaseGlobal($doc,$actor); // ERP_RA_V1_I18A_GLOBAL_FINANCE_RELEASE
                $old=FundRequestV2Event::query()->where('request_id',$id)->where('idempotency_key',$key)->first();
                if ($old) {
                    if (!hash_equals((string)$old->operation_fingerprint,$fp)
                        || (string)$old->actor_user_id !== (string)$actor->getKey()) {
                        throw new DomainException('Idempotency key sudah dipakai untuk payload berbeda.');
                    }
                    $row=DB::table('pur_v2_disbursements')->where('release_event_id',(string)$old->getKey())->first();
                    if (!$row || !hash_equals((string)$row->proof_sha256,$sha)) {
                        throw new DomainException('Bukti release lama tidak konsisten.');
                    }
                    return ['replayed'=>true,'event_id'=>(string)$old->getKey(),
                        'request'=>$this->summary($doc),'release'=>$this->releaseSummary($row)];
                }
                if ((int)$doc->lock_version !== $version || (string)$doc->status !== 'PO_ISSUED'
                    || (string)$doc->mode !== 'PENGAJUAN') {
                    throw new DomainException('Versi/status PO berubah. Muat ulang antrean.');
                }
                $po=DB::table('pur_v2_purchase_orders')->where('request_id',$id)->lockForUpdate()->first();
                if (!$po || (string)$po->status !== 'ISSUED'
                    || (string)$po->company_code !== (string)$doc->company_code) {
                    throw new DomainException('PO belum valid atau sudah di-release.');
                }
                // ERP V8 I07: verify the SAME Executive -> GA? -> Reviewer ->
                // Approver chain, task IDs, PO and review before any release.
                // Runs under the existing locked transaction; no auto-repair.
                app(ErpV8I07PayoutEvidenceService::class)->assertReady($doc, true);
                if (DB::table('pur_v2_disbursements')->where('request_id',$id)->exists()) {
                    throw new DomainException('Bukti transfer untuk PO ini sudah tercatat.');
                }
                $amountNormalized=Contract::amount((string)$po->estimated_total,$amount);
                $ap=DB::table('pur_v2_ap_liabilities')->where('purchase_order_id',$po->id)->first();
                if (!$ap || (string)$ap->gl_posting_status !== 'NOT_POSTED'
                    || (string)$ap->status !== 'PROVISIONAL_UNPAID'
                    || Contract::amount((string)$ap->provisional_amount,$amountNormalized) !== $amountNormalized) {
                    throw new DomainException('Subledger provisional PO tidak cocok; release ditahan.');
                }
                $snapshot=json_decode((string)$po->review_snapshot,true);
                $review=DB::table('pur_v2_finance_reviews')->where('id',(string)$po->finance_review_id)->first();
                if (!is_array($snapshot) || !$review) throw new DomainException('Snapshot Finance Reviewer tidak ditemukan.');
                $approvedAccountId=Contract::funding($snapshot,(string)$doc->company_code,$review);
                // ERP_RA_V1_I18C_HF04_ADVANCE_BANK_CHOICE: preserve reviewed bank as immutable approval evidence.
                $accountId=$transferBankId!=='' ? $transferBankId : $approvedAccountId;
                if ((string)$doc->company_code==='APB' && $accountId!==$approvedAccountId) {
                    throw new DomainException('Pergantian sumber transfer APB mengikuti alur legacy.');
                }
                $this->verifyFundingAccount((string)$doc->company_code,$accountId);
                // I12: final server-side gate inside the locked release txn.
                // The PO's selected Treasury ID stays immutable.
                app(FundRequestV2I12BankGateService::class)->assertReady((string)$doc->company_code,$accountId);
                if (DB::table('pur_v2_disbursements')->where('company_code',(string)$doc->company_code)
                    ->where('funding_treasury_account_id',$accountId)
                    ->where('bank_transfer_reference',$ref)->exists()) {
                    throw new DomainException('Referensi transfer sudah digunakan pada PO lain.');
                }
                $next=Machine::next('PO_ISSUED','RECORD_RELEASE',(string)$doc->category_code,(string)$doc->mode);
                $nextVersion=(int)$doc->lock_version+1;
                $event=new FundRequestV2Event();
                $event->forceFill([
                    'request_id'=>$id,'sequence_no'=>$nextVersion,'action_code'=>'RECORD_RELEASE',
                    'from_status'=>'PO_ISSUED','to_status'=>$next,
                    'actor_user_id'=>(string)$actor->getKey(), 'actor_snapshot'=>[
                        'user_id'=>(string)$actor->getKey(), 'name'=>(string)($actor->name??''),
                        'nisj'=>(string)($actor->nisj??'')],
                    'reason'=>$note!==''?$note:null,'idempotency_key'=>$key,
                    'operation_fingerprint'=>$fp,'metadata'=>[
                        'po_id'=>(string)$po->id,'amount'=>$amountNormalized,
                        'transfer_reference'=>$ref,'proof_sha256'=>$sha,'account_id'=>$accountId,
                        'approved_account_id'=>$approvedAccountId,
                        'funding_override'=>$accountId!==$approvedAccountId,
                        'source_binding_sha256'=>hash('sha256',implode('|',[
                            (string)$po->id,(string)$doc->company_code,
                            $approvedAccountId,$accountId,$sha,$ref,
                        ]))] /* ERP_RA_V1_I18C_HF04_ADVANCE_BANK_CHOICE */,
                    'occurred_at'=>now(),
                ])->save();
                $disbId=(string)Str::ulid();
                DB::table('pur_v2_disbursements')->insert([
                    'id'=>$disbId,'request_id'=>$id,'purchase_order_id'=>(string)$po->id,
                    'source_key'=>'PUR_V2:RELEASE:'.$po->id,'company_code'=>(string)$doc->company_code,
                    'currency'=>'IDR','amount'=>$amountNormalized,
                    'funding_treasury_account_id'=>$accountId,
                    'bank_transfer_reference'=>$ref,'transferred_on'=>$transferDate,
                    'proof_storage_path'=>$stored,
                    'proof_original_name'=>substr(preg_replace('/[\r\n\x00-\x1F\x7F]+/u','_',
                        basename(str_replace('\\','/',(string)$proof->getClientOriginalName()))),0,255),
                    'proof_mime_type'=>$mime,'proof_size_bytes'=>(int)$proof->getSize(),
                    'proof_sha256'=>$sha,'note'=>$note!==''?$note:null,
                    'status'=>'RELEASED','released_by_user_id'=>(string)$actor->getKey(),
                    'release_event_id'=>(string)$event->getKey(),
                    'released_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
                ]);
                DB::table('pur_v2_purchase_orders')->where('id',$po->id)->update(['status'=>'RELEASED','updated_at'=>now()]);
                $doc->forceFill(['status'=>$next,'lock_version'=>$nextVersion,'status_changed_at'=>now()])->save();
                return ['replayed'=>false,'event_id'=>(string)$event->getKey(),
                    'request'=>$this->summary($doc),
                    'release'=>['id'=>$disbId,'status'=>'RELEASED','amount'=>$amountNormalized,
                        'transferred_on'=>$transferDate,'bank_transfer_reference'=>$ref]];
            },3);
            // DB::transaction commits before returning; do not delete proof of a new release.
            $committed=!$result['replayed'];
            // ERP_RA_V1_I20C: after DB commit, create an independent GP DRAFT.
            // A pending Finance mapping must never cancel a successful bank release.
            if ($committed) {
                app(\App\Services\ErpRaV1\ErpRaV1I20cFundReleasedDraftService::class)
                    ->afterRelease((string) $result['request']['company_code'], $id, (string) $actor->getKey());
            }
            return $result;
        } finally {
            if (!$committed) Storage::disk($disk)->delete($stored);
        }
    }

    /** Only actual requester (same PT/chamber ownership) may see readiness. */
    public function requesterReadiness(User $actor,string $id): array
    {
        if (config('purchasing_v2_i09.requester_readiness_enabled')!==true) {
            throw new AuthorizationException('Monitoring Pencairan Dana dinonaktifkan.');
        }
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        if ((string)$doc->requester_user_id !== (string)$actor->getKey()) {
            throw new AuthorizationException('Hanya requester pemilik pengajuan.');
        }
        $this->access->assertCanView($doc,$actor);
        $disb=DB::table('pur_v2_disbursements')->where('request_id',$id)->first();
        $released=$doc->status==='FUNDS_RELEASED' && $disb && (string)$disb->status==='RELEASED';
        $isGa=in_array((string)$doc->category_code,['ASSET','SERVICE'],true);
        $mayRealize=false;
        if ($released && !$isGa) {
            try { $this->access->authorize($doc,'REALIZATION_SUBMIT',(string)$actor->getKey());$mayRealize=true; }
            catch (AuthorizationException|DomainException) { $mayRealize=false; }
        }
        return [...$this->summary($doc),'funds_released'=>(bool)$released,
            'release'=>$released ? ['amount'=>(string)$disb->amount,'transferred_on'=>(string)$disb->transferred_on,
                'reference'=>(string)$disb->bank_transfer_reference] : null,
            'realization_actor'=>$isGa?'GENERAL_AFFAIR':'REQUESTER',
            'can_prepare_realization'=>$mayRealize,
            'realization_form_available'=>false, // I10 (requester), I15 (GA)
        ];
    }

    public function proof(User $actor,string $id): object
    {
        $this->enabled();
        $doc=FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->access->assertFinanceReleaseGlobal($doc,$actor); // ERP_RA_V1_I18A_GLOBAL_FINANCE_RELEASE
        $row=DB::table('pur_v2_disbursements')->where('request_id',$id)->first();
        if (!$row || !Storage::disk('local')->exists($row->proof_storage_path)) {
            throw new DomainException('Bukti transfer belum tersedia.');
        }
        return $row;
    }

    // ERP_RA_V1_I18C_HF04_ADVANCE_BANK_CHOICE: read-only ready BANK options; final selection rechecked inside locked release transaction.
    private function transferBankOptions(string $company,array $approved):array
    {
        if (!in_array($company,['BKJB','MDMF'],true)) {
            $id=(string)($approved['id']??'');
            if ($id==='') return [];
            $gate=app(FundRequestV2I12BankGateService::class)->inspect($company,$id);
            if (!$gate['ready']) return [];
            return [['id'=>$id,'label'=>(string)($approved['name']??'Rekening BANK'),
                'bank_name'=>(string)($approved['bank_name']??''),'coa_code'=>'']];
        }
        try {
            $catalog=app(\App\Services\ErpRaV1\I18CTreasuryBankService::class)->catalog($company);
        } catch (\Illuminate\Validation\ValidationException $e) {return [];}
        $options=[]; $seen=[];
        foreach (($catalog['items']??[]) as $bank) {
            $id=(string)($bank['treasury_id']??'');
            if ($id==='' || (string)($bank['status']??'')!=='READY' || isset($seen[$id]))continue;
            $seen[$id]=true;
            $label=trim((string)($bank['bank_name']??'')).' · '.(string)($bank['masked_number']??'');
            $options[]=['id'=>$id,'label'=>$label,'bank_name'=>(string)($bank['bank_name']??''),
                'coa_code'=>(string)($bank['coa_code']??'')];
        }
        return $options;
    }
    private function enabled(): void
    {
        if (config('purchasing_v2_i09.release_enabled')!==true) {
            throw new AuthorizationException('Finance Release V2 dinonaktifkan.');
        }
    }
    private function verifyFundingAccount(string $company,string $accountId): void
    {
        if (!Schema::hasTable('finance_treasury_accounts') || !Schema::hasTable('finance_chart_of_accounts')) {
            throw new DomainException('Master rekening Finance belum tersedia.');
        }
        $valid=DB::table('finance_treasury_accounts as a')
            ->join('finance_chart_of_accounts as c','a.finance_coa_id','=','c.id')
            ->where('a.id',$accountId)->where('a.company_code',$company)->where('a.is_active',true)
            ->where('a.account_type','BANK')->where('c.is_active',true)
            ->where('c.is_postable',true)->where('c.is_header',false)->exists();
        if (!$valid) throw new DomainException('Rekening sumber PO tidak aktif atau berbeda PT.');
    }
    private function mayRelease(User $actor,FundRequestV2 $doc): bool
    {
        try {
            $this->access->assertFinanceReleaseGlobal($doc,$actor); // ERP_RA_V1_I18A_GLOBAL_FINANCE_RELEASE
            return true;
        }
        catch (AuthorizationException|DomainException) {return false;}
    }
    private function summary(FundRequestV2 $doc): array
    {
        return ['id'=>(string)$doc->getKey(),'request_number'=>(string)$doc->request_number,
            'requester'=>['name'=>(string)$doc->requester_name_snapshot,
                'nisj'=>(string)$doc->requester_nisj_snapshot],
            'company_code'=>(string)$doc->company_code,'source_chamber'=>(string)$doc->source_chamber,
            'category_code'=>(string)$doc->category_code,'status'=>(string)$doc->status,
            'lock_version'=>(int)$doc->lock_version];
    }
    private function releaseSummary(object $row): array
    {
        return ['id'=>(string)$row->id,'status'=>(string)$row->status,'amount'=>(string)$row->amount,
            'transferred_on'=>(string)$row->transferred_on,
            'bank_transfer_reference'=>(string)$row->bank_transfer_reference,
            'proof_name'=>(string)$row->proof_original_name,
            'released_at'=>(string)$row->released_at];
    }
}
