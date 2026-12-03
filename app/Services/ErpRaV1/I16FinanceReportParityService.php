<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Services\Finance\FinanceFinancialStatementService;
use App\Support\Finance\FinanceGeneralPostingReadGate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

/** Read-only, per-PT GL -> Company CoA reconciliation. Legacy GP/GL remains the only writer. */
final class I16FinanceReportParityService
{
    private const MAX_ACCOUNTS = 1500;
    private const MAX_DAYS = 31;
    private const COMPANIES = ['BKJB', 'MDMF']; // APB stays in Housemaid.
    private const PL = ['REVENUE', 'COGS', 'EXPENSE', 'OTHER_INCOME', 'OTHER_EXPENSE', 'TAX'];
    private const BS = ['ASSET', 'LIABILITY', 'EQUITY'];

    public function __construct(private readonly FinanceFinancialStatementService $existing) {}

    public static function cents(mixed $value): int
    {
        $input = trim((string) $value);
        if (!preg_match('/^-?\d{1,13}(?:\.\d{1,2})?$/D', $input)) {
            throw ValidationException::withMessages(['amount' => ['Nominal GL tidak valid (sen).']]);
        }
        $minus = str_starts_with($input, '-');
        [$units, $fraction] = array_pad(explode('.', ltrim($input, '-'), 2), 2, '');
        $cents = (int) $units * 100 + (int) str_pad($fraction, 2, '0');
        return $minus ? -$cents : $cents;
    }

    private static function money(int $cents): string
    {
        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'
            .str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    private function ready(): void
    {
        foreach (['finance_journal_entries', 'finance_journal_entry_lines',
            'finance_general_postings', 'finance_general_posting_journals',
            'finance_chart_of_accounts', 'finance_financial_statement_rules',
            'finance_v11_company_coas', 'finance_v11_i10_coa_gl_bridges',
            'finance_outlet_company_mappings'] as $table) {
            if (!Schema::hasTable($table)) {
                throw ValidationException::withMessages(['setup' => ['I16 membutuhkan tabel '.$table]]);
            }
        }
        FinanceGeneralPostingReadGate::assertAvailable();
    }

    private function base(string $company, string $marking, ?array $outlets, bool $corporate): Builder
    {
        $q = DB::table('finance_journal_entries as e')
            ->join('finance_journal_entry_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->where('e.company_code', $company)->where('e.status', 'POSTED')
            ->whereNull('e.reversal_of_journal_id')->whereNull('e.reversal_journal_id');
        if ($marking !== 'ALL') $q->where('e.marking', $marking);
        FinanceGeneralPostingReadGate::applyActive($q, 'e');
        if ($outlets !== null) {
            $q->where(static function ($s) use ($outlets, $corporate): void {
                if ($outlets) $s->whereIn('e.outlet_id', $outlets);
                if ($corporate) {
                    if ($outlets) $s->orWhereNull('e.outlet_id');
                    else $s->whereNull('e.outlet_id');
                }
                if (!$outlets && !$corporate) $s->whereRaw('1=0');
            });
        }
        return $q;
    }

    private function aggregate(string $company, string $marking, ?array $outlets,
        bool $corporate, ?string $from, string $to): array
    {
        $query = $this->base($company, $marking, $outlets, $corporate)
            ->where('e.journal_date', '<=', $to);
        if ($from !== null) $query->where('e.journal_date', '>=', $from);
        $rows = $query->select('l.account_id')
            ->selectRaw('SUM(l.debit) as dr, SUM(l.credit) as cr, COUNT(l.id) as line_count')
            ->groupBy('l.account_id')->orderBy('l.account_id')
            ->limit(self::MAX_ACCOUNTS + 1)->get();
        if ($rows->count() > self::MAX_ACCOUNTS) {
            throw ValidationException::withMessages(['accounts' => ['Akun lebih dari batas audit; pecah scope/periode.']]);
        }
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row->account_id] = [
                'dr' => self::cents($row->dr), 'cr' => self::cents($row->cr),
                'lines' => (int) $row->line_count,
            ];
        }
        return $result;
    }

    private function coaCatalog(string $company, array $accountIds): array
    {
        if (!$accountIds) return [[], []];
        $legacy = DB::table('finance_chart_of_accounts as a')
            ->leftJoin('finance_financial_statement_rules as r', 'r.account_id', '=', 'a.id')
            ->whereIn('a.id', $accountIds)
            ->get(['a.id', 'a.code', 'a.name', 'a.account_type', 'a.normal_balance',
                'r.balance_sheet_section', 'r.profit_loss_section', 'r.cash_flow_section', 'r.is_cash_account'])
            ->keyBy('id');
        $bridge = DB::table('finance_v11_i10_coa_gl_bridges as b')
            ->leftJoin('finance_v11_company_coas as c', static function ($join) use ($company): void {
                $join->on('c.id', '=', 'b.v11_coa_id')->where('c.company_code', $company);
            })
            ->where('b.company_code', $company)->whereIn('b.legacy_coa_id', $accountIds)
            ->get(['b.legacy_coa_id', 'b.is_active as bridge_active', 'b.approved_by_user_id',
                'c.id as company_coa_id', 'c.company_code', 'c.code', 'c.name',
                'c.account_type', 'c.normal_balance', 'c.is_active', 'c.is_header', 'c.is_postable'])
            ->groupBy('legacy_coa_id');
        return [$legacy, $bridge];
    }

    /** Pure, testable section arithmetic; one economic record is never written here. */
    public static function compose(array $period, array $historical, array $legacy, array $bridges): array
    {
        $rows = []; $errors = []; $summary = [
            'debit_cents' => 0, 'credit_cents' => 0, 'historical_debit_cents' => 0,
            'historical_credit_cents' => 0, 'unmapped_cents' => 0, 'mapped_accounts' => 0,
            'unmapped_accounts' => 0, 'line_count' => 0,
        ];
        $sections = ['pl' => array_fill_keys(self::PL, 0), 'bs' => array_fill_keys(self::BS, 0),
            'cash_movement_cents' => 0, 'cash_ending_cents' => 0];
        foreach (array_unique(array_merge(array_keys($period), array_keys($historical))) as $id) {
            $p = $period[$id] ?? ['dr' => 0, 'cr' => 0, 'lines' => 0];
            $h = $historical[$id] ?? ['dr' => 0, 'cr' => 0, 'lines' => 0];
            $old = $legacy[$id] ?? null;
            $links = $bridges[$id] ?? [];
            $new = count($links) === 1 ? $links[0] : null;
            $mapped = $old !== null && $new !== null && (bool) ($new['bridge_active'] ?? false)
                && (bool) ($new['is_active'] ?? false) && (bool) ($new['is_postable'] ?? false)
                && !(bool) ($new['is_header'] ?? true)
                && (string) $old['code'] === (string) $new['code']
                && (string) $old['account_type'] === (string) $new['account_type']
                && (string) $old['normal_balance'] === (string) $new['normal_balance'];
            if (!$mapped) {
                $errors['COA_BRIDGE_MISSING_OR_DRIFT'] = true;
                $summary['unmapped_accounts']++;
                $summary['unmapped_cents'] += abs($p['dr'] - $p['cr']) + abs($h['dr'] - $h['cr']);
            } else $summary['mapped_accounts']++;
            $summary['debit_cents'] += $p['dr'];
            $summary['credit_cents'] += $p['cr'];
            $summary['historical_debit_cents'] += $h['dr'];
            $summary['historical_credit_cents'] += $h['cr'];
            $summary['line_count'] += $p['lines'];
            if ($old === null) $errors['LEGACY_COA_NOT_FOUND'] = true;
            $pl = strtoupper((string) ($old['profit_loss_section'] ?? ''));
            $bs = strtoupper((string) ($old['balance_sheet_section'] ?? ''));
            $type = strtoupper((string) ($new['account_type'] ?? ''));
            if ($mapped && in_array($pl, self::PL, true)) {
                if ($pl !== $type && !($pl === 'TAX' && $type === 'EXPENSE')) {
                    $errors['PL_CLASSIFICATION_DIFFERS_FROM_COMPANY_COA'] = true;
                }
                $sections['pl'][$pl] += in_array($pl, ['REVENUE','OTHER_INCOME'], true)
                    ? $p['cr'] - $p['dr'] : $p['dr'] - $p['cr'];
            } elseif ($mapped && in_array($type, self::PL, true) && $p['lines'] > 0) {
                $errors['PL_RULE_MISSING'] = true;
            }
            if ($mapped && in_array($bs, self::BS, true)) {
                if ($type !== $bs) $errors['BS_CLASSIFICATION_DIFFERS_FROM_COMPANY_COA'] = true;
                $sections['bs'][$bs] += $bs === 'ASSET'
                    ? $h['dr'] - $h['cr'] : $h['cr'] - $h['dr'];
            } elseif ($mapped && in_array($type, self::BS, true) && $h['lines'] > 0) {
                $errors['BS_RULE_MISSING'] = true;
            }
            if ($mapped && (bool) ($old['is_cash_account'] ?? false)) {
                if ($type !== 'ASSET') $errors['CASH_ACCOUNT_NOT_ASSET'] = true;
                $sections['cash_movement_cents'] += $p['dr'] - $p['cr'];
                $sections['cash_ending_cents'] += $h['dr'] - $h['cr'];
            }
            $rows[] = [
                'legacy_account_id' => $id,
                'company_coa_id' => $mapped ? $new['company_coa_id'] : null,
                'account_code' => $mapped ? $new['code'] : ($old['code'] ?? ''),
                'account_name' => $mapped ? $new['name'] : ($old['name'] ?? 'Unmapped'),
                'account_type' => $mapped ? $new['account_type'] : null,
                'bridge_status' => $mapped ? 'READY' : 'BLOCKED',
                'pl_section' => $pl, 'bs_section' => $bs,
                'opening_balance' => self::money(($h['dr'] - $h['cr']) - ($p['dr'] - $p['cr'])),
                'period_debit' => self::money($p['dr']), 'period_credit' => self::money($p['cr']),
                'ending_balance' => self::money($h['dr'] - $h['cr']),
                'journal_lines' => $p['lines'],
            ];
        }
        usort($rows, static fn ($a, $b) => strcmp($a['account_code'], $b['account_code']));
        if ($summary['debit_cents'] !== $summary['credit_cents']) $errors['TRIAL_BALANCE_PERIOD_NOT_BALANCED'] = true;
        if ($summary['historical_debit_cents'] !== $summary['historical_credit_cents'])
            $errors['TRIAL_BALANCE_HISTORICAL_NOT_BALANCED'] = true;
        return [$rows, $summary, $sections, array_keys($errors)];
    }

    private static function reportNumber(array $sections, string $name): int
    {
        foreach ($sections as $r) if (($r['code'] ?? '') === $name) return self::cents($r['current'] ?? '0');
        return 0;
    }

    private function journalSample(string $company, string $from, string $to,
        string $marking, ?array $outlets, bool $corporate, array $bridges): array
    {
        $records = $this->base($company, $marking, $outlets, $corporate)
            ->whereBetween('e.journal_date', [$from, $to])
            ->orderByDesc('e.journal_date')->orderByDesc('e.journal_no')->orderBy('l.line_no')
            ->limit(25)->get(['e.journal_no', 'e.journal_date', 'e.marking',
                'l.account_id', 'l.debit', 'l.credit']);
        return $records->map(static function ($line) use ($bridges): array {
            $links = $bridges[(string) $line->account_id] ?? [];
            $new = count($links) === 1 && (bool) ($links[0]['bridge_active'] ?? false) ? $links[0] : null;
            return ['journal_no' => (string) $line->journal_no,
                'journal_date' => (string) $line->journal_date,
                'marking' => (string) $line->marking,
                'company_coa_id' => $new['company_coa_id'] ?? null,
                'company_coa_code' => $new['code'] ?? null,
                'debit' => self::money(self::cents($line->debit)),
                'credit' => self::money(self::cents($line->credit))];
        })->all();
    }

    private function invoices(string $company, string $to): array
    {
        if (!Schema::hasTable('finance_i15_invoices')
            || !Schema::hasTable('finance_i15_invoice_payments')) {
            return ['available' => false, 'outstanding_amount' => null,
                'recognition_posted_count' => 0, 'recognition_not_posted_count' => 0];
        }
        $payments = DB::table('finance_i15_invoice_payments')->whereDate('created_at', '<=', $to)
            ->select('invoice_id')->selectRaw('SUM(amount) as total_paid')->groupBy('invoice_id');
        $invoices = DB::table('finance_i15_invoices as i')
            ->leftJoin('finance_general_postings as g', 'g.id', '=', 'i.recognition_gp_id')
            ->leftJoinSub($payments, 'p', static fn ($j) => $j->on('p.invoice_id', '=', 'i.id'))
            ->where('i.company_code', $company)->where('i.status', 'ISSUED')
            ->where('i.invoice_date', '<=', $to)->whereDate('i.issued_at', '<=', $to)
            ->selectRaw('SUM(i.total_amount - COALESCE(p.total_paid,0)) as outstanding')
            ->selectRaw("SUM(CASE WHEN g.status = 'POSTED' THEN 1 ELSE 0 END) as posted_count")
            ->selectRaw("SUM(CASE WHEN g.status IS NULL OR g.status <> 'POSTED' THEN 1 ELSE 0 END) as unposted_count")
            ->first();
        return ['available' => true,
            'outstanding_amount' => self::money(self::cents((string) ($invoices->outstanding ?? '0'))),
            'recognition_posted_count' => (int) ($invoices->posted_count ?? 0),
            'recognition_not_posted_count' => (int) ($invoices->unposted_count ?? 0),
            'note' => 'Invoice: tautan pembayaran tercatat hingga tanggal audit; status posting GP adalah kondisi terkini, bukan snapshot historis. Bukan saldo GL AP/AR.'];
    }

    private static function assertCompany(string $company): void
    {
        if (!in_array($company, self::COMPANIES, true)) {
            throw ValidationException::withMessages(['company_code' => ['Finance TKJ hanya BKJB dan MDMF.']]);
        }
    }

    private static function assertPeriod(string $from, string $to): void
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $to) || $from > $to
            || (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > self::MAX_DAYS) {
            throw ValidationException::withMessages(['date_from' => ['Periode laporan maksimal 31 hari.']]);
        }
    }

    /** Same output sections/amounts as existing Finance reports; only account identity uses CoA PT. */
    public function preview(string $company, string $report, string $from, string $to,
        string $marking = 'UNMARKING', ?array $outlets = null, bool $corporate = true): array
    {
        $this->ready(); self::assertCompany($company); self::assertPeriod($from, $to);
        if (!in_array($report, ['profit-loss', 'balance-sheet', 'cash-flow'], true)
            || !in_array($marking, ['ALL','MARKING','UNMARKING'], true)) {
            throw ValidationException::withMessages(['report' => ['Jenis laporan atau marking tidak valid.']]);
        }
        $allowed = $outlets ?? DB::table('finance_outlet_company_mappings')
            ->where('company_code', $company)->where('is_active', true)->pluck('outlet_id')->all();
        $scope = 'PT:'.$company;
        $payload = match ($report) {
            'profit-loss' => $this->existing->profitLoss(['scope' => $scope,
                'marking' => $marking, 'date_basis' => 'JOURNAL',
                'date_from' => $from, 'date_to' => $to,
                'compare_from' => $from, 'compare_to' => $to], $allowed, $corporate),
            'balance-sheet' => $this->existing->balanceSheet(['scope' => $scope,
                'marking' => $marking, 'as_of' => $to,
                'compare_as_of' => $from], $allowed, $corporate),
            'cash-flow' => $this->existing->cashFlow(['scope' => $scope,
                'marking' => $marking, 'date_from' => $from, 'date_to' => $to,
                'compare_from' => $from, 'compare_to' => $to], $allowed, $corporate),
        };
        $ids = [];
        foreach ($payload['sections'] as $section) foreach (($section['items'] ?? []) as $item) {
            if (empty($item['virtual'])) $ids[] = (string) $item['account_id'];
        }
        [$legacy, $bridge] = $this->coaCatalog($company, array_values(array_unique($ids)));
        $drift = [];
        foreach ($payload['sections'] as &$section) foreach ($section['items'] as &$item) {
            if (!empty($item['virtual'])) { $item['company_coa_status'] = 'VIRTUAL'; continue; }
            $id = (string) $item['account_id'];
            $old = $legacy->get($id);
            $links = $bridge->get($id) ?? collect();
            $v11 = $links->count() === 1 ? $links->first() : null;
            $ok = $old && $v11 && (bool) $v11->bridge_active
                && (bool) $v11->is_active && (bool) $v11->is_postable && !(bool) $v11->is_header
                && (string) $old->code === (string) $v11->code
                && (string) $old->account_type === (string) $v11->account_type
                && (string) $old->normal_balance === (string) $v11->normal_balance;
            $item['legacy_account_id'] = $id;
            $item['company_coa_status'] = $ok ? 'READY' : 'UNMAPPED';
            if ($ok) {
                $item['account_id'] = (string) $v11->company_coa_id;
                $item['account_code'] = (string) $v11->code;
                $item['account_name'] = (string) $v11->name;
            } else $drift[$id] = true;
        }
        unset($section, $item);
        return ['contract' => 'ERP-RA-V1-I16', 'mode' => 'SHADOW_COA_PER_PT',
            'report' => $report, 'company_code' => $company,
            'date_from' => $from, 'date_to' => $to, 'marking' => $marking,
            'report_data' => $payload, 'unmapped_accounts' => count($drift),
            'reader_cutover_enabled' => false, 'auto_post_gl' => false,
            'gate' => 'NO_GO_RUNTIME_UAT_AND_CONTROLLER_SIGNOFF'];
    }

    /** Bounded historical GL detail with opening, sourced from the active GP-linked legacy GL. */
    public function ledger(string $company, string $companyCoaId, string $from, string $to,
        string $marking = 'UNMARKING', ?array $outlets = null, bool $corporate = true): array
    {
        $this->ready(); self::assertCompany($company); self::assertPeriod($from, $to);
        if (!in_array($marking, ['ALL','MARKING','UNMARKING'], true)) {
            throw ValidationException::withMessages(['marking' => ['Marking tidak valid.']]);
        }
        $account = DB::table('finance_v11_i10_coa_gl_bridges as b')
            ->join('finance_v11_company_coas as c', 'c.id', '=', 'b.v11_coa_id')
            ->join('finance_chart_of_accounts as a', 'a.id', '=', 'b.legacy_coa_id')
            ->where('b.company_code', $company)->where('c.company_code', $company)
            ->where('c.id', $companyCoaId)->where('b.is_active', true)
            ->where('c.is_active', true)->where('c.is_postable', true)->where('c.is_header', false)
            ->whereColumn('a.code', 'c.code')->whereColumn('a.account_type', 'c.account_type')
            ->whereColumn('a.normal_balance', 'c.normal_balance')
            ->first(['a.id as legacy_id', 'c.id', 'c.code', 'c.name', 'c.normal_balance']);
        if (!$account) throw ValidationException::withMessages(['company_coa_id' => ['CoA PT belum memiliki bridge GL yang valid.']]);
        $opening = $this->base($company, $marking, $outlets, $corporate)
            ->where('l.account_id', $account->legacy_id)->where('e.journal_date', '<', $from)
            ->selectRaw('COALESCE(SUM(l.debit),0) as dr, COALESCE(SUM(l.credit),0) as cr')->first();
        $rows = $this->base($company, $marking, $outlets, $corporate)
            ->where('l.account_id', $account->legacy_id)
            ->whereBetween('e.journal_date', [$from, $to])
            ->orderBy('e.journal_date')->orderBy('e.journal_no')->orderBy('l.line_no')->orderBy('l.id')
            ->limit(101)->get(['e.journal_no', 'e.journal_date', 'e.business_date',
                'e.reference_no', 'e.marking', 'l.debit', 'l.credit']);
        $openingCents = self::cents($opening->dr) - self::cents($opening->cr);
        $normalCredit = strtoupper((string) $account->normal_balance) === 'CREDIT';
        $running = $normalCredit ? -$openingCents : $openingCents;
        $items = [];
        foreach ($rows->take(100) as $row) {
            $dr = self::cents($row->debit); $cr = self::cents($row->credit);
            $running += $normalCredit ? $cr - $dr : $dr - $cr;
            $items[] = ['journal_no' => $row->journal_no,
                'journal_date' => $row->journal_date, 'business_date' => $row->business_date,
                'reference_no' => $row->reference_no, 'marking' => $row->marking,
                'debit' => self::money($dr), 'credit' => self::money($cr),
                'running_balance' => self::money($running)];
        }
        return ['contract' => 'ERP-RA-V1-I16', 'mode' => 'SHADOW_COMPANY_COA_GL',
            'company_code' => $company, 'company_coa_id' => (string) $account->id,
            'account_code' => (string) $account->code, 'account_name' => (string) $account->name,
            'opening_balance' => self::money($normalCredit ? -$openingCents : $openingCents),
            'rows' => $items, 'truncated' => $rows->count() > 100,
            'reader_cutover_enabled' => false, 'auto_post_gl' => false,
            'gate' => 'NO_GO_RUNTIME_UAT_AND_CONTROLLER_SIGNOFF'];
    }

    /** All computations are scoped and read-only; no feature flag silently enables reports. */
    public function audit(string $company, string $from, string $to,
        string $marking = 'UNMARKING', ?array $outlets = null, bool $corporate = true): array
    {
        $this->ready();
        $company = strtoupper(trim($company));
        if (!in_array($company, self::COMPANIES, true)) {
            throw ValidationException::withMessages(['company_code' => ['Finance TKJ I16 hanya BKJB dan MDMF.']]);
        }
        if (!in_array($marking, ['ALL', 'MARKING', 'UNMARKING'], true)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $to)
            || $from > $to || (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > self::MAX_DAYS) {
            throw ValidationException::withMessages(['date_from' => ['Periode valid maksimal 31 hari.']]);
        }
        $period = $this->aggregate($company, $marking, $outlets, $corporate, $from, $to);
        $historical = $this->aggregate($company, $marking, $outlets, $corporate, null, $to);
        [$old, $bridge] = $this->coaCatalog($company,
            array_values(array_unique(array_merge(array_keys($period), array_keys($historical)))));
        $legacy = [];
        foreach ($old as $id => $row) $legacy[(string) $id] = (array) $row;
        $bridges = [];
        foreach ($bridge as $id => $records) $bridges[(string) $id] = array_map(static fn ($r) => (array) $r, $records->all());
        [$rows, $totals, $sections, $issues] = self::compose($period, $historical, $legacy, $bridges);

        $sample = $this->journalSample($company, $from, $to, $marking, $outlets, $corporate, $bridges);
        $outstanding = $this->invoices($company, $to);
        if (!$outstanding['available']) $issues[] = 'I15_INVOICE_OUTSTANDING_NOT_AVAILABLE';
        if ($outstanding['recognition_not_posted_count'] > 0) $issues[] = 'I15_INVOICE_ACCRUAL_NOT_POSTED';

        $legacyParity = ['status' => 'NOT_RUN', 'profit_loss' => null, 'balance_sheet' => null, 'cash_flow' => null];
        if ($outlets === null || $corporate || $outlets) {
            // The existing statement service is the numeric contract: compare on EXACT same scope.
            $scope = 'PT:'.$company;
            $allowed = $outlets ?? DB::table('finance_outlet_company_mappings')
                ->where('company_code', $company)->where('is_active', true)->pluck('outlet_id')->all();
            $pl = $this->existing->profitLoss(['scope' => $scope, 'marking' => $marking,
                'date_basis' => 'JOURNAL', 'date_from' => $from, 'date_to' => $to,
                'compare_from' => $from, 'compare_to' => $to], $allowed, $corporate);
            $bs = $this->existing->balanceSheet(['scope' => $scope, 'marking' => $marking,
                'as_of' => $to, 'compare_as_of' => $to], $allowed, $corporate);
            $cf = $this->existing->cashFlow(['scope' => $scope, 'marking' => $marking,
                'date_from' => $from, 'date_to' => $to,
                'compare_from' => $from, 'compare_to' => $to], $allowed, $corporate);
            $plDiff = []; $bsDiff = [];
            foreach ($sections['pl'] as $section => $cents) {
                $delta = $cents - self::reportNumber($pl['sections'], $section);
                if ($delta !== 0) $plDiff[$section] = self::money($delta);
            }
            foreach ($sections['bs'] as $section => $cents) {
                // Report BS appends virtual current earnings in EQUITY; remove it for account-only comparison.
                $legacyTotal = self::reportNumber($bs['sections'], $section);
                if ($section === 'EQUITY') $legacyTotal -= self::cents($bs['summary']['current']['current_earnings']);
                $delta = $cents - $legacyTotal;
                if ($delta !== 0) $bsDiff[$section] = self::money($delta);
            }
            if ($plDiff) $issues[] = 'PROFIT_LOSS_PARITY_DRIFT';
            if ($bsDiff) $issues[] = 'BALANCE_SHEET_PARITY_DRIFT';
            $cashDelta = $sections['cash_movement_cents']
                - self::cents($cf['summary']['current']['net_cash_flow']);
            $cashEndingDelta = $sections['cash_ending_cents']
                - self::cents($cf['summary']['current']['ending_cash']);
            if ($cashDelta !== 0 || $cashEndingDelta !== 0) $issues[] = 'CASH_FLOW_PARITY_DRIFT';
            if (!(bool) ($bs['summary']['current']['balanced'] ?? false)) $issues[] = 'BALANCE_SHEET_NOT_BALANCED';
            if (!(bool) ($cf['summary']['current']['reconciled'] ?? false)) $issues[] = 'CASH_FLOW_NOT_RECONCILED';
            $legacyParity = ['status' => $plDiff || $bsDiff || $cashDelta || $cashEndingDelta ? 'DRIFT' : 'NUMERIC_MATCH',
                'profit_loss' => ['variance_by_section' => $plDiff,
                    'net_profit' => $pl['summary']['current']['net_profit']],
                'balance_sheet' => ['variance_by_section' => $bsDiff,
                    'assets' => $bs['summary']['current']['assets'],
                    'balance_check' => $bs['summary']['current']['balance_check']],
                'cash_flow' => ['net_variance' => self::money($cashDelta),
                    'ending_variance' => self::money($cashEndingDelta),
                    'reconciled' => $cf['summary']['current']['reconciled']]];
        }
        // Expose dual-writer evidence; do not perform a second recognition or reader flip.
        $dual = ['table_present' => Schema::hasTable('finance_pt_general_posting_links'),
            'overlap_count' => 0, 'scan_limit' => 100, 'truncated' => false];
        if ($dual['table_present']) {
            $links = DB::table('finance_pt_general_posting_links as p')
                ->join('finance_general_postings as g', 'g.id', '=', 'p.general_posting_id')
                ->where('p.company_code', $company)->where('g.company_code', $company)
                ->whereBetween('g.journal_date', [$from, $to])
                ->limit(101)->get(['p.general_posting_id']);
            $dual['truncated'] = $links->count() > 100;
            foreach ($links->take(100) as $link) {
                if (DB::table('finance_general_posting_journals')
                    ->where('general_posting_id', $link->general_posting_id)->exists()) $dual['overlap_count']++;
            }
            if ($dual['truncated'] || $dual['overlap_count']) $issues[] = 'DUAL_LEDGER_LINK_CONFLICT';
            // PT-only links also require U04-P11 writer signoff; never assume they feed legacy reports.
            if ($links->isNotEmpty()) $issues[] = 'PT_JOURNAL_SOURCE_REQUIRES_U04_P11_RECONCILIATION';
        }
        $issues = array_values(array_unique($issues));
        return ['contract' => 'ERP-RA-V1-I16', 'company_code' => $company,
            'mode' => 'READ_ONLY_SHADOW', 'date_from' => $from, 'date_to' => $to,
            'marking' => $marking, 'scope' => ['corporate' => $corporate,
                'outlet_ids_count' => $outlets === null ? null : count($outlets)],
            'status' => $issues ? 'REVIEW_REQUIRED' : 'STATIC_NUMERIC_PARITY_CANDIDATE',
            'gate' => 'NO_GO_RUNTIME_UAT_AND_CONTROLLER_SIGNOFF',
            'summary' => ['mapped_accounts' => $totals['mapped_accounts'],
                'unmapped_accounts' => $totals['unmapped_accounts'],
                'period_debit' => self::money($totals['debit_cents']),
                'period_credit' => self::money($totals['credit_cents']),
                'opening_net_debit' => self::money(($totals['historical_debit_cents'] - $totals['historical_credit_cents'])
                    - ($totals['debit_cents'] - $totals['credit_cents'])),
                'period_balanced' => $totals['debit_cents'] === $totals['credit_cents'],
                'historical_balanced' => $totals['historical_debit_cents'] === $totals['historical_credit_cents'],
                'journal_line_count' => $totals['line_count']],
            'rows' => $rows, 'journal_sample' => $sample, 'invoice_outstanding' => $outstanding,
            'legacy_parity' => $legacyParity, 'dual_writer' => $dual,
            'issues' => $issues, 'database_writes' => 0, 'auto_post_gl' => false,
            'reader_cutover_enabled' => false, 'runtime_http_verified' => false,
            'next_step' => 'Cocokkan laporan per PT/outlet/marking, ekspor, AR/AP, periode historis, reversal dan HTTP negative UAT; I17 memutuskan sign-off dan aktivasi reader.'];
    }
}
