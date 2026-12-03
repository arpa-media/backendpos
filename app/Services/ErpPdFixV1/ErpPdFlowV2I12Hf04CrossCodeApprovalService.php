<?php

declare(strict_types=1);

namespace App\Services\ErpPdFixV1;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Purpose-specific, cross-code approval registry. NO I10 bridge/Policy B map/GP/GL writes.
 * APPROVED_MAPPING_ONLY is not an economic recognition or a posting authorization.
 */
final class ErpPdFlowV2I12Hf04CrossCodeApprovalService
{
    public const CONTRACT = 'ERP-PD-FLOW-V2-I12-HF04';
    private const REVIEWS = 'finance_pd_v2_cross_code_reviews';
    private const EVENTS = 'finance_pd_v2_cross_code_events';
    private const SOURCE_SHA = '9825476fde1c4821ef78f8daa90a0e6798eeb51e7b978e68041080f2b0d4fd04';
    private const ROLES = ['AP_PO','PO_COST_OR_ASSET','BANK_CASH'];

    public function __construct(private readonly I25PoCommitmentReadService $scope) {}

    private static function ready(): void
    {
        foreach ([self::REVIEWS,self::EVENTS,'finance_v11_company_coas','finance_chart_of_accounts',
            'finance_treasury_accounts','pur_v2_requests','pur_v2_disbursements','finance_companies'] as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException('I12-HF04 table missing: '.$table);
        }
    }

    private static function actor(Request $http): string
    {
        $user=$http->user();
        if (!$user || !$user->is_active) throw new AuthorizationException('Akun Finance tidak aktif.');
        $token=strtolower((string)($user->currentAccessToken()?->name ?? ''));
        if ($token==='pos' || str_starts_with($token,'pos:')) throw new AuthorizationException('Token POS dilarang.');
        return (string)$user->id;
    }

    /** Always recheck company/outlet access on the server, even for approve by ID. */
    private function scoped(Request $http, string $company, string $requestId): object
    {
        self::ready();
        self::actor($http);
        if (!in_array($company,['BKJB','MDMF'],true) ||
            preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD',$requestId)!==1) {
            throw new InvalidArgumentException('PT/request tidak memenuhi kontrak HF04.');
        }
        $items=$this->scope->list($http,$company,10,$requestId)['items']??[];
        if (count($items)!==1 || (string)($items[0]['request_id']??'')!==$requestId) {
            throw new AuthorizationException('Dokumen di luar scope PT/outlet Finance akun ini.');
        }
        $doc=DB::table('pur_v2_requests')->where('id',$requestId)->where('company_code',$company)->first();
        if (!$doc || (string)$doc->mode!=='PENGAJUAN') {
            throw new InvalidArgumentException('Request pengajuan tidak tersedia.');
        }
        return $doc;
    }

    private static function descriptor(object $doc, string $role): array
    {
        if (!in_array($role,self::ROLES,true)) throw new InvalidArgumentException('Role mapping tidak dikenal.');
        $transfer=DB::table('pur_v2_disbursements')->where('company_code',$doc->company_code)
            ->where('request_id',$doc->id)->limit(2)->get();
        if ($transfer->count()>1) throw new InvalidArgumentException('Transfer awal lebih dari satu; hentikan review bank.');
        $treasuryId=$role==='BANK_CASH'?(string)($transfer->first()?->funding_treasury_account_id??''):'';
        if ($role==='BANK_CASH' && $treasuryId==='') throw new InvalidArgumentException('Treasury bank transfer awal tidak terhubung.');
        $category=$role==='PO_COST_OR_ASSET'?(string)$doc->category_code:'';
        $outlet=(string)($doc->outlet_id??'');
        $key=hash('sha256',implode('|',[(string)$doc->company_code,$outlet?:'PT',$role,$category,$treasuryId]));
        return ['role'=>$role,'category'=>$category,'outlet'=>$outlet,'treasury'=>$treasuryId,'key'=>$key];
    }

    private static function bankIdentity(string $label): ?string
    {
        foreach (['BCA'=>'/\b(bca|central asia)\b/i','BRI'=>'/\b(bri|rakyat indonesia)\b/i',
            'BNI'=>'/\b(bni|negara indonesia)\b/i','MANDIRI'=>'/\bmandiri\b/i',
            'CIMB'=>'/\b(cimb|niaga)\b/i','PERMATA'=>'/\bpermata\b/i',
            'DANAMON'=>'/\bdanamon\b/i','OCBC'=>'/\b(ocbc|nisp)\b/i',
            'MAYBANK'=>'/\bmaybank\b/i','BTN'=>'/\bbtn\b/i'] as $bank=>$regex) {
            if (preg_match($regex,$label)) return $bank;
        }
        return null;
    }

    /** Get immutable account-pair material for proposal and re-validation on approval. */
    private static function pair(string $company, object $doc, array $d, string $v11Id, string $legacyId,
        bool $bankIdentityAttested): array
    {
        $v=DB::table('finance_v11_company_coas')->where('company_code',$company)->where('id',$v11Id)
            ->where('is_active',true)->where('is_postable',true)->where('is_header',false)->first();
        $l=DB::table('finance_chart_of_accounts')->where('id',$legacyId)
            ->where('is_active',true)->where('is_postable',true)->first();
        if (!$v || !$l) throw new InvalidArgumentException('Akun V11 belum diimpor/postable atau GL legacy tidak aktif.');
        if ((string)$v->workbook_sha256!==self::SOURCE_SHA) throw new InvalidArgumentException('Fingerprint CoA V11 tidak sesuai source yang disetujui.');
        if ((string)$v->code===(string)$l->code) throw new InvalidArgumentException('Kode identik harus melalui I10 resmi; HF04 khusus beda kode.');
        if ((string)$v->account_type!==(string)$l->account_type) throw new InvalidArgumentException('Jenis akun V11 dan GL legacy berbeda.');
        $semantic=ErpPdFlowV2I12Hf03Hf01CandidatePolicy::assess($d['role'],
            (string)$v->name,(string)$l->name,(string)$l->account_type,(string)$doc->category_code);
        if (!$semantic['eligible']) throw new InvalidArgumentException('Akun tidak memenuhi kandidat fungsi ekonomi HF03-HF01.');
        if ($d['role']==='AP_PO' && $semantic['source_purpose']!==$semantic['legacy_purpose']) {
            throw new InvalidArgumentException('Hutang ditagih dan belum ditagih tidak boleh disamakan tanpa review cut-off tersendiri.');
        }
        if ($d['role']==='PO_COST_OR_ASSET' && ($semantic['purpose']??'')==='FIXED_ASSET' &&
            (string)$doc->category_code!=='ASSET') {
            throw new InvalidArgumentException('Aset tetap untuk kategori bukan ASET memerlukan policy lain.');
        }
        if ($d['role']==='BANK_CASH') {
            $name=mb_strtolower((string)$v->name);
            if (preg_match('/ayat\s+silang|clearing|kliring|suspense|transit|antar\s+bank|penampungan|transfer\s+antar/u',$name)) {
                throw new InvalidArgumentException('Akun clearing/ayat silang bukan rekening bank tujuan yang boleh dipetakan.');
            }
            if (!$bankIdentityAttested) throw new InvalidArgumentException('Verifikasi manual identitas bank wajib untuk BANK_CASH.');
            $bank=DB::table('finance_treasury_accounts')->where('id',$d['treasury'])
                ->where('company_code',$company)->where('is_active',true)->where('account_type','BANK')
                ->where('finance_coa_id',$legacyId)->first(['bank_name','name']);
            if (!$bank) throw new InvalidArgumentException('GL legacy harus persis rekening Treasury asal transfer.');
            $sourceBrand=self::bankIdentity((string)$v->name);
            $treasuryBrand=self::bankIdentity((string)($bank->bank_name?:$bank->name));
            if ($sourceBrand && $treasuryBrand && $sourceBrand!==$treasuryBrand) {
                throw new InvalidArgumentException('Merek bank V11 tidak sesuai rekening Treasury.');
            }
            if (!$sourceBrand) throw new InvalidArgumentException('Akun V11 bank tanpa identitas bank tegas, tidak dapat disetujui via HF04.');
        }
        $fingerprint=hash('sha256',implode('|',[$company,$d['key'],$v11Id,$legacyId,
            (string)$v->code,(string)$l->code,(string)$v->name,(string)$l->name,
            (string)$v->account_type,(string)$semantic['purpose'],(string)$v->workbook_sha256]));
        return ['v'=>$v,'legacy'=>$l,'purpose'=>$semantic['purpose'],'fingerprint'=>$fingerprint];
    }

    public function listing(Request $http, string $company, string $requestId): array
    {
        $doc=$this->scoped($http,$company,$requestId);
        $rows=DB::table(self::REVIEWS)->where('company_code',$company)->where('request_id',$requestId)
            ->orderByDesc('created_at')->limit(30)->get(['id','role','v11_code','legacy_code',
                'account_purpose','status','proposed_by_user_id','decided_by_user_id','created_at','decided_at',
                'proposal_reason','evidence_reference','bank_identity_attested','decision_note']);
        return $this->listingRows($doc,$rows);
    }

    /** Canonical scoped, read-only resolver preview. A verified approval is STILL not a posting instruction. */
    private static function resolvedPreview(object $doc): array
    {
        $resolved=[];
        foreach (self::ROLES as $role) {
            try {
                $d=self::descriptor($doc,$role);
                $approved=DB::table(self::REVIEWS)->where('scope_key',$d['key'])
                    ->where('status','APPROVED_MAPPING_ONLY')->limit(2)->get();
                if ($approved->count()===0) {$resolved[$role]=['status'=>'NOT_APPROVED'];continue;}
                if ($approved->count()!==1) throw new InvalidArgumentException('More than one approved mapping.');
                $row=$approved->first();
                $pair=self::pair((string)$doc->company_code,$doc,$d,(string)$row->v11_coa_id,
                    (string)$row->legacy_coa_id,(bool)$row->bank_identity_attested);
                if ((string)$pair['fingerprint']!==(string)$row->snapshot_sha256) {
                    throw new InvalidArgumentException('Approved snapshot changed.');
                }
                $resolved[$role]=['status'=>'LIVE_VALIDATED_MAPPING_ONLY','review_id'=>(string)$row->id,
                    'v11_code'=>(string)$row->v11_code,'legacy_code'=>(string)$row->legacy_code];
            }catch(InvalidArgumentException $e){
                $resolved[$role]=['status'=>'STALE_OR_SCOPE_REVIEW_REQUIRED'];
            }
        }
        return $resolved;
    }

    private function listingRows(object $doc, $rows): array
    {
        return ['contract'=>self::CONTRACT,'mode'=>'MAPPING_ONLY_NO_POST',
            'company_code'=>(string)$doc->company_code,'request_id'=>(string)$doc->id,
            'records'=>$rows->map(static function($r):array {
                $data=(array)$r;
                foreach (['proposal_reason','evidence_reference','decision_note'] as $field) {
                    if (isset($data[$field])) $data[$field]=preg_replace('/\d{7,}/u','[nomor disamarkan]',(string)$data[$field]);
                }
                return $data;
            })->all(),
            'resolution_preview'=>self::resolvedPreview($doc),
            'v11_imported_postable'=>DB::table('finance_v11_company_coas')->where('company_code',$doc->company_code)
                ->where('is_active',true)->where('is_postable',true)->where('is_header',false)->count(),
            'policy_b_approved'=>false,'i10_same_code_gate_changed'=>false,
            'gp_drafts_created'=>0,'gl_writes'=>0];
    }

    public function propose(Request $http, array $payload): array
    {
        $company=$payload['company_code'];$id=$payload['request_id'];
        $doc=$this->scoped($http,$company,$id);$actor=self::actor($http);
        $d=self::descriptor($doc,$payload['role']);
        $attested=(bool)($payload['bank_identity_attested']??false);
        $reason=trim($payload['reason']);$evidence=trim($payload['evidence_reference']);
        return DB::transaction(function() use($company,$id,$doc,$d,$actor,$payload,$attested,$reason,$evidence):array {
            DB::table('finance_companies')->where('code',$company)->lockForUpdate()->first();
            $pair=self::pair($company,$doc,$d,$payload['v11_coa_id'],$payload['legacy_coa_id'],$attested);
            $existing=DB::table(self::REVIEWS)->where('request_id',$id)->where('role',$d['role'])
                ->where('v11_coa_id',$payload['v11_coa_id'])->where('legacy_coa_id',$payload['legacy_coa_id'])->first();
            if ($existing) throw new InvalidArgumentException('Pasangan pernah diajukan, periksa daftar review; tidak duplikasi.');
            $approved=DB::table(self::REVIEWS)->where('scope_key',$d['key'])
                ->where('status','APPROVED_MAPPING_ONLY')->exists();
            if ($approved) throw new InvalidArgumentException('Scope mapping sudah memiliki persetujuan. Butuh supersession terkontrol.');
            $reviewId=(string)Str::ulid();$now=now();
            DB::table(self::REVIEWS)->insert([
                'id'=>$reviewId,'company_code'=>$company,'request_id'=>$id,'outlet_id'=>$d['outlet']?:null,
                'role'=>$d['role'],'category_code'=>$d['category'],
                'treasury_account_id'=>$d['treasury']?:null,'scope_key'=>$d['key'],
                'v11_coa_id'=>$payload['v11_coa_id'],'legacy_coa_id'=>$payload['legacy_coa_id'],
                'v11_code'=>(string)$pair['v']->code,'legacy_code'=>(string)$pair['legacy']->code,
                'account_type'=>(string)$pair['v']->account_type,'account_purpose'=>$pair['purpose'],
                'snapshot_sha256'=>$pair['fingerprint'],'status'=>'PROPOSED',
                'proposal_reason'=>$reason,'evidence_reference'=>$evidence,
                'bank_identity_attested'=>$attested,'proposed_by_user_id'=>$actor,
                'created_at'=>$now,'updated_at'=>$now,
            ]);
            self::event($reviewId,'PROPOSE',$actor,null,'PROPOSED',$pair['fingerprint']);
            return ['contract'=>self::CONTRACT,'review_id'=>$reviewId,'status'=>'PROPOSED',
                'posting_authorized'=>false,'gp_drafts_created'=>0,'gl_writes'=>0];
        },3);
    }

    public function decide(Request $http, array $payload): array
    {
        $company=$payload['company_code'];$id=$payload['request_id'];
        $doc=$this->scoped($http,$company,$id);$actor=self::actor($http);
        $decision=$payload['decision'];$note=trim($payload['decision_note']);
        return DB::transaction(function() use($company,$id,$doc,$actor,$payload,$decision,$note):array {
            DB::table('finance_companies')->where('code',$company)->lockForUpdate()->first();
            $row=DB::table(self::REVIEWS)->where('id',$payload['review_id'])
                ->where('company_code',$company)->where('request_id',$id)->lockForUpdate()->first();
            if (!$row) throw new AuthorizationException('Review tidak tersedia dalam PT/request ini.');
            if ((string)$row->proposed_by_user_id===$actor) throw new AuthorizationException('Four-eyes: pengusul dilarang menyetujui/menolak sendiri.');
            if ((string)$row->status!=='PROPOSED') throw new InvalidArgumentException('Review sudah diputuskan; aksi ulang ditolak.');
            $d=self::descriptor($doc,(string)$row->role);
            if ($d['key']!==(string)$row->scope_key) throw new InvalidArgumentException('Scope PO/treasury berubah sejak proposal.');
            $pair=self::pair($company,$doc,$d,(string)$row->v11_coa_id,(string)$row->legacy_coa_id,
                (bool)$row->bank_identity_attested);
            if ($pair['fingerprint']!==(string)$row->snapshot_sha256) {
                throw new InvalidArgumentException('Fingerprint CoA berubah; review ulang diperlukan.');
            }
            $status=$decision==='APPROVE'?'APPROVED_MAPPING_ONLY':'REJECTED';
            if ($decision==='APPROVE' && DB::table(self::REVIEWS)->where('scope_key',$d['key'])
                ->where('status','APPROVED_MAPPING_ONLY')->exists()) {
                throw new InvalidArgumentException('Mapping scope lain telah disetujui; tidak boleh dobel.');
            }
            DB::table(self::REVIEWS)->where('id',$row->id)->update([
                'status'=>$status,'decided_by_user_id'=>$actor,'decision_note'=>$note,
                'decided_at'=>now(),'updated_at'=>now(),
            ]);
            self::event((string)$row->id,$decision,$actor,'PROPOSED',$status,(string)$row->snapshot_sha256);
            return ['contract'=>self::CONTRACT,'review_id'=>(string)$row->id,'status'=>$status,
                'posting_authorized'=>false,'gp_drafts_created'=>0,'gl_writes'=>0];
        },3);
    }

    private static function event(string $id,string $type,string $actor,?string $before,string $after,string $fingerprint):void
    {
        DB::table(self::EVENTS)->insert(['id'=>(string)Str::ulid(),'review_id'=>$id,
            'event_type'=>$type,'actor_user_id'=>$actor,'before_status'=>$before,
            'after_status'=>$after,'snapshot_sha256'=>$fingerprint,'created_at'=>now()]);
    }
}
