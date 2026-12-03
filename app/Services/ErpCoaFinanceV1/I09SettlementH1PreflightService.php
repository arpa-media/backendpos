<?php

namespace App\Services\ErpCoaFinanceV1;

use Carbon\CarbonImmutable;
use App\Services\ErpV11\I05OutletPaymentScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * I09: source-backed settlement H+1 preflight. No draft, bank receipt, journal,
 * general-posting, reversal, or permission writer. Posting requires separate
 * Finance + live-DB cutover approval because I06 crosswalk is PROPOSED only.
 */
final class I09SettlementH1PreflightService
{
    public const CONTRACT = 'ERP-COA-FINANCE-V1-I09';
    public const GATE = 'BLOCKED_PENDING_FINANCE_AND_LIVE_DB_SIGNOFF';
    private const SOURCES = [
        'finance_settlement_sources', 'finance_settlements', 'finance_reconciliations',
        'finance_reconciliation_postings', 'finance_journal_entries',
        I05OutletPaymentMappingService::MAP_TABLE, I05OutletPaymentMappingService::ALIAS_TABLE,
        I03CanonicalCoaService::MASTER, I06CanonicalGlBridgeService::MAP,
    ];
    private const ROLES = [
        'PAYMENT_SETTLEMENT', 'PAYMENT_BANK', 'PAYMENT_MDR_EXPENSE', 'PAYMENT_ADMIN_FEE',
        'PAYMENT_RECEIVABLE',
    ];

    public function __construct(private readonly I05OutletPaymentMappingService $mappings) {}

    public function allowed(Request $request, string $company): array
    {
        $this->mappings->assertReady($company);
        foreach (self::SOURCES as $table) {
            if (! Schema::hasTable($table)) {
                throw ValidationException::withMessages(['setup' => ["I09 memerlukan {$table}; verifikasi I03–I08 dan migrasi terkait."]]);
            }
        }
        return $this->mappings->allowedOutlets($request, $company);
    }

    public function catalog(string $company, array $allowed): array
    {
        return [
            'contract' => self::CONTRACT, 'company_code' => $company,
            'outlets' => DB::table('outlets')->whereIn('id', $allowed)->orderBy('name')
                ->get(['id', 'name'])->all(),
            'today' => CarbonImmutable::now('Asia/Makassar')->toDateString(),
            'business_timezone' => 'Asia/Makassar', 'default_marking' => 'UNMARKING',
            'receipt_proof_mode' => 'REFERENCE_FOR_PREVIEW_ONLY',
            'posting_armed' => false, 'read_only' => true,
            'production_readiness' => self::GATE,
            'combined_policy' => 'BKJB_MDMF_ONLY_APB_SEPARATE',
        ];
    }

    /** Only already-POSTED legacy source and matching reconciliation version. */
    private function postedSources(string $company, array $allowed)
    {
        return DB::table('finance_settlement_sources as s')
            ->join('finance_reconciliations as r', 'r.id', '=', 's.reconciliation_id')
            ->join('finance_reconciliation_postings as rp', 'rp.id', '=', 's.reconciliation_posting_id')
            ->join('finance_journal_entries as j', 'j.id', '=', 's.source_journal_entry_id')
            ->where('s.company_code', $company)->whereIn('s.outlet_id', $allowed)
            ->whereColumn('r.company_code', 's.company_code')
            ->whereColumn('r.outlet_id', 's.outlet_id')
            ->whereColumn('r.business_date', 's.business_date')
            ->whereColumn('r.posting_version', 's.posting_version')
            ->whereColumn('rp.posting_version', 's.posting_version')
            ->whereColumn('rp.marking', 's.marking')
            ->whereColumn('rp.journal_entry_id', 's.source_journal_entry_id')
            ->where('r.status', 'POSTED')->where('j.status', 'POSTED')
            ->whereNull('rp.reversal_journal_id')
            ->whereNull('j.reversal_of_journal_id')
            ->whereNull('j.reversal_journal_id');
    }

    public function sources(string $company, array $allowed, string $outlet, string $from,
        string $to, string $marking): array
    {
        $this->mappings->requireOutlet($company, $outlet, $allowed);
        if ($from > $to || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 31) {
            throw ValidationException::withMessages(['date_from' => ['Rentang source maksimal 31 hari.']]);
        }
        $rows = $this->postedSources($company, [$outlet])
            ->where('s.outlet_id', $outlet)->whereBetween('s.business_date', [$from, $to])
            ->where('s.marking', $marking)->whereIn('s.status', ['OPEN', 'PARTIAL', 'MAPPING_REQUIRED'])
            ->where('s.outstanding_amount', '>', 0)
            ->orderByDesc('s.business_date')->orderBy('s.id')->limit(50)
            ->get(['s.id', 's.reconciliation_no', 's.business_date', 's.expected_settlement_date',
                's.marking', 's.payment_method_id', 's.payment_method_name', 's.original_amount',
                's.settled_amount', 's.outstanding_amount', 's.status']);
        $ids = $rows->pluck('id')->all();
        $reserved = $this->draftReservations($ids);
        return ['contract' => self::CONTRACT, 'company_code' => $company, 'outlet_id' => $outlet,
            'items' => $rows->map(function ($r) use ($reserved): array {
                $outstanding = self::cents((string) $r->outstanding_amount);
                $available = max(0, $outstanding - ($reserved[(string) $r->id] ?? 0));
                return [...(array) $r, 'reserved_draft_amount' => self::money($reserved[(string) $r->id] ?? 0),
                    'available_amount' => self::money($available)];
            })->all(), 'limit' => 50, 'posting_armed' => false, 'db_writes' => 0];
    }

    /** Existing legacy single/bulk drafts reserve outstanding; do not promise them twice. */
    private function draftReservations(array $ids): array
    {
        if (!$ids) return [];
        $reserved = [];
        $singles = DB::table('finance_settlements')->whereIn('settlement_source_id', $ids)
            ->where('status', 'DRAFT')->groupBy('settlement_source_id')
            ->selectRaw('settlement_source_id, SUM(clearing_amount) as reserved')->get();
        foreach ($singles as $row) $reserved[(string) $row->settlement_source_id] = self::cents((string) $row->reserved);
        if (Schema::hasTable('finance_settlement_bulk_items') && Schema::hasTable('finance_settlement_batches')) {
            $bulks = DB::table('finance_settlement_bulk_items as bi')
                ->join('finance_settlement_batches as b', 'b.id', '=', 'bi.batch_id')
                ->whereIn('bi.settlement_source_id', $ids)->where('b.status', 'DRAFT')
                ->groupBy('bi.settlement_source_id')
                ->selectRaw('bi.settlement_source_id, SUM(bi.clearing_amount) as reserved')->get();
            foreach ($bulks as $row) {
                $key = (string) $row->settlement_source_id;
                $reserved[$key] = ($reserved[$key] ?? 0) + self::cents((string) $row->reserved);
            }
        }
        return $reserved;
    }

    public function preview(array $input, array $allowed): array
    {
        $company = $input['company_code']; $outlet = $input['outlet_id'];
        $this->mappings->requireOutlet($company, $outlet, $allowed);
        $ids = array_map(static fn ($item) => (string) $item['source_id'], $input['items']);
        if (count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['items' => ['Sumber settlement duplikat dalam batch.']]);
        }
        $rows = $this->postedSources($company, [$outlet])->where('s.outlet_id', $outlet)
            ->whereIn('s.id', $ids)->get(['s.*'])->keyBy('id');
        if ($rows->count() !== count($ids)) {
            throw ValidationException::withMessages(['items' => ['Source tidak POSTED, sudah direversal, atau di luar PT/outlet.']]);
        }
        $reserved = $this->draftReservations($ids);
        $issues = []; $selected = []; $group = null; $gross = 0;
        $latestBusinessDate = '0000-00-00'; $actualDate = $input['actual_bank_date'];
        foreach ($input['items'] as $item) {
            $source = $rows->get((string) $item['source_id']);
            $key = implode('|', [(string) $source->company_code, (string) $source->outlet_id,
                (string) $source->payment_method_id, (string) $source->marking]);
            if ($group !== null && $key !== $group) {
                throw ValidationException::withMessages(['items' => ['Bulk hanya satu PT, outlet, payment method dan marking.']]);
            }
            $group = $key;
            $cents = self::cents($item['amount']);
            if ($cents <= 0) throw ValidationException::withMessages(['items' => ['Jumlah parsial harus lebih besar dari nol.']]);
            $remaining = self::cents((string) $source->outstanding_amount)
                - ($reserved[(string) $source->id] ?? 0);
            if ($cents > $remaining) {
                throw ValidationException::withMessages(['items' => ['Jumlah melebihi outstanding setelah reservasi DRAFT. Refresh dan tinjau sumber.']]);
            }
            if (!in_array((string) $source->status, ['OPEN', 'PARTIAL', 'MAPPING_REQUIRED'], true)) {
                throw ValidationException::withMessages(['items' => ['Source SETTLED/REVERSED tidak boleh digunakan.']]);
            }
            $expected = max(CarbonImmutable::parse((string) $source->business_date)->addDay()->toDateString(),
                (string) $source->expected_settlement_date);
            if ($actualDate < $expected) $issues[] = 'BANK_DATE_BEFORE_EXPECTED_H1_OR_HN';
            if ($actualDate < (string) $source->business_date) $issues[] = 'BANK_DATE_BEFORE_BUSINESS_DATE';
            $latestBusinessDate = max($latestBusinessDate, (string) $source->business_date);
            $gross += $cents;
            $selected[] = ['source_id' => (string) $source->id,
                'allocation_id' => (string) $source->reconciliation_allocation_id,
                'reconciliation_no' => (string) $source->reconciliation_no,
                'business_date' => (string) $source->business_date, 'expected_bank_date' => $expected,
                'marking' => (string) $source->marking, 'source_journal_id' => (string) $source->source_journal_entry_id,
                'clearing_legacy_coa_id' => (string) $source->clearing_account_id,
                'original' => (string) $source->original_amount,
                'outstanding_before' => (string) $source->outstanding_amount,
                'reserved_drafts' => self::money($reserved[(string) $source->id] ?? 0),
                'proposed_partial' => self::money($cents),
                'remaining_after_preview' => self::money(max(0, $remaining - $cents))];
        }
        $first = $rows->get($ids[0]);
        $paymentId = (string) ($first->payment_method_id ?? '');
        if ($paymentId === '') $issues[] = 'SOURCE_PAYMENT_METHOD_ID_MISSING';
        $scope = I05OutletPaymentScope::forOutlets([$outlet])
            ->where('pm.id', $paymentId)->first(['pm.type', 'pm.name']);
        if (!$scope) $issues[] = 'PAYMENT_METHOD_NOT_ACTIVE_FOR_OUTLET';
        if (strtoupper((string) ($scope?->type ?? '')) === 'CASH') $issues[] = 'CASH_EXCLUDED_FROM_BANK_SETTLEMENT';

        $mdr = self::cents($input['mdr_amount'] ?? '0', true);
        $admin = self::cents($input['admin_amount'] ?? '0', true);
        $bank = self::cents($input['bank_received_amount'], true);
        if ($bank + $mdr + $admin !== $gross || $bank <= 0) {
            throw ValidationException::withMessages(['amounts' => ['Nilai bank masuk + MDR + admin harus tepat sama dengan clearing bruto.']]);
        }

        $alias = DB::table(I05OutletPaymentMappingService::ALIAS_TABLE)
            ->where('company_code', $company)->where('outlet_id', $outlet)
            ->where('is_active', true)->first(['company_outlet_code']);
        if (!$alias) $issues[] = 'I05_OUTLET_ALIAS_MISSING';
        $coas = DB::table(I05OutletPaymentMappingService::MAP_TABLE.' as m')
            ->join(I03CanonicalCoaService::MASTER.' as c', 'c.id', '=', 'm.canonical_coa_id')
            ->where('m.company_code', $company)->where('m.outlet_id', $outlet)
            ->where('m.payment_method_id', $paymentId)->where('m.is_active', true)
            ->where('c.company_code', $company)
            ->where('c.workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
            ->where('c.is_active', true)->where('c.is_postable', true)->where('c.is_header', false)
            ->whereIn('m.mapping_role', self::ROLES)
            ->get(['m.mapping_role', 'c.id', 'c.code', 'c.name']);
        $byRole = $coas->keyBy('mapping_role');
        foreach (self::ROLES as $role) {
            if (!$byRole->has($role)) $issues[] = 'I05_CANONICAL_ROLE_MISSING:'.$role;
        }
        $settlement = $byRole->get('PAYMENT_SETTLEMENT');
        if ($scope && $alias) {
            foreach (self::ROLES as $role) {
                $coa = $byRole->get($role);
                if (!$coa) continue;
                try {
                    $this->mappings->validateAccountRole($role,
                        (string) $coa->code, (string) $coa->name,
                        (string) $alias->company_outlet_code, $scope);
                } catch (ValidationException $e) { $issues[] = 'INVALID_I05_ROLE_OR_CHANNEL:'.$role; }
            }
        }
        if ($byRole->get('PAYMENT_RECEIVABLE')?->code !== '1040101') {
            $issues[] = 'RECEIVABLE_NOT_PIUTANG_USAHA_IDR';
        }
        if ($mdr > 0 && !$byRole->has('PAYMENT_MDR_EXPENSE')) $issues[] = 'MDR_ACCOUNT_REQUIRED';
        if ($admin > 0 && !$byRole->has('PAYMENT_ADMIN_FEE')) $issues[] = 'ADMIN_ACCOUNT_REQUIRED';
        $bankName = strtoupper((string) ($byRole->get('PAYMENT_BANK')?->name ?? ''));
        $adminCode = (string) ($byRole->get('PAYMENT_ADMIN_FEE')?->code ?? '');
        $expectedAdmin = str_contains($bankName, 'BCA') ? '9010201'
            : (str_contains($bankName, 'BRI') ? '9010202'
                : (str_contains($bankName, 'MANDIRI') ? '9010203' : ''));
        if ($expectedAdmin === '' || $expectedAdmin !== $adminCode) $issues[] = 'BANK_AND_ADMIN_FEE_MAPPING_MISMATCH';
        $channel = strtoupper((string) ($scope?->type ?? ''));
        $paymentName = strtolower((string) ($scope?->name ?? ''));
        $mdrCode = (string) ($byRole->get('PAYMENT_MDR_EXPENSE')?->code ?? '');
        if (($channel === 'QRIS' || str_contains($paymentName, 'qris')) && $mdrCode !== '6030301') {
            $issues[] = 'QRIS_MDR_CODE_MISMATCH';
        } elseif ((in_array($channel, ['CARD','EDC'], true) || str_contains($paymentName, 'edc'))
            && $mdrCode !== '6030302') {
            $issues[] = 'EDC_MDR_CODE_MISMATCH';
        }

        // I06 review-only crosswalks remain PROPOSED/inactive; no automatic GL cutover.
        $canonicalIds = $coas->pluck('id')->all();
        $crosswalks = DB::table(I06CanonicalGlBridgeService::MAP)
            ->where('company_code', $company)->whereIn('canonical_coa_id', $canonicalIds)
            ->get(['canonical_coa_id', 'legacy_coa_id', 'status', 'is_active'])
            ->keyBy('canonical_coa_id');
        foreach (['PAYMENT_SETTLEMENT', 'PAYMENT_BANK', 'PAYMENT_MDR_EXPENSE', 'PAYMENT_ADMIN_FEE'] as $role) {
            $coa = $byRole->get($role);
            if (!$coa || ($role === 'PAYMENT_MDR_EXPENSE' && $mdr === 0)
                || ($role === 'PAYMENT_ADMIN_FEE' && $admin === 0)) continue;
            $cross = $crosswalks->get($coa->id);
            if (!$cross || $cross->status !== 'APPROVED' || !(bool) $cross->is_active) {
                $issues[] = 'I06_GL_CROSSWALK_NOT_APPROVED:'.$role;
            }
            if ($role === 'PAYMENT_SETTLEMENT') {
                foreach ($selected as $source) {
                    if (!$cross || (string) $cross->legacy_coa_id !== $source['clearing_legacy_coa_id']) {
                        $issues[] = 'SOURCE_CLEARING_ACCOUNT_CROSSWALK_MISMATCH';
                    }
                }
            }
        }

        if (Schema::hasTable('finance_v11_i12_settlement_allocations')
            && Schema::hasTable('finance_v11_i12_settlements')) {
            $otherEngine = DB::table('finance_v11_i12_settlement_allocations as a')
                ->join('finance_v11_i12_settlements as b', 'b.id', '=', 'a.settlement_id')
                ->whereIn('a.reconciliation_allocation_id', array_column($selected, 'allocation_id'))
                ->whereIn('b.status', ['DRAFT', 'POSTED'])->exists();
            if ($otherEngine) $issues[] = 'V11_ACTIVE_SETTLEMENT_FOR_SOURCE';
            $duplicateBankRef = DB::table('finance_v11_i12_settlements')
                ->where('company_code', $company)->where('outlet_id', $outlet)
                ->where('bank_reference', $input['bank_reference'])
                ->whereIn('status', ['DRAFT', 'POSTED'])->exists();
            if ($duplicateBankRef) $issues[] = 'BANK_REFERENCE_ALREADY_IN_V11_SETTLEMENT';
        }
        if (CarbonImmutable::parse($actualDate)->isAfter(CarbonImmutable::now('Asia/Makassar')->toDateString())) {
            $issues[] = 'BANK_RECEIPT_DATE_IN_FUTURE';
        }
        // Text references do not constitute verified bank statements.
        $issues[] = 'BANK_PROOF_NOT_INDEPENDENTLY_VERIFIED';
        $issues[] = 'I06_POSTING_CUTOVER_NOT_ARMED';

        $lines = [];
        foreach ([
            ['PAYMENT_BANK', $bank, 0], ['PAYMENT_MDR_EXPENSE', $mdr, 0],
            ['PAYMENT_ADMIN_FEE', $admin, 0], ['PAYMENT_SETTLEMENT', 0, $gross],
        ] as [$role, $debit, $credit]) {
            if (!$debit && !$credit) continue;
            $coa = $byRole->get($role);
            $lines[] = ['role' => $role, 'canonical_coa_id' => $coa?->id,
                'code' => $coa?->code, 'name' => $coa?->name ?? 'BELUM DIMAPPING',
                'debit' => self::money($debit), 'credit' => self::money($credit)];
        }
        $fingerprint = hash('sha256', json_encode([
            'company' => $company, 'outlet' => $outlet, 'payment' => $paymentId,
            'actual_bank_date' => $actualDate, 'bank_reference' => $input['bank_reference'],
            'bank_evidence_reference' => $input['bank_evidence_reference'],
            'selected' => $selected, 'lines' => $lines,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return [
            'contract' => self::CONTRACT, 'mode' => 'SOURCE_BACKED_READ_ONLY_PREFLIGHT',
            'company_code' => $company, 'outlet_id' => $outlet,
            'payment_method_id' => $paymentId, 'payment_method_name' => (string) $first->payment_method_name,
            'marking' => (string) $first->marking, 'business_date_latest' => $latestBusinessDate,
            'actual_bank_date' => $actualDate, 'bank_reference' => $input['bank_reference'],
            'gross_amount' => self::money($gross), 'bank_received_amount' => self::money($bank),
            'mdr_amount' => self::money($mdr), 'admin_amount' => self::money($admin),
            'total_debit' => self::money($gross), 'total_credit' => self::money($gross),
            'balanced' => true, 'lines' => $lines,
            'reversal_preview' => array_map(static fn ($line): array => [
                ...$line, 'debit' => $line['credit'], 'credit' => $line['debit']], $lines),
            'sources' => $selected, 'source_fingerprint' => $fingerprint,
            'blockers' => array_values(array_unique($issues)),
            'posting_armed' => false, 'production_readiness' => self::GATE,
            'db_writes' => 0, 'journal_writes' => 0, 'bank_receipt_writes' => 0,
            'note' => 'Simulasi saja. Dr Bank+MDR+Admin / Cr Settlement clearing. Tidak ada revenue kedua atau pelunasan dua kali.',
        ];
    }

    public static function cents(mixed $value, bool $allowZero = false): int
    {
        $s = trim((string) $value);
        if (! preg_match('/^(?:0|[1-9][0-9]{0,10})(?:\.[0-9]{1,2})?$/D', $s)) {
            throw ValidationException::withMessages(['amounts' => ['Nominal harus desimal presisi 2 digit, non-negatif, tanpa exponent.']]);
        }
        [$integer, $fraction] = array_pad(explode('.', $s, 2), 2, '');
        $cents = (int) $integer * 100 + (int) str_pad($fraction, 2, '0');
        if (!$allowZero && $cents === 0) throw ValidationException::withMessages(['amounts' => ['Nominal harus > 0.']]);
        return $cents;
    }

    public static function money(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
