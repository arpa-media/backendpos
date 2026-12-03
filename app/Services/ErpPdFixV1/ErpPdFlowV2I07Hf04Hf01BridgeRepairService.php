<?php

declare(strict_types=1);

namespace App\Services\ErpPdFixV1;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Repairs missing I10 CoA bridges only after explicit finance authorization.
 * This is NOT a Policy B recognition approval and NEVER stages a GP/GL entry. */
final class ErpPdFlowV2I07Hf04Hf01BridgeRepairService
{
    public const CONTRACT = 'ERP-PD-FLOW-V2-I07-HF04-HF01';
    private const REQUIRED = [
        'finance_v11_company_coas','finance_chart_of_accounts',
        'finance_v11_i10_coa_gl_bridges','finance_v11_i10_bridge_audits',
        'finance_treasury_accounts','finance_companies','pur_v2_disbursements',
    ];

    public function __construct(private readonly I25PoCommitmentReadService $source) {}

    private static function ready(): void
    {
        foreach (self::REQUIRED as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException("HF01 prerequisite table missing: {$table}");
        }
    }

    private function context(Request $request, string $company, string $id): array
    {
        $user = $request->user();
        if (!$user || !$user->is_active) throw new AuthorizationException('Akun tidak aktif.');
        $token = strtolower((string) ($user->currentAccessToken()?->name ?? ''));
        if ($token === 'pos' || str_starts_with($token, 'pos:')) {
            throw new AuthorizationException('Token Android POS tidak berhak mengubah CoA Finance.');
        }
        $source = $this->source->list($request, $company, 10, $id);
        $items = $source['items'] ?? [];
        if (count($items) !== 1 || (string) ($items[0]['request_id'] ?? '') !== $id) {
            throw new AuthorizationException('Request tidak ada atau di luar scope PT/outlet.');
        }
        $po = $items[0];
        $dis = DB::table('pur_v2_disbursements')->where('request_id', $id)->limit(2)->get();
        if ($dis->count() > 1) throw new InvalidArgumentException('Transfer ganda: audit I26 sebelum bridge bank.');
        $transfer = $dis->first();
        if ($transfer && ((string) $transfer->company_code !== $company
            || (string) $transfer->purchase_order_id !== (string) $po['purchase_order_id'])) {
            throw new InvalidArgumentException('Cross-PT/PO disbursement: SAFE STOP.');
        }
        return [$po, $transfer, (string) $user->id];
    }

    private static function allowed(string $role, string $accountType, string $legacyId, ?object $transfer, string $company): bool
    {
        $types = match ($role) {
            'AP_PO' => ['LIABILITY'],
            'PO_COST_OR_ASSET' => ['ASSET', 'EXPENSE', 'OTHER_EXPENSE'],
            'BANK_CASH' => ['ASSET'],
            default => [],
        };
        if (!in_array($accountType, $types, true)) return false;
        if ($role !== 'BANK_CASH') return true;
        if (!$transfer || !$transfer->funding_treasury_account_id) return false;
        return DB::table('finance_treasury_accounts')->where('id', $transfer->funding_treasury_account_id)
            ->where('company_code', $company)->where('is_active', true)->where('account_type','BANK')
            ->where('finance_coa_id', $legacyId)->exists();
    }

    private static function matches(string $company): array
    {
        $q = DB::table('finance_v11_company_coas as v')
            ->join('finance_chart_of_accounts as l', 'l.code', '=', 'v.code')
            ->where('v.company_code', $company)->where('v.is_active',true)
            ->where('v.is_postable',true)->where('v.is_header',false)
            ->where('l.is_active',true)->where('l.is_postable',true)
            ->orderBy('v.code')->limit(1501)->get([
                'v.id as v11_id','v.code','v.name as v11_name','l.id as legacy_id',
                'l.name as legacy_name','l.account_type',
            ]);
        if ($q->count() > 1500) throw new InvalidArgumentException('CoA candidate >1500; audit import before mapping.');
        return $q->map(static fn ($r): array => (array) $r)->all();
    }

    private static function bridges(string $company): array
    {
        $rows = DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code', $company)
            ->limit(1501)->get(['id','v11_coa_id','legacy_coa_id','is_active']);
        if ($rows->count() > 1500) throw new InvalidArgumentException('Bridge count >1500; audit I10.');
        $byV11 = []; $byLegacy = [];
        foreach ($rows as $bridge) {
            $byV11[(string)$bridge->v11_coa_id] = $bridge;
            $byLegacy[(string)$bridge->legacy_coa_id] = $bridge;
        }
        return [$byV11, $byLegacy, $rows->count()];
    }

    public function catalog(Request $request, string $company, string $id): array
    {
        self::ready();
        [$po, $transfer] = $this->context($request, $company, $id);
        $rawV11 = DB::table('finance_v11_company_coas')->where('company_code', $company)
            ->where('is_active',true)->where('is_postable',true)->where('is_header',false)->count();
        $rawLegacy = DB::table('finance_chart_of_accounts')->where('is_active',true)->where('is_postable',true)->count();
        $matched = self::matches($company);
        [$byV11, $byLegacy, $bridgeCount] = self::bridges($company);
        $candidates = ['AP_PO'=>[],'PO_COST_OR_ASSET'=>[],'BANK_CASH'=>[]];
        $already = 0; $collision = 0;
        foreach ($matched as $account) {
            $b1 = $byV11[(string)$account['v11_id']] ?? null;
            $b2 = $byLegacy[(string)$account['legacy_id']] ?? null;
            $same = $b1 && $b2 && $b1->id === $b2->id;
            $state = !$b1 && !$b2 ? 'READY_FOR_APPROVAL'
                : ($same && $b1->is_active ? 'ALREADY_BRIDGED'
                    : ($same ? 'INACTIVE_REQUIRES_REVIEW' : 'COLLISION_SAFE_STOP'));
            if ($state === 'ALREADY_BRIDGED') $already++;
            if ($state === 'COLLISION_SAFE_STOP') $collision++;
            foreach (array_keys($candidates) as $role) {
                if (!self::allowed($role, (string)$account['account_type'], (string)$account['legacy_id'], $transfer, $company)) continue;
                $candidates[$role][] = [
                    'v11_id'=>$account['v11_id'],'legacy_id'=>$account['legacy_id'],
                    'code'=>$account['code'],'name'=>$account['v11_name'],
                    'legacy_name'=>$account['legacy_name'],'account_type'=>$account['account_type'],
                    'bridge_status'=>$state,
                ];
            }
        }
        $missing = [];
        if (!$rawV11) $missing[] = 'V11_COA_NOT_IMPORTED_FOR_PT';
        if (!$rawLegacy) $missing[] = 'LEGACY_GL_COA_EMPTY';
        if (!$matched && $rawV11 && $rawLegacy) $missing[] = 'NO_ACTIVE_SAME_CODE_V11_TO_LEGACY';
        if ($transfer && !$transfer->funding_treasury_account_id) $missing[] = 'TRANSFER_TREASURY_NOT_SELECTED';
        if ($transfer && $transfer->funding_treasury_account_id && $candidates['BANK_CASH'] === []) {
            $missing[] = 'NO_SAME_CODE_V11_FOR_TRANSFER_TREASURY_GL';
        }
        return [
            'contract'=>self::CONTRACT,'mode'=>'BRIDGE_DIAGNOSTIC_READ_ONLY',
            'company_code'=>$company,'request_id'=>$id,'category_code'=>$po['category_code'],
            'stats'=>['postable_v11'=>$rawV11,'postable_legacy'=>$rawLegacy,
                'same_code_pairs'=>count($matched),'existing_bridges'=>$bridgeCount,
                'already_bridged_pairs'=>$already,'collision_pairs'=>$collision],
            'candidates'=>$candidates,'findings'=>$missing,
            'bridge_policy'=>'EXPLICIT_APPROVAL_SAME_CODE_ONLY',
            'policy_b_posting_gate'=>'UNAPPROVED', 'database_writes'=>0,'gp_drafts_created'=>0,
        ];
    }

    public function approve(Request $request, array $input): array
    {
        self::ready();
        $company=(string)$input['company_code']; $id=(string)$input['request_id'];
        [, $transfer, $actor] = $this->context($request, $company, $id);
        $role=(string)$input['role'];
        $v11Id=(string)$input['v11_coa_id']; $legacyId=(string)$input['legacy_coa_id'];
        $reason=trim((string)$input['reason']);
        if (mb_strlen($reason)<12 || mb_strlen($reason)>500) {
            throw new InvalidArgumentException('Alasan approval CoA minimal 12, maksimal 500 karakter.');
        }
        // Full live validation *inside the transaction* before each write.
        return DB::transaction(function () use ($company,$id,$actor,$role,$v11Id,$legacyId,$reason,$transfer): array {
            $pt = DB::table('finance_companies')->where('code',$company)->lockForUpdate()->first();
            if (!$pt || !$pt->is_active) throw new InvalidArgumentException('PT Finance tidak aktif.');
            $v = DB::table('finance_v11_company_coas')->where('id',$v11Id)->where('company_code',$company)
                ->where('is_active',true)->where('is_postable',true)->where('is_header',false)->lockForUpdate()->first();
            $l = DB::table('finance_chart_of_accounts')->where('id',$legacyId)->where('is_active',true)
                ->where('is_postable',true)->lockForUpdate()->first();
            if (!$v || !$l || (string)$v->code !== (string)$l->code
                || !self::allowed($role, (string)$l->account_type,$legacyId,$transfer,$company)) {
                throw new InvalidArgumentException('CoA tidak postable, kode V11/legacy berbeda, tipe akun/treasury salah, atau PT tidak cocok.');
            }
            $vBridge = DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code',$company)
                ->where('v11_coa_id',$v11Id)->lockForUpdate()->first();
            $lBridge = DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code',$company)
                ->where('legacy_coa_id',$legacyId)->lockForUpdate()->first();
            if (($vBridge && (string)$vBridge->legacy_coa_id !== $legacyId)
                || ($lBridge && (string)$lBridge->v11_coa_id !== $v11Id)
                || ($vBridge && $lBridge && $vBridge->id !== $lBridge->id)) {
                throw new InvalidArgumentException('CoA sudah memiliki bridge lain: SAFE STOP, tidak boleh remap otomatis.');
            }
            if ($vBridge && $vBridge->is_active) {
                return ['contract'=>self::CONTRACT,'status'=>'ALREADY_ACTIVE','id'=>$vBridge->id,
                    'database_writes'=>0,'gp_drafts_created'=>0,'policy_b_posting_gate'=>'UNAPPROVED'];
            }
            $bridgeId=(string)($vBridge?->id ?? Str::ulid());
            $payload = ['company_code'=>$company,'v11_coa_id'=>$v11Id,'legacy_coa_id'=>$legacyId,
                'is_active'=>true,'approval_reason'=>$reason,'approved_by_user_id'=>$actor,'updated_at'=>now()];
            if ($vBridge) DB::table('finance_v11_i10_coa_gl_bridges')->where('id',$bridgeId)->update($payload);
            else DB::table('finance_v11_i10_coa_gl_bridges')->insert(['id'=>$bridgeId,'created_at'=>now()]+$payload);
            DB::table('finance_v11_i10_bridge_audits')->insert([
                'id'=>(string)Str::ulid(),'bridge_id'=>$bridgeId,
                'action'=>$vBridge?'REACTIVATED':'APPROVED',
                'before_value'=>$vBridge?json_encode((array)$vBridge,JSON_THROW_ON_ERROR):null,
                'after_value'=>json_encode($payload,JSON_THROW_ON_ERROR),
                'actor_user_id'=>$actor,'created_at'=>now(),
            ]);
            return ['contract'=>self::CONTRACT,'status'=>'BRIDGE_APPROVED', 'id'=>$bridgeId,
                'role'=>$role,'company_code'=>$company,'request_id'=>$id,
                'database_writes'=>2,'gp_drafts_created'=>0,'policy_b_posting_gate'=>'UNAPPROVED',
                'note'=>'Bridge I10 disetujui. Pilih akun ini lagi pada mapping Policy B HF04. GL tetap terkunci.'];
        },3);
    }
}
