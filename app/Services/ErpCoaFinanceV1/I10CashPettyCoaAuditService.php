<?php

namespace App\Services\ErpCoaFinanceV1;

use App\Support\OutletScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * I10 canonical reference and GL preview only. Existing treasury / petty cash
 * writers remain unmodified; a ledger cutover requires I06 and I09 signoff.
 */
final class I10CashPettyCoaAuditService
{
    public const CONTRACT = 'ERP-COA-FINANCE-V1-I10';
    public const GATE = 'BLOCKED_PENDING_FINANCE_AND_LIVE_DB_SIGNOFF';
    public const TYPES = ['cash_in','cash_out','bank_in','bank_out','book_transfer'];
    private const REQUIRED = [
        'finance_treasury_accounts', 'finance_treasury_transactions', 'finance_expense_reports',
        'finance_expense_report_items', 'finance_general_postings', 'finance_chart_of_accounts',
        I06CanonicalGlBridgeService::MAP, I03CanonicalCoaService::MASTER,
        I05OutletPaymentMappingService::ALIAS_TABLE,
    ];

    public function __construct(private readonly I05OutletPaymentMappingService $mappings) {}

    public function allowed(Request $request, string $company): array
    {
        $this->mappings->assertReady($company);
        foreach (self::REQUIRED as $table) {
            if (! Schema::hasTable($table)) {
                throw ValidationException::withMessages(['setup' => ["I10 memerlukan {$table}; periksa migration I03–I09 dan baseline Finance."]]);
            }
        }
        if (! Schema::hasColumn('finance_expense_report_items', 'general_posting_id')) {
            throw ValidationException::withMessages(['setup' => ['I10 memerlukan migrasi General Posting petty/expense legacy; field general_posting_id belum tersedia.']]);
        }
        return $this->mappings->allowedOutlets($request, $company);
    }

    private function corporate(Request $request, string $company): void
    {
        $this->allowed($request, $company);
        // Treasury has NO outlet_id in the baseline. Do not leak PT-wide data
        // to a user whose only authorization is one outlet.
        if (! (bool) $request->attributes->get('outlet_scope_can_adjust', false)
            || OutletScope::isLocked($request)) {
            abort(403, 'Audit Treasury PT-wide memerlukan corporate scope tanpa outlet lock.');
        }
    }

    public function pettyCatalog(Request $request, string $company): array
    {
        $allowed = $this->allowed($request, $company);
        return ['contract' => self::CONTRACT, 'company_code' => $company,
            'outlets' => DB::table('outlets')->whereIn('id', $allowed)
                ->orderBy('name')->get(['id','name'])->all(),
            'today' => CarbonImmutable::now('Asia/Makassar')->toDateString(),
            'default_marking' => 'UNMARKING', 'business_timezone' => 'Asia/Makassar',
            'posting_armed' => false, 'production_readiness' => self::GATE,
            'apb_independent' => true, 'journal_writes' => 0];
    }

    public function pettyReports(string $company, array $allowed, string $outlet, string $from, string $to): array
    {
        $this->mappings->requireOutlet($company, $outlet, $allowed);
        $this->assertWindow($from, $to);
        $rows = DB::table('finance_expense_reports')->where('company_code', $company)
            ->where('outlet_id', $outlet)->whereBetween('business_date', [$from, $to])
            ->orderByDesc('business_date')->limit(50)
            ->get(['id','outlet_id','business_date','opening_balance','opening_source','note']);
        return ['contract' => self::CONTRACT, 'items' => $rows->all(),
            'limit' => 50, 'read_only' => true, 'db_writes' => 0];
    }

    public function pettyPreview(string $company, array $allowed, string $outlet, string $reportId,
        string $marking): array
    {
        $this->mappings->requireOutlet($company, $outlet, $allowed);
        $report = DB::table('finance_expense_reports')->where('id', $reportId)
            ->where('outlet_id', $outlet)->first();
        if (!$report || (string) $report->company_code !== $company) {
            throw ValidationException::withMessages(['report_id' => ['Laporan expense tidak sesuai PT/outlet atau company_code belum dipetakan.']]);
        }
        $alias = DB::table(I05OutletPaymentMappingService::ALIAS_TABLE)
            ->where('company_code', $company)->where('outlet_id', $outlet)->where('is_active', true)
            ->first(['company_outlet_code']);
        $outCode = (string) ($alias?->company_outlet_code ?? '');
        $issues = [];
        if (!preg_match('/^OUT([0-9]{2})$/', $outCode, $matches)) {
            $issues[] = 'OUTLET_ALIAS_I05_MISSING';
        }
        $cashCode = isset($matches[1]) ? '10102'.$matches[1] : '';
        $cash = $cashCode !== '' ? DB::table(I03CanonicalCoaService::MASTER)
            ->where('company_code', $company)
            ->where('workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
            ->where('code', $cashCode)->where('is_active', true)
            ->where('is_postable', true)->where('is_header', false)->first(['id','code','name','account_type']) : null;
        if (!$cash || !str_starts_with((string) $cash->name, 'Kas Kecil - ')
            || (string) $cash->account_type !== 'ASSET') {
            $issues[] = 'CANONICAL_KAS_KECIL_OUTLET_NOT_VERIFIED';
        }

        $q = DB::table('finance_expense_report_items as i')->where('i.report_id', $reportId)
            ->where('i.marking', $marking)->orderBy('i.entry_time')->orderBy('i.id');
        $items = $q->limit(201)->get(['i.id','i.description','i.account_id','i.coa_code',
            'i.coa_name','i.amount','i.marking','i.general_posting_id']);
        if ($items->count() > 200) {
            throw ValidationException::withMessages(['report_id' => ['Lebih dari 200 item pada satu marking; butuh audit paginasi terpisah, tidak boleh dipotong.']]);
        }
        $legacyIds = $items->pluck('account_id')->filter()->unique()->values()->all();
        $crosswalks = DB::table(I06CanonicalGlBridgeService::MAP.' as m')
            ->join(I03CanonicalCoaService::MASTER.' as c', 'c.id', '=', 'm.canonical_coa_id')
            ->where('m.company_code', $company)->whereIn('m.legacy_coa_id', $legacyIds)
            ->where('c.company_code', $company)
            ->where('c.workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
            ->get(['m.legacy_coa_id','m.status','m.is_active',
                'c.id as coa_id','c.code','c.name','c.account_type','c.is_active as coa_active',
                'c.is_postable','c.is_header'])->keyBy('legacy_coa_id');
        $postingIds = $items->pluck('general_posting_id')->filter()->unique()->values()->all();
        $gp = DB::table('finance_general_postings')->whereIn('id', $postingIds)
            ->get(['id','status','source_key'])->keyBy('id');
        $sourceKeys = $items->map(fn ($i) => 'PETTY_CASH_EXPENSE_ITEM:'.$i->id)->all();
        $sourceGp = DB::table('finance_general_postings')->whereIn('source_key', $sourceKeys)
            ->get(['id','source_key','status'])->keyBy('source_key');

        $amount = 0; $debit = []; $itemSummaries = [];
        foreach ($items as $item) {
            $rowAmount = self::cents((string) $item->amount);
            if ($rowAmount <= 0) $issues[] = 'ZERO_OR_NEGATIVE_EXPENSE_ITEM:'.$item->id;
            $amount += max(0, $rowAmount);
            $mapping = $crosswalks->get((string) $item->account_id);
            if (!$mapping || !(bool) $mapping->coa_active || !(bool) $mapping->is_postable
                || (bool) $mapping->is_header || !in_array((string) $mapping->account_type, ['EXPENSE','OTHER_EXPENSE'], true)) {
                $issues[] = 'EXPENSE_ACCOUNT_CROSSWALK_MISSING_OR_WRONG_TYPE:'.$item->id;
            }
            if (!$mapping || $mapping->status !== 'APPROVED' || !(bool) $mapping->is_active) {
                $issues[] = 'I06_EXPENSE_GL_BRIDGE_NOT_APPROVED:'.$item->id;
            }
            $posting = $gp->get((string) $item->general_posting_id);
            $duplicate = $sourceGp->get('PETTY_CASH_EXPENSE_ITEM:'.$item->id);
            if ($item->general_posting_id || $duplicate) $issues[] = 'EXISTING_GENERAL_POSTING_SOURCE:'.$item->id;
            $debit[] = ['role' => 'EXPENSE_DETAIL', 'source_item_id' => (string) $item->id,
                'code' => $mapping?->code, 'name' => $mapping?->name ?? 'EXPENSE COA UNRESOLVED',
                'debit' => self::money(max(0, $rowAmount)), 'credit' => '0.00'];
            $itemSummaries[] = ['id' => (string) $item->id, 'description' => (string) $item->description,
                'legacy_coa_code' => (string) $item->coa_code, 'canonical_code' => $mapping?->code,
                'posting_status' => $posting?->status ?? $duplicate?->status ?? 'UNPOSTED',
                'amount' => self::signedMoney($rowAmount)];
        }
        $balanceSource = DB::table('finance_expense_report_items')->where('report_id', $reportId)
            ->selectRaw('COALESCE(SUM(amount),0) as total_expense')->first();
        $allExpenses = self::cents((string) ($balanceSource->total_expense ?? '0'));
        $opening = self::cents((string) $report->opening_balance);
        $topup = 0; $topupRows = 0;
        if (Schema::hasTable('finance_outlet_cash_entries_i20')) {
            $cashSource = DB::table('finance_outlet_cash_entries_i20')
                ->where('outlet_id', $outlet)->where('company_code', $company)
                ->where('business_date', $report->business_date)->where('entry_type', 'PETTY_CASH_TOPUP')
                ->selectRaw('COALESCE(SUM(amount),0) as topups, COUNT(*) as total')->first();
            $topup = self::cents((string) ($cashSource->topups ?? '0'));
            $topupRows = (int) ($cashSource->total ?? 0);
        } else $issues[] = 'I20_TOPUP_SOURCE_UNAVAILABLE';
        // A top-up may already be included in the imported report opening;
        // show a conservative and optimistic bound, NOT an accounting balance.
        $conservative = $opening - $allExpenses;
        $optimistic = $opening + $topup - $allExpenses;
        if ($conservative < 0) $issues[] = 'NEGATIVE_CASH_IF_TOPUP_ALREADY_IN_OPENING';
        if ($optimistic < 0) $issues[] = 'NEGATIVE_CASH_EVEN_WITH_TOPUP';
        if ($topupRows > 0) $issues[] = 'TOPUP_INCLUDED_IN_OPENING_UNKNOWN_VERIFY_SOURCE';
        if ($cash) {
            $cashCross = DB::table(I06CanonicalGlBridgeService::MAP)
                ->where('company_code', $company)->where('canonical_coa_id', $cash->id)->first();
            if (!$cashCross || $cashCross->status !== 'APPROVED' || !(bool) $cashCross->is_active) {
                $issues[] = 'I06_CASH_OUTLET_CROSSWALK_NOT_APPROVED';
            }
        }
        if ($items->isEmpty()) $issues[] = 'NO_EXPENSE_ITEMS_IN_SELECTED_MARKING';
        $lines = [...$debit];
        if ($amount > 0) $lines[] = ['role' => 'KAS_KECIL_OUTLET',
            'code' => $cash?->code, 'name' => $cash?->name ?? 'KAS KECIL OUTLET UNRESOLVED',
            'debit' => '0.00', 'credit' => self::money($amount)];
        $issues[] = 'GL_POSTING_CUTOVER_NOT_ARMED';
        return [
            'contract' => self::CONTRACT, 'mode' => 'READ_ONLY_PETTY_EXPENSE_COA_AUDIT',
            'company_code' => $company, 'outlet_id' => $outlet, 'outlet_alias' => $outCode,
            'report_id' => $reportId, 'business_date' => (string) $report->business_date,
            'marking' => $marking, 'cash_coa' => $cash ? (array) $cash : null,
            'item_count' => $items->count(), 'items' => $itemSummaries,
            'lines' => $lines, 'total_debit' => self::money($amount), 'total_credit' => self::money($amount),
            'balanced_by_amount' => $amount > 0, 'source_accounting_verified' => false,
            'balance_diagnostic' => ['opening_reported' => self::signedMoney($opening),
                'expense_all_markings' => self::signedMoney($allExpenses),
                'topups_i20' => self::signedMoney($topup), 'topup_count' => $topupRows,
                'without_double_counting_topup' => self::signedMoney($conservative),
                'if_topup_not_in_opening' => self::signedMoney($optimistic),
                'is_gl_balance' => false],
            'blockers' => array_values(array_unique($issues)),
            'posting_armed' => false, 'production_readiness' => self::GATE,
            'db_writes' => 0, 'gl_writes' => 0,
        ];
    }

    public function treasuryCatalog(Request $request, string $company, string $type): array
    {
        $this->corporate($request, $company);
        $this->assertType($type);
        return ['contract' => self::CONTRACT, 'company_code' => $company,
            'transaction_type' => $type,
            'today' => CarbonImmutable::now('Asia/Makassar')->toDateString(),
            'business_timezone' => 'Asia/Makassar', 'default_marking' => 'UNMARKING',
            'treasury_scope' => 'PT_WIDE_CORPORATE_ONLY_NO_OUTLET_COLUMN',
            'posting_armed' => false, 'production_readiness' => self::GATE];
    }

    public function treasurySources(Request $request, string $company, string $type,
        string $from, string $to, string $marking): array
    {
        $this->corporate($request, $company);
        $this->assertType($type); $this->assertWindow($from, $to);
        $rows = DB::table('finance_treasury_transactions')
            ->where('company_code', $company)->where('transaction_type', $type)
            ->whereBetween('transaction_date', [$from, $to])->where('marking', $marking)
            ->orderByDesc('transaction_date')->orderByDesc('created_at')->limit(50)
            ->get(['id','treasury_number','transaction_date','transaction_type','status',
                'marking','amount','currency_code','source_key','general_posting_id']);
        return ['contract' => self::CONTRACT, 'items' => $rows->all(),
            'company_code' => $company, 'transaction_type' => $type,
            'read_only' => true, 'limit' => 50, 'db_writes' => 0];
    }

    public function treasuryPreview(Request $request, string $company, string $type, string $id): array
    {
        $this->corporate($request, $company);
        $this->assertType($type);
        $row = DB::table('finance_treasury_transactions')->where('id', $id)
            ->where('company_code', $company)->where('transaction_type', $type)->first();
        if (!$row) abort(404, 'Treasury source tidak ditemukan dalam perusahaan Anda.');
        $issues = [];
        $amount = self::cents((string) $row->amount);
        if ($amount <= 0 || (string) $row->currency_code !== 'IDR') {
            $issues[] = 'TREASURY_NON_POSITIVE_OR_NON_IDR';
        }
        if ($row->general_posting_id || $row->status === 'APPROVED') {
            $issues[] = 'TREASURY_ALREADY_APPROVED_OR_POSTED';
        }
        if (DB::table('finance_general_postings')->where('source_key', (string) $row->source_key)->exists()) {
            $issues[] = 'DUPLICATE_GENERAL_POSTING_SOURCE_KEY';
        }
        $accountIds = array_values(array_unique(array_filter([
            (string) $row->from_treasury_account_id, (string) $row->to_treasury_account_id,
        ])));
        $accounts = DB::table('finance_treasury_accounts')->where('company_code', $company)
            ->whereIn('id', $accountIds)->get(['id','company_code','code','name','account_type',
                'finance_coa_id','is_active'])->keyBy('id');
        $legacyIds = array_values(array_unique(array_filter([
            (string) $row->counter_account_id, ...$accounts->pluck('finance_coa_id')->all(),
        ])));
        $cross = DB::table(I06CanonicalGlBridgeService::MAP.' as m')
            ->join(I03CanonicalCoaService::MASTER.' as c', 'c.id', '=', 'm.canonical_coa_id')
            ->where('m.company_code', $company)->whereIn('m.legacy_coa_id', $legacyIds)
            ->where('c.company_code', $company)
            ->where('c.workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
            ->get(['m.legacy_coa_id','m.status','m.is_active','c.id as coa_id',
                'c.code','c.name','c.account_type','c.is_active as coa_active','c.is_postable','c.is_header'])
            ->keyBy('legacy_coa_id');
        $from = $accounts->get((string) $row->from_treasury_account_id);
        $to = $accounts->get((string) $row->to_treasury_account_id);
        $counter = $cross->get((string) $row->counter_account_id);
        $needsFrom = in_array($type, ['cash_out','bank_out','book_transfer'], true);
        $needsTo = in_array($type, ['cash_in','bank_in','book_transfer'], true);
        if (($needsFrom && (!$from || !(bool) $from->is_active))
            || ($needsTo && (!$to || !(bool) $to->is_active))) {
            $issues[] = 'TREASURY_ACCOUNT_MISSING_IN_COMPANY';
        }
        if ($type === 'book_transfer' && $from && $to && $from->id === $to->id) {
            $issues[] = 'BOOK_TRANSFER_SAME_ACCOUNT';
        }
        $requiredType = str_starts_with($type, 'cash_') ? 'CASH' : 'BANK';
        foreach ([$from, $to] as $account) {
            if (!$account) continue;
            if ((string) $account->account_type !== $requiredType) $issues[] = 'TREASURY_BANK_CASH_TYPE_MISMATCH';
            // No outlet_id in treasury_accounts: a cash account cannot be
            // assigned to Kas Kecil OUTxx from its display name alone.
            if ($account->account_type === 'CASH') $issues[] = 'CASH_ACCOUNT_OUTLET_OWNERSHIP_NOT_VERIFIED';
        }
        $fromCoa = $from ? $cross->get((string) $from->finance_coa_id) : null;
        $toCoa = $to ? $cross->get((string) $to->finance_coa_id) : null;
        $roles = $type === 'book_transfer' ? [[$toCoa, 'BANK_TRANSFER_IN', $amount, 0],
            [$fromCoa, 'BANK_TRANSFER_OUT', 0, $amount]]
            : (in_array($type, ['cash_in','bank_in'], true)
                ? [[$toCoa, 'TREASURY_IN', $amount, 0], [$counter, 'COUNTER_ACCOUNT', 0, $amount]]
                : [[$counter, 'COUNTER_ACCOUNT', $amount, 0], [$fromCoa, 'TREASURY_OUT', 0, $amount]]);
        $lines = [];
        foreach ($roles as [$coa, $role, $debit, $credit]) {
            if (!$coa || !(bool) $coa->coa_active || !(bool) $coa->is_postable || (bool) $coa->is_header) {
                $issues[] = 'CANONICAL_GL_ROLE_MISSING_OR_NONPOSTABLE:'.$role;
            }
            if (!$coa || $coa->status !== 'APPROVED' || !(bool) $coa->is_active) {
                $issues[] = 'I06_CROSSWALK_NOT_APPROVED:'.$role;
            }
            if ($coa && str_contains($role, 'BANK') && !preg_match('/^102[0-9]+$/', (string) $coa->code)) {
                $issues[] = 'BANK_COA_NOT_102_DETAIL:'.$role;
            }
            $lines[] = ['role' => $role, 'code' => $coa?->code,
                'name' => $coa?->name ?? 'BELUM DIMAPPING',
                'debit' => self::money($debit), 'credit' => self::money($credit)];
        }
        $issues[] = 'TREASURY_BALANCE_GL_TIE_OUT_REQUIRED';
        $issues[] = 'I06_POSTING_CUTOVER_NOT_ARMED';
        return ['contract' => self::CONTRACT, 'mode' => 'READ_ONLY_TREASURY_COA_AUDIT',
            'company_code' => $company, 'transaction_id' => $id,
            'treasury_number' => (string) $row->treasury_number,
            'transaction_type' => $type, 'status' => (string) $row->status,
            'business_date' => (string) $row->transaction_date, 'marking' => (string) $row->marking,
            'amount' => self::money(max(0, $amount)), 'lines' => $lines,
            'total_debit' => self::money(max(0, $amount)), 'total_credit' => self::money(max(0, $amount)),
            'balanced_by_amount' => true, 'source_accounting_verified' => false,
            'blockers' => array_values(array_unique($issues)), 'posting_armed' => false,
            'production_readiness' => self::GATE, 'gl_writes' => 0, 'db_writes' => 0];
    }

    private function assertWindow(string $from, string $to): void
    {
        if ($from > $to || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 31) {
            throw ValidationException::withMessages(['date_from' => ['Maksimal 31 hari per audit.']]);
        }
    }

    private function assertType(string $type): void
    {
        if (!in_array($type, self::TYPES, true)) abort(404, 'Tipe transaksi treasury tidak dikenal.');
    }

    public static function cents(mixed $value): int
    {
        $s = trim((string) $value);
        if (!preg_match('/^(-?)(?:0|[1-9][0-9]{0,10})(?:\.[0-9]{1,2})?$/D', $s)) {
            throw ValidationException::withMessages(['amount' => ['Nominal harus desimal tepat maksimum 2 sen; exponent/floating input ditolak.']]);
        }
        $negative = str_starts_with($s, '-');
        $raw = ltrim($s, '-');
        [$integer, $fraction] = array_pad(explode('.', $raw, 2), 2, '');
        $cents = (int) $integer * 100 + (int) str_pad($fraction, 2, '0');
        return $negative ? -$cents : $cents;
    }

    public static function money(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function signedMoney(int $cents): string
    {
        return ($cents < 0 ? '-' : '').self::money(abs($cents));
    }
}
