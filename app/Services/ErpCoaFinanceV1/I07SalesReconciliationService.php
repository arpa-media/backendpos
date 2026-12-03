<?php

namespace App\Services\ErpCoaFinanceV1;

use App\Services\Finance\FinanceReconciliationSourceService;
use App\Services\ErpV11\I05OutletPaymentScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * I07 is a source-backed, strictly read-only canonical preview.
 * There is intentionally no stage/post/reversal API until I06 live-FK cutover is signed off.
 */
final class I07SalesReconciliationService
{
    public const CONTRACT = 'ERP-COA-FINANCE-V1-I07';
    public const GATE = 'BLOCKED_PENDING_FINANCE_AND_LIVE_DB_SIGNOFF';
    private const SOURCES = ['finance_reconciliations', 'finance_reconciliation_scope_summaries',
        'finance_reconciliation_payment_allocations', 'finance_reconciliation_payments',
        'finance_reconciliation_postings', I05OutletPaymentMappingService::ALIAS_TABLE,
        I05OutletPaymentMappingService::MAP_TABLE, I03CanonicalCoaService::MASTER];

    public function __construct(
        private readonly I05OutletPaymentMappingService $mappings,
        private readonly FinanceReconciliationSourceService $source,
    ) {}

    public function allowed(Request $request, string $company): array
    {
        foreach (self::SOURCES as $table) {
            if (! Schema::hasTable($table)) {
                throw ValidationException::withMessages(['setup' => ["I07 memerlukan tabel {$table}. Instal I03–I06 dan migrasi Finance terlebih dahulu."]]);
            }
        }
        $this->mappings->assertReady($company);
        return $this->mappings->allowedOutlets($request, $company);
    }

    public function options(string $company, array $allowed): array
    {
        return ['contract' => self::CONTRACT, 'company_code' => $company,
            'posting_armed' => false, 'read_only' => true, 'production_readiness' => self::GATE,
            'marking_default' => 'UNMARKING', 'combined_policy' => 'BKJB_MDMF_ONLY_APB_SEPARATE',
            'outlets' => DB::table('outlets')->whereIn('id', $allowed)->orderBy('name')
                ->get(['id', 'name'])->all()];
    }

    public function list(string $company, array $allowed, string $businessDate, ?string $outlet): array
    {
        if ($outlet && ! in_array($outlet, $allowed, true)) abort(403, 'Outlet di luar scope Finance.');
        $q = DB::table('finance_reconciliations as r')->join('outlets as o', 'o.id', '=', 'r.outlet_id')
            ->where('r.company_code', $company)->where('r.business_date', $businessDate)
            ->whereIn('r.outlet_id', $allowed);
        if ($outlet) $q->where('r.outlet_id', $outlet);
        return $q->orderBy('o.name')->limit(50)->get(['r.id', 'r.reconciliation_no', 'r.outlet_id',
            'o.name as outlet_name', 'r.business_date', 'r.status', 'r.unresolved_payment_count',
            'r.source_fingerprint', 'r.updated_at'])->map(fn ($r) => (array) $r)->all();
    }

    public function preview(string $id, string $company, array $allowed, string $marking): array
    {
        $r = DB::table('finance_reconciliations')->where('id', $id)
            ->where('company_code', $company)->whereIn('outlet_id', $allowed)->first();
        if (! $r) abort(404, 'Reconciliation tidak ditemukan dalam PT/scope Anda.');

        // Recompute only on explicit preview; this follows the POS business-date window
        // and overhandle/approved-void logic, never a browser/server calendar-day guess.
        try {
            $current = $this->source->build((string) $r->outlet_id, (string) $r->business_date);
        } catch (Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['source' => ['SOURCE_VERIFICATION_UNAVAILABLE: verifikasi POS/Overhandle gagal. Preview tidak dipercaya.']]);
        }
        $sourceOk = hash_equals((string) $r->source_fingerprint, (string) ($current['source_fingerprint'] ?? ''))
            && (string) ($current['company_code'] ?? '') === $company
            && (string) ($current['overhandle']['report_id'] ?? '') === (string) ($r->overhandle_report_id ?? '');
        $common = [];
        if (! $sourceOk) $common[] = 'SOURCE_FINGERPRINT_CHANGED_REFRESH_REQUIRED';
        if ((string) $r->status !== 'DRAFT') $common[] = 'RECONCILIATION_NOT_DRAFT';
        if (! (bool) $r->has_overhandle || ! $r->overhandle_report_id) $common[] = 'CLOSING_OVERHANDLE_REQUIRED';
        if ((int) $r->unresolved_payment_count !== 0) $common[] = 'PAYMENT_ACTUAL_UNRESOLVED';
        if (Schema::hasTable('finance_v11_i11_sales_recon_links')
            && DB::table('finance_v11_i11_sales_recon_links')->where('reconciliation_id', $id)->exists()) {
            $common[] = 'V11_GENERAL_POSTING_DRAFT_EXISTS';
        }

        $alias = DB::table(I05OutletPaymentMappingService::ALIAS_TABLE)->where('company_code', $company)
            ->where('outlet_id', $r->outlet_id)->where('is_active', true)->first(['company_outlet_code']);
        if (! $alias) $common[] = 'OUTLET_ALIAS_I05_MISSING';
        $outCode = (string) ($alias->company_outlet_code ?? '');
        $taxCode = preg_match('/^OUT(\d{2})$/', $outCode, $parts) ? '20402'.$parts[1] : '';
        $requiredCodes = ['1040101', '4010201', '7030804', '9010599', '4010101', '4010102',
            '4010103', '4010104', '4010105', '4010106', '4010199'];
        if ($taxCode !== '') $requiredCodes[] = $taxCode;
        $coas = DB::table(I03CanonicalCoaService::MASTER)->where('company_code', $company)
            ->where('workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
            ->where('is_active', true)->where('is_header', false)->where('is_postable', true)
            ->whereIn('code', $requiredCodes)->get(['id', 'code', 'name'])->keyBy('code');
        if (! isset($coas['1040101'])) $common[] = 'RECEIVABLE_1040101_NOT_POSTABLE';
        if (! isset($coas['4010201'])) $common[] = 'DISCOUNT_4010201_NOT_POSTABLE';
        if ($taxCode === '' || ! isset($coas[$taxCode])
            || (string) $coas[$taxCode]->name !== 'Pajak Daerah Terutang '.$outCode) {
            $common[] = 'OUTLET_TAX_20402XX_UNRESOLVED';
        }

        // Single bounded lookup for active I05 mappings, including validated canonical leaves.
        $paymentMaps = DB::table(I05OutletPaymentMappingService::MAP_TABLE.' as m')
            ->join(I03CanonicalCoaService::MASTER.' as c', 'c.id', '=', 'm.canonical_coa_id')
            ->where('m.company_code', $company)->where('m.outlet_id', $r->outlet_id)
            ->where('m.is_active', true)->where('c.company_code', $company)
            ->where('c.workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
            ->where('c.is_postable', true)->where('c.is_header', false)->where('c.is_active', true)
            ->whereIn('m.mapping_role', ['PAYMENT_RECEIVABLE', 'PAYMENT_SETTLEMENT'])
            ->get(['m.payment_method_id', 'm.mapping_role', 'c.id as coa_id', 'c.code', 'c.name']);
        $maps = [];
        foreach ($paymentMaps as $m) $maps[$m->payment_method_id][$m->mapping_role] = $m;

        $wanted = $marking === 'ALL' ? ['UNMARKING', 'MARKING'] : [$marking];
        $summaries = DB::table('finance_reconciliation_scope_summaries')->where('reconciliation_id', $id)
            ->whereIn('marking', $wanted)->orderBy('marking')->get();
        $allocations = DB::table('finance_reconciliation_payment_allocations as a')
            ->join('finance_reconciliation_payments as p', 'p.id', '=', 'a.reconciliation_payment_id')
            ->where('a.reconciliation_id', $id)->whereIn('a.marking', $wanted)
            ->orderBy('p.sort_order')->get(['a.marking', 'p.payment_method_id', 'p.payment_method_name',
                'a.effective_actual_amount']);
        $activeMethods = I05OutletPaymentScope::forOutlets([(string) $r->outlet_id])
            ->where('opm.outlet_id', $r->outlet_id)
            ->get(['pm.id', 'pm.name', 'pm.type'])->keyBy('id');
        $activePosting = DB::table('finance_reconciliation_postings')->where('reconciliation_id', $id)
            ->whereIn('marking', $wanted)->whereNull('reversal_journal_id')->pluck('marking')->all();
        $result = [];
        foreach ($summaries as $s) {
            $issues = $common;
            if (in_array((string) $s->marking, $activePosting, true)) $issues[] = 'JOURNAL_ALREADY_POSTED';
            $actual = self::cents($s->effective_actual_total);
            $discount = self::cents($s->discount_total);
            $tax = self::cents($s->tax_total);
            $rounding = self::cents($s->rounding_total, true);
            $revenue = $actual + $discount - $tax - $rounding;
            if ($revenue < 0) $issues[] = 'NEGATIVE_REVENUE_REQUIRES_CREDIT_NOTE';
            if ($actual !== self::cents($s->pos_total)
                && mb_strlen(trim((string) ($r->note ?? ''))) < 10) $issues[] = 'ACTUAL_VARIANCE_REASON_REQUIRED';

            $sales = []; $clearing = []; $allocated = 0; $noncash = 0;
            foreach ($allocations->where('marking', $s->marking) as $a) {
                $amount = self::cents($a->effective_actual_amount, true);
                if ($amount === 0) continue;
                if ($amount < 0) { $issues[] = 'NEGATIVE_PAYMENT_REQUIRES_REVERSAL'; continue; }
                $allocated += $amount;
                $idMethod = (string) ($a->payment_method_id ?? '');
                $method = (string) $a->payment_method_name;
                if ($idMethod === '') { $issues[] = 'PAYMENT_METHOD_ID_MISSING'; }
                $activeMethod = $activeMethods->get($idMethod);
                if (! $activeMethod) $issues[] = 'PAYMENT_METHOD_NOT_ACTIVE_FOR_OUTLET:'.$idMethod;
                $paymentType = strtoupper(trim((string) ($activeMethod?->type ?? '')));
                if ($paymentType === '') $issues[] = 'PAYMENT_METHOD_TYPE_UNVERIFIED:'.$idMethod;
                if ($paymentType === 'CASH') {
                    // Cash never receives a clearing/settlement journal. Account policy is not yet signed off.
                    $issues[] = 'CASH_OUTLET_ACCOUNT_POLICY_REQUIRED';
                    $sales[] = self::line(null, 'OUTLET_CASH_UNAPPROVED', $amount, 0, $method, $idMethod);
                    continue;
                }
                $noncash += $amount;
                $receivable = $maps[$idMethod]['PAYMENT_RECEIVABLE'] ?? null;
                if (! $receivable || (string) $receivable->code !== '1040101'
                    || (string) $receivable->name !== 'Piutang Usaha IDR') {
                    $issues[] = 'I05_PAYMENT_RECEIVABLE_MISSING_OR_INVALID:'.$idMethod;
                    $receivable = null;
                }
                $settlement = $maps[$idMethod]['PAYMENT_SETTLEMENT'] ?? null;
                if (! $settlement || ! preg_match('/^Settlement (QRIS|GoPay|ShopeePay|GrabPay|EDC) OUT\d{2}$/', (string) ($settlement->name ?? ''))
                    || ! str_ends_with((string) $settlement->name, ' '.$outCode)) {
                    $issues[] = 'I05_PAYMENT_SETTLEMENT_MISSING_OR_WRONG_OUTLET:'.$idMethod;
                    $settlement = null;
                } elseif ($activeMethod) {
                    try {
                        $this->mappings->validateAccountRole('PAYMENT_SETTLEMENT', (string) $settlement->code,
                            (string) $settlement->name, $outCode, $activeMethod);
                    } catch (ValidationException $e) {
                        $issues[] = 'I05_PAYMENT_SETTLEMENT_TYPE_CHANGED:'.$idMethod;
                        $settlement = null;
                    }
                }
                $sales[] = self::line($receivable, 'AR_IDR_PAYMENT', $amount, 0, $method, $idMethod);
                $clearing[] = self::line($settlement, 'SETTLEMENT_RECEIVABLE', $amount, 0, $method, $idMethod);
                $clearing[] = self::line($receivable, 'CLEAR_AR_IDR', 0, $amount, $method, $idMethod);
            }
            if ($allocated !== $actual) $issues[] = 'ACTUAL_PAYMENT_ALLOCATION_MISMATCH';
            if ($discount > 0) $sales[] = self::line($coas['4010201'] ?? null, 'SALES_DISCOUNT', $discount, 0);
            if ($rounding < 0) $sales[] = self::line(null, 'NEGATIVE_ROUNDING_ACCOUNT_FINANCE_REVIEW', -$rounding, 0);
            if ($revenue > 0) {
                // Source reconciliation has NO verified per-item category split.
                // Never quietly send all food/drink revenue into 4010199 or 4010101.
                $issues[] = 'REVENUE_CATEGORY_SPLIT_SOURCE_NOT_VERIFIED';
                $sales[] = self::line(null, 'REVENUE_CATEGORY_UNALLOCATED', 0, $revenue);
            }
            if ($tax > 0) $sales[] = self::line($coas[$taxCode] ?? null, 'OUTLET_LOCAL_TAX', 0, $tax);
            if ($rounding > 0) $sales[] = self::line(null, 'POSITIVE_ROUNDING_ACCOUNT_FINANCE_REVIEW', 0, $rounding);
            if ($rounding !== 0) $issues[] = 'ROUNDING_7030804_OR_9010599_FINANCE_SIGNOFF_REQUIRED';
            if ($noncash > 0) $issues[] = 'H1_SETTLEMENT_NOT_POSTED_BY_I07';
            $salesTotals = self::totals($sales);
            $clearingTotals = self::totals($clearing);
            if (! $salesTotals['balanced'] || ! $clearingTotals['balanced']) $issues[] = 'JOURNAL_NOT_BALANCED';
            $result[] = ['marking' => (string) $s->marking, 'transaction_count' => (int) $s->transaction_count,
                'amounts' => ['actual' => self::money($actual), 'revenue' => self::money($revenue),
                    'discount' => self::money($discount), 'tax' => self::money($tax),
                    'rounding' => self::money($rounding), 'cash_or_uncategorized' => self::money($actual - $noncash),
                    'noncash' => self::money($noncash)],
                'sales_journal' => ['lines' => $sales, ...$salesTotals],
                'classification_journal' => ['lines' => $clearing, ...$clearingTotals],
                'blockers' => array_values(array_unique($issues)), 'posting_armed' => false];
        }
        if ($result === []) throw ValidationException::withMessages(['reconciliation' => ['Tidak ada ringkasan scope untuk marking tersebut. Simpan Actual terlebih dahulu.']]);

        return ['contract' => self::CONTRACT, 'mode' => 'SOURCE_VERIFIED_READ_ONLY_PREVIEW',
            'read_only' => true, 'posting_armed' => false, 'production_readiness' => self::GATE,
            'company_code' => $company, 'outlet_id' => (string) $r->outlet_id, 'outlet_coa_code' => $outCode,
            'business_date' => (string) $r->business_date, 'reconciliation_id' => $id,
            'reconciliation_no' => (string) $r->reconciliation_no, 'status' => (string) $r->status,
            'marking_filter' => $marking, 'source_verified' => $sourceOk,
            'source_fingerprint' => (string) $r->source_fingerprint,
            'source_fingerprint_current' => (string) ($current['source_fingerprint'] ?? ''),
            'revenue_account_candidates' => $coas->filter(fn ($c, $k) => str_starts_with((string) $k, '40101'))->values()->all(),
            'rounding_account_candidates' => array_values(array_filter([
                $coas['7030804'] ?? null, $coas['9010599'] ?? null,
            ])), 'scopes' => $result];
    }

    private static function line(?object $coa, string $role, int $debit, int $credit,
        string $paymentName = '', string $paymentId = ''): array
    {
        return ['role' => $role, 'canonical_coa_id' => $coa?->coa_id ?? $coa?->id ?? null,
            'code' => $coa?->code ?? null, 'name' => $coa?->name ?? 'BELUM DITENTUKAN',
            'debit' => self::money($debit), 'credit' => self::money($credit),
            'payment_method_id' => $paymentId ?: null, 'payment_method_name' => $paymentName ?: null];
    }

    /** Decimal strings only; do not calculate ledger balances via binary floats. */
    public static function cents(mixed $value, bool $signed = false): int
    {
        $s = trim((string) $value);
        if (! preg_match('/^(-?)(\d{1,15})(?:\.(\d{1,2}))?$/', $s, $m)
            || (! $signed && $m[1] === '-')) {
            throw ValidationException::withMessages(['money' => ['Nominal harus >= 0 dan memiliki maksimum dua desimal (rounding boleh negatif).']]);
        }
        return ($m[1] === '-' ? -1 : 1) * ((int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0'));
    }

    public static function money(int $cents): string
    {
        return ($cents < 0 ? '-' : '') . intdiv(abs($cents), 100) . '.' . str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function totals(array $lines): array
    {
        $debit = 0; $credit = 0;
        foreach ($lines as $line) {
            $debit += self::cents($line['debit']);
            $credit += self::cents($line['credit']);
        }
        return ['total_debit' => self::money($debit), 'total_credit' => self::money($credit),
            'balanced' => $debit === $credit];
    }
}
