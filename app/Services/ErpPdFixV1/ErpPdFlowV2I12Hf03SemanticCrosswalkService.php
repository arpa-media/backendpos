<?php

declare(strict_types=1);

namespace App\Services\ErpPdFixV1;

use App\Services\ErpV11\I08CompanyCoaService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Read-only semantic comparison, NOT an I10 bridge or authority to stage GP/GL.
 * Cross-code candidates are never marked as postable or approved.
 */
final class ErpPdFlowV2I12Hf03SemanticCrosswalkService
{
    public const CONTRACT = 'ERP-PD-FLOW-V2-I12-HF03';
    private const WORKBOOK = '9825476fde1c4821ef78f8daa90a0e6798eeb51e7b978e68041080f2b0d4fd04';
    private const ROLES = ['ALL','AP_PO','PO_COST_OR_ASSET','BANK_CASH'];

    public function __construct(
        private readonly I08CompanyCoaService $source,
        private readonly I25PoCommitmentReadService $visibility,
    ) {}

    private static function guard(string $company, string $id, string $role, int $limit): void
    {
        if (!in_array($company, ['BKJB','MDMF'], true)) {
            throw new InvalidArgumentException('I12-HF03 BKJB/MDMF only; APB wajib hybrid naming review HF03 tersendiri.');
        }
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $id) !== 1 || !in_array($role,self::ROLES,true)
            || $limit < 1 || $limit > 30) {
            throw new InvalidArgumentException('Company/request/role/limit tidak sesuai kontrak I12-HF03.');
        }
    }

    /** Match historical source before import without pretending it has V11 DB IDs. */
    private function sourceRows(string $company): array
    {
        $source = $this->source->source();
        if ((string)($source['workbook_sha256'] ?? '') !== self::WORKBOOK) {
            throw new InvalidArgumentException('I08 source fingerprint changed; semantic review requires a new version.');
        }
        $resolved = $this->source->resolutions(
            database_path('data/erp_pd_flow_v2_i07_hf04_hf02_coa_resolutions.json'), self::WORKBOOK
        );
        $build = $this->source->build($source, $company, $resolved['companies'][$company] ?? []);
        if (count($build['errors']) > 0) {
            throw new InvalidArgumentException('CoA source resolution belum valid: '.implode('; ', array_slice($build['errors'],0,4)));
        }
        return array_values(array_filter($build['rows'], static fn(array $r):bool =>
            ($r['is_active'] ?? false) === true && ($r['is_postable'] ?? false) === true && ($r['is_header'] ?? true) === false
        ));
    }

    private static function tokens(string $name): array
    {
        $name = mb_strtolower(preg_replace('/\d{7,}/u',' ', $name) ?? $name);
        $words = preg_split('/[^\p{L}\p{N}]+/u',$name,-1,PREG_SPLIT_NO_EMPTY) ?: [];
        $stop = ['pt','cv','akun','account','rekening','the','dan','atau','kantor','pusat'];
        return array_values(array_unique(array_filter($words, static fn(string $w):bool =>
            mb_strlen($w) > 1 && !in_array($w,$stop,true)
        )));
    }

    private static function score(string $a, string $b): int
    {
        $aTokens = self::tokens($a);
        $bTokens = self::tokens($b);
        if (!$aTokens || !$bTokens) return 0;
        $intersect = count(array_intersect($aTokens,$bTokens));
        $union = count(array_unique(array_merge($aTokens,$bTokens)));
        // Overlap is suggestive only. No fuzzy match may authorize GL posting.
        return $union ? (int)round(100 * $intersect / $union) : 0;
    }

    private static function label(string $value): string
    {
        // CoA bank label may contain a real account number; never return it in HTTP/CLI.
        return preg_replace('/\d{7,}/u', '[nomor disamarkan]', $value) ?? '[nama akun]';
    }

    private static function eligible(string $role, string $type): bool
    {
        return match ($role) {
            'AP_PO' => $type === 'LIABILITY',
            'PO_COST_OR_ASSET' => in_array($type,['ASSET','EXPENSE','OTHER_EXPENSE'],true),
            'BANK_CASH' => $type === 'ASSET',
            default => false,
        };
    }

    public function http(Request $request, string $company, string $id, string $role, int $limit, string $search): array
    {
        self::guard($company,$id,$role,$limit);
        $user = $request->user();
        if (!$user || !$user->is_active) throw new AuthorizationException('Akun tidak aktif.');
        $name = strtolower((string)($user->currentAccessToken()?->name ?? ''));
        if ($name === 'pos' || str_starts_with($name,'pos:')) throw new AuthorizationException('Token POS tidak diperbolehkan.');
        $visible = $this->visibility->list($request,$company,10,$id)['items'] ?? [];
        if (count($visible) !== 1 || (string)($visible[0]['request_id'] ?? '') !== $id) {
            throw new AuthorizationException('Request tidak berada dalam PT/outlet terotorisasi.');
        }
        return $this->audit($company,$id,$role,$limit,$search,'HTTP_SCOPE_I25_VERIFIED');
    }

    public function cli(string $company, string $id, string $role='ALL', int $limit=12, string $search=''): array
    {
        self::guard($company,$id,$role,$limit);
        return $this->audit($company,$id,$role,$limit,$search,'CLI_NO_HTTP_USER_SCOPE');
    }

    private function audit(string $company, string $id, string $role, int $limit, string $search, string $scope): array
    {
        foreach (['pur_v2_requests','pur_v2_disbursements','finance_chart_of_accounts','finance_v11_company_coas',
            'finance_v11_i10_coa_gl_bridges','finance_pd_v2_policy_b_maps','finance_treasury_accounts'] as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException('I12-HF03 missing table: '.$table);
        }
        $request = DB::table('pur_v2_requests')->where('id',$id)->where('company_code',$company)->first();
        if (!$request) throw new InvalidArgumentException('Request tidak ditemukan pada PT yang dipilih.');
        $search = trim($search);
        if (mb_strlen($search) > 50) throw new InvalidArgumentException('Filter maksimum 50 karakter.');
        $sourceRows = $this->sourceRows($company);
        $v11 = DB::table('finance_v11_company_coas')->where('company_code',$company)
            ->where('is_active',true)->where('is_header',false)->where('is_postable',true)
            ->limit(1201)->get(['id','code','name','account_type']);
        if ($v11->count()>1200) throw new InvalidArgumentException('V11 row limit exceeded.');
        $v11ByCode = [];
        foreach ($v11 as $item) {
            $code = (string)$item->code;
            if (isset($v11ByCode[$code])) throw new InvalidArgumentException('Duplicate V11 code in live master.');
            $v11ByCode[$code] = $item;
        }
        $legacy = DB::table('finance_chart_of_accounts')->where('is_active',true)
            ->where('is_postable',true)->orderBy('code')->limit(1001)
            ->get(['id','code','name','account_type']);
        if ($legacy->count()>1000) throw new InvalidArgumentException('Legacy GL scan truncated.');
        $legacyByCode=[];
        foreach ($legacy as $item) $legacyByCode[(string)$item->code][]=$item;
        $cross = DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code',$company)
            ->where('is_active',true)->limit(1201)->get(['v11_coa_id','legacy_coa_id']);
        if ($cross->count()>1200) throw new InvalidArgumentException('I10 bridge scan truncated.');
        $bridgeByV11=[];
        foreach ($cross as $item) $bridgeByV11[(string)$item->v11_coa_id]=(string)$item->legacy_coa_id;
        $mappingCount=DB::table('finance_pd_v2_policy_b_maps')->where('company_code',$company)
            ->where('is_active',true)->count();
        $dis = DB::table('pur_v2_disbursements')->where('company_code',$company)
            ->where('request_id',$id)->limit(2)->get();
        if ($dis->count()>1) throw new InvalidArgumentException('Multiple disbursements; bank analysis stopped.');
        $transfer=$dis->first();
        $treasury=null;
        if ($transfer && $transfer->funding_treasury_account_id) {
            $treasury=DB::table('finance_treasury_accounts')->where('id',$transfer->funding_treasury_account_id)
                ->where('company_code',$company)->where('is_active',true)->where('account_type','BANK')
                ->first(['id','finance_coa_id']);
        }
        $roles=$role==='ALL'?array_slice(self::ROLES,1):[$role];
        $candidates=[];
        foreach ($roles as $selectedRole) {
            $pairs=[];
            foreach ($legacy as $gl) {
                $glType=(string)$gl->account_type;
                if (!self::eligible($selectedRole,$glType)) continue;
                if ($selectedRole==='BANK_CASH' && (!$treasury || (string)$gl->id!==(string)$treasury->finance_coa_id)) continue;
                foreach ($sourceRows as $source) {
                    if ((string)$source['account_type']!==$glType) continue;
                    $v11Code=(string)$source['code'];
                    $exact=$v11Code===(string)$gl->code;
                    $score=self::score((string)$source['name'],(string)$gl->name);
                    $semantic=ErpPdFlowV2I12Hf03Hf01CandidatePolicy::assess(
                        $selectedRole,(string)$source['name'],(string)$gl->name,
                        $glType,(string)$request->category_code); // ERP_PD_I12_HF03_HF01_POLICY
                    if (!$semantic['eligible']) continue;
                    if (!$exact && $score<30 && $selectedRole!=='BANK_CASH') continue;
                    $live=$v11ByCode[$v11Code]??null;
                    if ($live && (string)$live->account_type!==$glType) continue;
                    $isLinked=$live && ($bridgeByV11[(string)$live->id]??null)===(string)$gl->id && $exact;
                    $pair=[
                        'role'=>$selectedRole,'v11_code'=>$v11Code,'v11_name'=>self::label((string)$source['name']),
                        'v11_source_row'=>(int)$source['source_row'],'v11_imported_id'=>$live?(string)$live->id:null,
                        'legacy_code'=>(string)$gl->code,'legacy_name'=>self::label((string)$gl->name),
                        'legacy_id'=>(string)$gl->id,'account_type'=>$glType,'name_token_overlap_pct'=>$score,
                        'same_code'=>$exact,'i10_bridge_active'=>(bool)$isLinked,
                        'account_purpose'=>$semantic['purpose'],
                        'source_purpose'=>$semantic['source_purpose'],
                        'legacy_purpose'=>$semantic['legacy_purpose'],
                        'review_flags'=>$semantic['flags'],
                        'treasury_legacy_gl_verified'=>$selectedRole==='BANK_CASH', // ERP_PD_I12_HF03_HF01_META
                        'status'=>$isLinked?'I10_EXACT_CODE_BRIDGED'
                            :($exact?'I10_SAME_CODE_APPROVAL_REQUIRED':'CROSS_CODE_FINANCE_REVIEW_ONLY'),
                        'posting_eligible_from_semantics'=>false,
                    ];
                    if ($search!=='' && !str_contains(mb_strtolower($pair['v11_code'].' '.$pair['legacy_code'].' '.$pair['v11_name'].' '.$pair['legacy_name']),mb_strtolower($search))) continue;
                    $pairs[]=$pair;
                }
            }
            usort($pairs,static fn(array $a,array $b):int=>
                (int)$b['i10_bridge_active']<=>(int)$a['i10_bridge_active']
                ?: (int)$b['same_code']<=>(int)$a['same_code']
                ?: $b['name_token_overlap_pct']<=>$a['name_token_overlap_pct']
                ?: strcmp($a['v11_code'].'|'.$a['legacy_code'],$b['v11_code'].'|'.$b['legacy_code']));
            $candidates[$selectedRole]=['total'=>count($pairs),'truncated'=>count($pairs)>$limit,
                'items'=>array_slice($pairs,0,$limit)];
        }
        $sourceCodeMatches=0;
        foreach ($sourceRows as $item) {
            foreach ($legacyByCode[(string)$item['code']]??[] as $gl) {
                if ((string)$item['account_type']===(string)$gl->account_type) $sourceCodeMatches++;
            }
        }
        $findings=[];
        if ($v11->count()===0) $findings[]='V11_IMPORT_NOT_EXECUTED';
        if ($cross->count()===0) $findings[]='I10_EXACT_CODE_BRIDGE_EMPTY';
        if ($mappingCount===0) $findings[]='POLICY_B_MAP_NOT_CONFIGURED';
        if (!$treasury) $findings[]='BANK_TREASURY_LINK_REVIEW_REQUIRED';
        else $findings[]='BANK_TREASURY_LEGACY_GL_CONFIRMED_V11_ACCOUNT_REVIEW_REQUIRED'; // ERP_PD_I12_HF03_HF01_BANK
        $findings[]='CROSS_CODE_BRIDGE_REQUIRES_SEPARATE_I10_ARCHITECTURE_APPROVAL';
        $findings[]='PO_RECOGNITION_AND_POLICY_B_SIGNOFF_REQUIRED';
        return [
            'contract'=>self::CONTRACT,'mode'=>'SEMANTIC_CROSSWALK_READ_ONLY',
            'scope'=>$scope,'company_code'=>$company,'request_id'=>$id,
            'request_number'=>(string)$request->request_number,'role_filter'=>$role,
            'workbook_sha256'=>self::WORKBOOK,'resolution_source'=>'I07_HF04_HF02_LOCKED',
            'counts'=>['source_postable'=>count($sourceRows),'v11_imported_postable'=>$v11->count(),
                'legacy_postable'=>$legacy->count(),'source_same_code_type_pairs'=>$sourceCodeMatches,
                'active_i10_bridges'=>$cross->count(),'active_policy_b_maps'=>$mappingCount],
            'treasury_matched_to_legacy_gl'=>(bool)$treasury,
            'candidates'=>$candidates,'findings'=>$findings,
            'status'=>$v11->count()===0?'COA_V11_IMPORT_REQUIRED':'MANUAL_CROSSWALK_REVIEW_REQUIRED',
            'i10_posting_gate'=>'SAME_CODE_ONLY_UNCHANGED','policy_b_approval'=>'UNAPPROVED',
            'database_writes'=>0,'migrations_executed'=>false,'gp_drafts_created'=>0,'gl_writes'=>0,
            'note'=>'Kandidat nama bukan bukti kesetaraan ekonomi. Semua beda kode hanya untuk review; tidak membuat bridge atau mengizinkan jurnal I10.',
        ];
    }
}
