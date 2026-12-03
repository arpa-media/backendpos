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
 * Proposed Policy B CoA mapping and scoped preposting evidence audit.
 * ABSOLUTELY NO I14 STAGE / GENERAL POSTING / JOURNAL / GL WRITES.
 * PO issuance does not establish recognition of an accounting liability.
 */
final class ErpPdFlowV2I07Hf04PolicyBService
{
    public const CONTRACT = 'ERP-PD-FLOW-V2-I07-HF04';
    private const MAP = 'finance_pd_v2_policy_b_maps';
    private const AUDIT = 'finance_pd_v2_policy_b_map_audits';
    private const ROLES = ['AP_PO','PO_COST_OR_ASSET','BANK_CASH'];
    private const REQUIRED = [
        self::MAP, self::AUDIT, 'finance_v11_company_coas',
        'finance_v11_i10_coa_gl_bridges', 'finance_chart_of_accounts',
        'finance_companies',
        'finance_treasury_accounts', 'pur_v2_disbursements',
        'finance_v11_i14_events', 'finance_general_postings',
        'pur_v2_ap_liabilities', 'pur_v2_finance_settlements',
        'pur_v2_settlement_legs',
    ];

    public function __construct(private readonly I25PoCommitmentReadService $source) {}

    private static function ready(): void
    {
        foreach (self::REQUIRED as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException("I07-HF04 migration/source missing: {$table}");
        }
    }

    private static function actor(Request $request): string
    {
        $user = $request->user();
        if (!$user || !$user->is_active) throw new AuthorizationException('Akun Backoffice tidak aktif.');
        $name = strtolower((string) ($user->currentAccessToken()?->name ?? ''));
        if ($name === 'pos' || str_starts_with($name, 'pos:')) {
            throw new AuthorizationException('Token Android POS tidak berhak mengakses mapping Finance.');
        }
        return (string) $user->id;
    }

    private function scopedPo(Request $request, string $company, string $id): array
    {
        self::actor($request);
        $result = $this->source->list($request, $company, 10, $id);
        $items = $result['items'] ?? [];
        if (count($items) !== 1 || (string) ($items[0]['request_id'] ?? '') !== $id) {
            // No existence leak: documents outside the logged-in outlet/PT scope
            // are indistinguishable from absent documents at this layer.
            throw new AuthorizationException('Dokumen tidak tersedia dalam scope Finance PT/Outlet akun ini.');
        }
        return $items[0];
    }

    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private static function cents(mixed $amount): int
    {
        return ErpPdFlowV2I06JournalSimulator::cents($amount);
    }

    /** Company-scoped V11 ledger crosswalk, never trust posted ID alone. */
    private static function accounts(string $company): array
    {
        $rows = DB::table('finance_v11_i10_coa_gl_bridges as b')
            ->join('finance_v11_company_coas as c', 'c.id', '=', 'b.v11_coa_id')
            ->join('finance_chart_of_accounts as l', 'l.id', '=', 'b.legacy_coa_id')
            ->where('b.company_code', $company)->where('c.company_code', $company)
            ->where('b.is_active', true)->where('c.is_active', true)
            ->where('c.is_header', false)->where('c.is_postable', true)
            ->where('l.is_active', true)->where('l.is_postable', true)
            ->whereColumn('c.code', 'l.code')
            ->orderBy('c.code')->limit(1501)
            ->get(['c.id','c.code','c.name','l.account_type','l.id as legacy_coa_id']);
        if ($rows->count() > 1500) throw new InvalidArgumentException('Terlalu banyak COA bridge; audit V11 dahulu.');
        return $rows->map(static fn ($r): array => (array) $r)->all();
    }

    private static function descriptor(array $po, ?object $transfer, string $role): array
    {
        return [
            'role' => $role,
            'category' => $role === 'PO_COST_OR_ASSET' ? (string) $po['category_code'] : '',
            'treasury' => $role === 'BANK_CASH' ? (string) ($transfer?->funding_treasury_account_id ?? '') : '',
        ];
    }

    private static function key(string $company, ?string $outlet, array $d): string
    {
        return hash('sha256', implode('|', [$company, $outlet ?: 'PT', $d['role'], $d['category'], $d['treasury']]));
    }

    /** Outlet mapping overrides corporate default, with no cross-PT fallback. */
    private static function effectiveMap(string $company, ?string $outlet, array $descriptor): ?object
    {
        $base = DB::table(self::MAP)->where('company_code', $company)
            ->where('role', $descriptor['role'])->where('category_code', $descriptor['category'])
            ->where('treasury_account_id', $descriptor['treasury'])->where('is_active', true);
        if ($outlet !== null) {
            $local = (clone $base)->where('outlet_id', $outlet)->get();
            if ($local->count() > 1) throw new InvalidArgumentException('Mapping outlet ganda: audit diperlukan.');
            if ($local->count() === 1) return $local->first();
        }
        $corporate = (clone $base)->whereNull('outlet_id')->get();
        if ($corporate->count() > 1) throw new InvalidArgumentException('Mapping PT ganda: audit diperlukan.');
        return $corporate->first();
    }

    private static function validAccount(array $account, string $role, ?object $transfer, string $company): bool
    {
        $type = (string) $account['account_type'];
        $allowed = match ($role) {
            'AP_PO' => ['LIABILITY'],
            'BANK_CASH' => ['ASSET'],
            default => ['ASSET','EXPENSE','OTHER_EXPENSE'],
        };
        if (!in_array($type, $allowed, true)) return false;
        if ($role === 'BANK_CASH') {
            if (!$transfer || !$transfer->funding_treasury_account_id) return false;
            return DB::table('finance_treasury_accounts')
                ->where('id', $transfer->funding_treasury_account_id)
                ->where('company_code', $company)->where('account_type', 'BANK')
                ->where('is_active', true)
                ->where('finance_coa_id', (string) $account['legacy_coa_id'])->exists();
        }
        return true;
    }

    private static function transfer(string $id, string $company, string $poId): ?object
    {
        $rows = DB::table('pur_v2_disbursements')->where('request_id', $id)->limit(2)->get();
        if ($rows->count() > 1) throw new InvalidArgumentException('Transfer ganda; audit I26 wajib.');
        $transfer = $rows->first();
        if ($transfer && ((string) $transfer->company_code !== $company
            || (string) $transfer->purchase_order_id !== $poId)) {
            throw new InvalidArgumentException('Transfer silang PT/PO; audit I26 wajib.');
        }
        return $transfer;
    }

    public function preview(Request $request, string $company, string $id): array
    {
        self::ready();
        $po = $this->scopedPo($request, $company, $id);
        $outlet = $po['outlet_id'] ?: null;
        $transfer = self::transfer($id, $company, (string) $po['purchase_order_id']);
        $accounts = self::accounts($company);
        $byId = array_column($accounts, null, 'id');
        $maps = []; $issues = [];
        foreach (self::ROLES as $role) {
            $descriptor = self::descriptor($po, $transfer, $role);
            $map = self::effectiveMap($company, $outlet, $descriptor);
            $localRevision = DB::table(self::MAP)
                ->where('mapping_key', self::key($company, $outlet, $descriptor))->value('revision');
            $coa = $map ? ($byId[(string) $map->v11_coa_id] ?? null) : null;
            $valid = $coa && self::validAccount($coa, $role, $transfer, $company);
            $maps[$role] = [
                'role' => $role, 'v11_coa_id' => $map ? (string) $map->v11_coa_id : null,
                'revision' => $map ? (int) $map->revision : 0,
                'writable_revision' => (int) ($localRevision ?? 0),
                'scope' => $map ? ($map->outlet_id === null ? 'PT' : 'OUTLET') : 'NOT_CONFIGURED',
                'status' => !$map ? 'MISSING' : ($valid ? 'VALIDATED_BRIDGE' : 'INVALID_CROSSWALK_OR_TYPE'),
                'category' => $descriptor['category'], 'treasury_account_id' => $descriptor['treasury'],
                'coa_code' => $valid ? $coa['code'] : null,
            ];
            if (!$valid) $issues[] = 'POLICY_B_'. $role .'_'. $maps[$role]['status'];
        }
        $released = $transfer && $transfer->status === 'RELEASED';
        $proof = $released && $transfer->proof_sha256 && $transfer->proof_storage_path
            && $transfer->release_event_id && $transfer->bank_transfer_reference;
        $poAmount = self::cents($po['amount']);
        $paidAmount = $released ? self::cents($transfer->amount) : 0;
        if ($released && !$proof) $issues[] = 'TRANSFER_PROOF_I26_VALIDATION_REQUIRED';
        if ($released && $proof) $issues[] = 'TRANSFER_PROOF_CONTENT_I26_VERIFICATION_REQUIRED';
        if ($released && $paidAmount !== $poAmount) $issues[] = 'PARTIAL_OR_DIFFERENT_TRANSFER_REQUIRES_AP_RECONCILIATION';
        if ($released && !$transfer->funding_treasury_account_id) $issues[] = 'TREASURY_BANK_NOT_SELECTED';
        if ($released && $transfer->bank_transfer_reference
            && DB::table('pur_v2_disbursements')->where('company_code', $company)
                ->where('bank_transfer_reference', (string) $transfer->bank_transfer_reference)
                ->where('request_id', '<>', $id)->exists()) {
            $issues[] = 'DUPLICATE_BANK_REFERENCE_ACROSS_PRV2';
        }
        if ($po['provisional_ap_amount'] === null || self::cents($po['provisional_ap_amount']) !== $poAmount) {
            $issues[] = 'PROVISIONAL_AP_AMOUNT_REVIEW_REQUIRED';
        }

        // Only code/document facts. Never infer that a PO constitutes delivery,
        // completed services, or an accounting liability.
        $issues[] = 'PO_RECOGNITION_EVIDENCE_AND_CUTOFF_REVIEW_REQUIRED';
        $issues[] = 'POLICY_B_APPROVAL_REQUIRED_PER_PT_CATEGORY';
        $legacy = DB::table('finance_v11_i14_events')->where('request_id', $id)
            ->whereIn('stage', ['ADVANCE','REALIZATION','SHORTFALL_ADVANCE','SURPLUS_REFUND'])
            ->whereIn('status', ['DRAFT','POSTED'])->exists()
            || DB::table('pur_v2_settlement_legs as l')
                ->join('pur_v2_finance_settlements as s', 's.id', '=', 'l.settlement_id')
                ->where('s.request_id', $id)->exists()
            || DB::table('pur_v2_ap_liabilities')->where('request_id', $id)
                ->whereNotIn('gl_posting_status', ['NOT_POSTED','NO_AP_GL'])->exists()
            || DB::table('finance_general_postings')->where('company_code', $company)
                ->where('source_key', 'like', '%'.$id.'%')->whereIn('status',['DRAFT','POSTED'])->exists();
        if ($legacy) $issues[] = 'I14_LEGACY_GP_OR_GL_RECONCILIATION_REQUIRED';
        $issues = array_values(array_unique($issues));

        $asLine = static fn (string $role, string $debit, string $credit): array => [
            'role' => $role, 'coa_code' => $maps[$role]['coa_code'],
            'v11_coa_id' => $maps[$role]['v11_coa_id'], 'debit' => $debit, 'credit' => $credit,
        ];
        $zero = '0.00';
        $poLines = [$asLine('PO_COST_OR_ASSET', self::money($poAmount), $zero),
            $asLine('AP_PO', $zero, self::money($poAmount))];
        $paymentLines = $released ? [$asLine('AP_PO', self::money($paidAmount), $zero),
            $asLine('BANK_CASH', $zero, self::money($paidAmount))] : [];
        return [
            'contract' => self::CONTRACT, 'mode' => 'SAFE_PREPOSTING_ONLY',
            'company_code' => $company, 'request_id' => $id,
            'request_number' => $po['request_number'], 'order_number' => $po['order_number'],
            'category_code' => $po['category_code'], 'outlet_id' => $outlet,
            'policy_target' => 'PROPOSED_PO_ACCRUAL_V1', 'policy_approval' => 'UNAPPROVED',
            'mapping' => $maps,
            'accounts' => array_values(array_map(static fn (array $a): array => [
                'id' => $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'account_type' => $a['account_type'],
            ], $accounts)),
            'treasury_selected' => $transfer?->funding_treasury_account_id,
            'issues' => $issues,
            'stages' => [
                ['stage' => 'PO_ISSUED_ACCRUAL', 'status' => 'SIMULATION_BLOCKED',
                    'source_key_preview' => 'PURV2:POLICY_B_V1:'.$id.':PO_ISSUED_ACCRUAL',
                    'total_debit' => self::money($poAmount), 'total_credit' => self::money($poAmount),
                    'lines' => $poLines, 'gp_status' => 'NOT_CREATED', 'gl_status' => 'NOT_POSTED'],
                ['stage' => 'FUNDS_RELEASED_AP_PAYMENT',
                    'status' => $released ? 'SIMULATION_BLOCKED' : 'AWAIT_FUNDS_RELEASED',
                    'source_key_preview' => 'PURV2:POLICY_B_V1:'.$id.':FUNDS_RELEASED_AP_PAYMENT',
                    'total_debit' => $released ? self::money($paidAmount) : $zero,
                    'total_credit' => $released ? self::money($paidAmount) : $zero,
                    'lines' => $paymentLines, 'gp_status' => 'NOT_CREATED', 'gl_status' => 'NOT_POSTED'],
            ],
            'preposting_gate' => 'BLOCKED_POLICY_UNAPPROVED',
            'gp_drafts_created' => 0, 'database_writes' => 0,
            'note' => 'Mapping Policy B terpisah dari I14 ADVANCE. Simulasi dua jurnal tidak berarti GP DRAFT. Tidak ada endpoint stage/post/approve dalam HF04.',
        ];
    }

    public function saveMap(Request $request, array $input): array
    {
        self::ready();
        $company = (string) $input['company_code'];
        $id = (string) $input['request_id'];
        $actor = self::actor($request);
        $po = $this->scopedPo($request, $company, $id);
        $outlet = $po['outlet_id'] ?: null;
        $transfer = self::transfer($id, $company, (string) $po['purchase_order_id']);
        $role = (string) $input['role'];
        if (!in_array($role, self::ROLES, true)) throw new InvalidArgumentException('Role Policy B tidak dikenal.');
        $descriptor = self::descriptor($po, $transfer, $role);
        if ($role === 'BANK_CASH' && $descriptor['treasury'] === '') {
            throw new InvalidArgumentException('Bank hanya dapat dimapping setelah rekening treasury sumber ditentukan.');
        }
        $accounts = array_column(self::accounts($company), null, 'id');
        $coa = $accounts[(string) $input['v11_coa_id']] ?? null;
        if (!$coa || !self::validAccount($coa, $role, $transfer, $company)) {
            throw new InvalidArgumentException('COA tidak postable, tidak aktif, tidak bridge ke legacy PT, tipe salah, atau tidak cocok rekening treasury.');
        }
        $key = self::key($company, $outlet, $descriptor);
        $expected = (int) $input['expected_revision'];

        return DB::transaction(function () use ($company, $id, $actor, $po, $outlet, $descriptor, $key, $expected, $coa): array {
            // Serialize first-time mapping creation within a PT; a missing-key
            // lock alone is not portable across MySQL isolation levels.
            $companyLock = DB::table('finance_companies')->where('code', $company)->lockForUpdate()->first();
            if (!$companyLock || !$companyLock->is_active) {
                throw new InvalidArgumentException('PT Finance tidak aktif; mapping tidak disimpan.');
            }
            $old = DB::table(self::MAP)->where('mapping_key', $key)->lockForUpdate()->first();
            $revision = $old ? (int) $old->revision : 0;
            if ($revision !== $expected) throw new InvalidArgumentException('Mapping berubah; refresh dan review sebelum simpan.');
            if ($old && (string) $old->v11_coa_id === (string) $coa['id']) {
                return ['status'=>'UNCHANGED','role'=>$descriptor['role'],'revision'=>$revision,'database_writes'=>0,'gp_drafts_created'=>0];
            }
            if (DB::table('finance_general_postings')->where('company_code', $company)
                ->where('source_key', 'like', 'PURV2:POLICY_B_V1:%')->whereIn('status',['DRAFT','POSTED'])->exists()) {
                throw new InvalidArgumentException('Sudah ada GP Policy B pada PT; mapping terkunci sampai rekonsiliasi.');
            }
            $next = $revision + 1;
            $payload = [
                'company_code'=>$company, 'outlet_id'=>$outlet,
                'category_code'=>$descriptor['category'], 'role'=>$descriptor['role'],
                'treasury_account_id'=>$descriptor['treasury'], 'v11_coa_id'=>(string)$coa['id'],
                'revision'=>$next, 'is_active'=>true, 'updated_by_user_id'=>$actor, 'updated_at'=>now(),
            ];
            if ($old) DB::table(self::MAP)->where('id',$old->id)->update($payload);
            else DB::table(self::MAP)->insert(['id'=>(string)Str::ulid(),'mapping_key'=>$key,'created_at'=>now()]+$payload);
            DB::table(self::AUDIT)->insert([
                'id'=>(string)Str::ulid(),'mapping_key'=>$key,'company_code'=>$company,
                'request_id'=>$id, 'previous_coa_id'=>$old?->v11_coa_id,
                'new_coa_id'=>(string)$coa['id'], 'revision'=>$next,
                'actor_user_id'=>$actor,'action'=>$old ? 'UPDATED' : 'CREATED','created_at'=>now(),
            ]);
            return ['status'=>'MAPPING_SAVED','role'=>$descriptor['role'],'revision'=>$next,
                'scope'=>$outlet === null ? 'PT' : 'OUTLET','database_writes'=>2,
                'gp_drafts_created'=>0, 'gl_posted'=>false,
                'note'=>'Mapping saja; policy approval & recognition evidence tetap blocking.'];
        }, 3);
    }
}
