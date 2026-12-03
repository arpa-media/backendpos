<?php

namespace App\Services\ErpV11;

use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\Finance\FinanceGeneralPostingReadGate;
use App\Support\Finance\V10I19Money as Money;
use App\Support\OutletScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * I07 read-only, per-PT canonical period MOVEMENT projection.
 * This is NOT a replacement journal, cash flow statement, balance sheet or
 * opening trial balance. Historical GL still retains its legacy account ids.
 * Every projected line requires an approved, currently-valid same-code bridge.
 */
final class ErpAfV1I07CanonicalPeriodLedgerService
{
    private const EXPECTED_ACCOUNTS = ['BKJB' => 523, 'MDMF' => 475, 'APB' => 415];
    private const WORKBOOK_SHA256 = '9825476fde1c4821ef78f8daa90a0e6798eeb51e7b978e68041080f2b0d4fd04';

    public function report(Request $request): array
    {
        $f = $request->validate([
            'company_code' => ['required', 'in:BKJB,MDMF,APB'],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'outlet_id' => ['nullable', 'string', 'size:26'],
        ]);
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $f['date_from']);
        $to = CarbonImmutable::createFromFormat('!Y-m-d', $f['date_to']);
        if (!$from || !$to || $from->diffInDays($to) > 31) {
            throw ValidationException::withMessages(['date_to' => ['Rentang maksimal 32 tanggal bisnis.']]);
        }
        $company = (string)$f['company_code'];
        foreach (['finance_v11_company_coas', 'finance_v11_i10_coa_gl_bridges',
            'finance_chart_of_accounts', 'finance_journal_entries', 'finance_journal_entry_lines',
            'finance_outlet_company_mappings', 'finance_general_postings',
            'finance_general_posting_journals'] as $table) {
            if (!Schema::hasTable($table)) {
                throw ValidationException::withMessages(['setup' => ["Tabel {$table} belum tersedia; Finance V11 belum siap."]]);
            }
        }
        // Same outlet-scope contract as the existing Finance General Ledger.
        $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $allowedIds = array_values(array_unique(array_filter(array_map('strval', $scope['outlet_ids'] ?? []))));
        $corporate = (bool) $request->attributes->get('outlet_scope_can_adjust', false)
            && !OutletScope::isLocked($request);
        $companyOutlets = $allowedIds ? DB::table('finance_outlet_company_mappings')
            ->whereIn('outlet_id', $allowedIds)->where('company_code', $company)
            ->where('is_active', true)->pluck('outlet_id')->map(fn ($id) => (string)$id)->all() : [];
        $requestedOutlet = trim((string)($f['outlet_id'] ?? ''));
        if ($requestedOutlet !== '') {
            if (!in_array($requestedOutlet, $companyOutlets, true)) {
                throw ValidationException::withMessages(['outlet_id' => ['Outlet berada di luar PT atau cakupan user.']]);
            }
            $companyOutlets = [$requestedOutlet];
            $corporate = false;
        }
        if (!$companyOutlets && !$corporate) {
            throw ValidationException::withMessages(['company_code' => ['PT berada di luar scope Finance user.']]);
        }
        $importCount = DB::table('finance_v11_company_coas')->where('company_code', $company)->count();
        $unapprovedImport = DB::table('finance_v11_company_coas')->where('company_code', $company)
            ->where('workbook_sha256', '<>', self::WORKBOOK_SHA256)->exists();
        $bridgeCount = DB::table('finance_v11_i10_coa_gl_bridges as b')
            ->join('finance_v11_company_coas as c', 'c.id', '=', 'b.v11_coa_id')
            ->join('finance_chart_of_accounts as l', 'l.id', '=', 'b.legacy_coa_id')
            ->where('b.company_code', $company)->where('c.company_code', $company)
            ->where('b.is_active', true)->where('c.is_active', true)
            ->where('c.is_header', false)->where('c.is_postable', true)
            ->where('l.is_active', true)->where('l.is_postable', true)
            ->whereColumn('c.code', 'l.code')->count();
        if ($importCount !== self::EXPECTED_ACCOUNTS[$company] || $unapprovedImport || !$bridgeCount) {
            return ['company_code' => $company, 'date_from' => $f['date_from'], 'date_to' => $f['date_to'],
                'status' => 'BLOCKED_COA_OR_BRIDGE', 'canonical_accounts' => $importCount,
                'valid_active_bridges' => $bridgeCount, 'expected_accounts' => self::EXPECTED_ACCOUNTS[$company], 'items' => [],
                'complete' => false, 'notice' => 'Import COA I08 harus lengkap dengan workbook fingerprint terverifikasi dan crosswalk I10 aktif.'];
        }
        $q = DB::table('finance_journal_entries as e')
            ->join('finance_journal_entry_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->leftJoin('finance_v11_i10_coa_gl_bridges as b', function ($join): void {
                $join->on('b.legacy_coa_id', '=', 'l.account_id')
                    ->on('b.company_code', '=', 'e.company_code')->where('b.is_active', true);
            })
            ->leftJoin('finance_v11_company_coas as c', function ($join): void {
                $join->on('c.id', '=', 'b.v11_coa_id')
                    ->on('c.company_code', '=', 'e.company_code')
                    ->on('c.code', '=', 'l.account_code')
                    ->where('c.is_active', true)->where('c.is_header', false)
                    ->where('c.is_postable', true);
            })
            ->where('e.company_code', $company)
            ->whereBetween('e.business_date', [$f['date_from'], $f['date_to']])
            ->where('e.status', 'POSTED')
            ->whereNull('e.reversal_of_journal_id')->whereNull('e.reversal_journal_id')
            ->where(function ($query) use ($companyOutlets, $corporate): void {
                if ($companyOutlets) $query->whereIn('e.outlet_id', $companyOutlets);
                if ($corporate) {
                    if ($companyOutlets) $query->orWhereNull('e.outlet_id');
                    else $query->whereNull('e.outlet_id');
                }
            });
        FinanceGeneralPostingReadGate::applyActive($q, 'e');
        $rows = $q->selectRaw('c.id as canonical_coa_id, c.code as canonical_code, c.name as canonical_name, c.account_type, c.normal_balance, c.cash_flow_category')
            ->selectRaw('COUNT(*) AS line_count, COALESCE(SUM(l.debit),0) AS debit, COALESCE(SUM(l.credit),0) AS credit')
            ->groupBy('c.id', 'c.code', 'c.name', 'c.account_type', 'c.normal_balance', 'c.cash_flow_category')
            ->orderBy('c.code')->get();
        $items = [];
        $unmapped = ['line_count' => 0, 'debit' => '0.00', 'credit' => '0.00'];
        $totalDebit = $totalCredit = 0;
        foreach ($rows as $row) {
            $d = Money::cents($row->debit);
            $c = Money::cents($row->credit);
            $totalDebit += $d;
            $totalCredit += $c;
            if ($row->canonical_coa_id === null) {
                $unmapped = ['line_count' => (int)$row->line_count,
                    'debit' => Money::display($d), 'credit' => Money::display($c)];
                continue;
            }
            $normal = strtoupper((string)$row->normal_balance);
            $items[] = [
                'coa_id' => (string)$row->canonical_coa_id, 'code' => (string)$row->canonical_code,
                'name' => (string)$row->canonical_name, 'account_type' => (string)$row->account_type,
                'cash_flow_category' => (string)($row->cash_flow_category ?? ''),
                'normal_balance' => $normal, 'line_count' => (int)$row->line_count,
                'debit' => Money::display($d), 'credit' => Money::display($c),
                'movement' => Money::display($normal === 'CREDIT' ? ($c-$d) : ($d-$c)),
            ];
        }
        return [
            'company_code' => $company, 'date_from' => $f['date_from'], 'date_to' => $f['date_to'],
            'outlet_id' => $requestedOutlet ?: null, 'status' => $unmapped['line_count'] > 0 ? 'INCOMPLETE_UNMAPPED' : 'PERIOD_PROJECTION',
            'complete' => $unmapped['line_count'] === 0,
            'canonical_accounts' => $importCount, 'valid_active_bridges' => $bridgeCount,
            'items' => $items, 'unmapped_legacy' => $unmapped,
            'total_debit' => Money::display($totalDebit), 'total_credit' => Money::display($totalCredit),
            'balanced_period' => $totalDebit === $totalCredit,
            'notice' => 'Pergerakan periode saja (tanpa saldo awal); tidak menggantikan Neraca/Laba Rugi/Arus Kas sebelum cutover dan sign-off I24.',
        ];
    }
}
