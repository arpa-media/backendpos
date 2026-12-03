<?php

namespace App\Services\Finance;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;

/**
 * Read-only PT ledger projection for F05 readiness, independent of legacy GL.
 * A missing POSTED fixture is PENDING evidence, NEVER a parity PASS.
 * Reversals are counted as their own opposite-signed posted journal lines.
 */
final class FinanceF03Hf07PtLedgerShadowService
{
    private const MAX_HEADERS = 500;
    private const REQUIRED = [
        'finance_v11_company_coas', 'finance_general_postings',
        'finance_pt_journal_entries', 'finance_pt_journal_lines',
        'finance_pt_general_posting_links',
    ];

    public function inspect(string $company, string $period = 'ALL'): array
    {
        $company = strtoupper(trim($company));
        if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)) {
            throw new InvalidArgumentException('Company wajib BKJB, MDMF, atau APB.');
        }
        $period = strtoupper(trim($period));
        if ($period !== 'ALL' && !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $period)) {
            throw new InvalidArgumentException('Periode gunakan ALL atau YYYY-MM.');
        }
        foreach (self::REQUIRED as $table) {
            if (!Schema::hasTable($table)) throw new LogicException('Tabel PT ledger belum tersedia: '.$table);
        }
        $periodFrom = $period === 'ALL' ? null : $period.'-01';
        $periodTo = $period === 'ALL' ? null : DateTimeImmutable::createFromFormat('!Y-m', $period)
            ->format('Y-m-t');
        $q = DB::table('finance_pt_journal_entries')->where('company_code', $company)
            ->where('status', 'POSTED');
        // Include all earlier journal dates so opening balances are not silently zero.
        if ($periodTo !== null) $q->where('journal_date', '<=', $periodTo);
        $headers = $q->orderBy('journal_date')->orderBy('id')->limit(self::MAX_HEADERS + 1)
            ->get(['id', 'company_code', 'source_type', 'source_id', 'source_key',
                'journal_date', 'status', 'total_debit', 'total_credit',
                'reversal_of_journal_id', 'reversal_journal_id']);
        if ($headers->count() > self::MAX_HEADERS) {
            return [
                'contract' => 'ERP-FIX-FINANCE-F03-HF07', 'company_code' => $company,
                'period' => $period, 'status' => 'AUDIT_LIMIT_REACHED_NO_PARTIAL_BALANCE',
                'limit' => self::MAX_HEADERS, 'posted_headers_at_least' => $headers->count(),
                'rows' => [], 'journal_findings' => ['PT_JOURNAL_AUDIT_LIMIT_REACHED'],
                'balance_certified' => false, 'database_writes' => 0,
            ];
        }

        $ids = $headers->pluck('id')->all();
        if ($ids === []) {
            return [
                'contract' => 'ERP-FIX-FINANCE-F03-HF07', 'company_code' => $company,
                'period' => $period, 'status' => 'NO_POSTED_PT_FIXTURES',
                'posted_journal_count' => 0, 'posted_line_count' => 0,
                'opening_total_debit' => '0.00', 'opening_total_credit' => '0.00',
                'period_total_debit' => '0.00', 'period_total_credit' => '0.00',
                'rows' => [], 'journal_findings' => [],
                'balance_certified' => false, 'database_writes' => 0,
            ];
        }

        $byId = $headers->keyBy('id');
        $lines = DB::table('finance_pt_journal_lines')
            ->where('company_code', $company)->whereIn('journal_entry_id', $ids)
            ->orderBy('journal_entry_id')->orderBy('line_no')
            ->get(['journal_entry_id', 'company_code', 'company_coa_id', 'line_no',
                'account_code', 'account_name', 'account_type', 'normal_balance', 'debit', 'credit']);
        $coaIds = $lines->pluck('company_coa_id')->unique()->all();
        $coas = DB::table('finance_v11_company_coas')->where('company_code', $company)
            ->whereIn('id', $coaIds)->get(['id', 'company_code'])->keyBy('id');
        $links = DB::table('finance_pt_general_posting_links')
            ->where('company_code', $company)->whereIn('journal_entry_id', $ids)
            ->get(['general_posting_id', 'company_code', 'posting_version',
                'journal_entry_id', 'source_key'])->groupBy('journal_entry_id');
        $gpIds = $headers->pluck('source_id')->filter()->unique()->all();
        $gps = DB::table('finance_general_postings')->where('company_code', $company)
            ->whereIn('id', $gpIds)->get(['id', 'status', 'posting_version'])->keyBy('id');

        $issues = []; $accounts = []; $headerTotals = []; $journalCoaTotals = [];
        foreach ($headers as $j) {
            $headerTotals[(string) $j->id] = ['debit' => 0, 'credit' => 0, 'count' => 0];
            $linked = $links->get((string) $j->id, collect());
            $gp = $gps->get((string) $j->source_id);
            if ($j->source_type === 'GENERAL') {
                if ($linked->count() !== 1 || !$gp
                    || $linked->first()?->general_posting_id !== $j->source_id
                    || (string) $linked->first()?->source_key !== (string) $j->source_key
                    || (int) $linked->first()?->posting_version !== (int) $gp->posting_version) {
                    $issues[] = 'PT_ORIGINAL_GP_VERSION_LINK_MISMATCH';
                }
                if ($gp && (($j->reversal_journal_id === null && $gp->status !== 'POSTED')
                    || ($j->reversal_journal_id !== null && $gp->status !== 'DRAFT'))) {
                    $issues[] = 'PT_ORIGINAL_GP_LIFECYCLE_MISMATCH';
                }
            } elseif ($j->source_type === 'GENERAL_REVERSAL') {
                $original = $byId->get((string) $j->reversal_of_journal_id);
                if (!$original || $original->source_type !== 'GENERAL'
                    || $original->reversal_journal_id !== $j->id
                    || $original->source_id !== $j->source_id || !$gp
                    || $gp->status !== 'DRAFT' || $linked->count() !== 0) {
                    $issues[] = 'PT_REVERSAL_PAIR_OR_GP_LIFECYCLE_MISMATCH';
                }
            } else {
                $issues[] = 'PT_SOURCE_TYPE_NOT_CERTIFIED';
            }
        }

        foreach ($lines as $line) {
            $jid = (string) $line->journal_entry_id;
            $j = $byId->get($jid);
            if (!$j || (string) $line->company_code !== $company) {
                $issues[] = 'CROSS_COMPANY_OR_ORPHAN_PT_LINE';
                continue;
            }
            $ht = &$headerTotals[$jid];
            $ht['count']++;
            if ((int) $line->line_no !== $ht['count'] || !$coas->has((string) $line->company_coa_id)) {
                $issues[] = 'PT_LINE_SEQUENCE_OR_COA_COMPANY_MISMATCH';
            }
            try {
                $d = PtJournalDraftPlanner::decimalToCents((string) $line->debit);
                $c = PtJournalDraftPlanner::decimalToCents((string) $line->credit);
            } catch (\Throwable $e) {
                $issues[] = 'PT_LINE_DECIMAL_INVALID';
                unset($ht);
                continue;
            }
            if ($d < 0 || $c < 0 || ($d === 0 && $c === 0) || ($d > 0 && $c > 0)
                || !in_array((string) $line->normal_balance, ['DEBIT', 'CREDIT'], true)) {
                $issues[] = 'PT_LINE_DEBIT_CREDIT_SIDE_INVALID';
            }
            $ht['debit'] += $d; $ht['credit'] += $c;
            unset($ht);
            $coaId = (string) $line->company_coa_id;
            $journalCoaTotals[$jid][$coaId] ??= ['debit' => 0, 'credit' => 0];
            $journalCoaTotals[$jid][$coaId]['debit'] += $d;
            $journalCoaTotals[$jid][$coaId]['credit'] += $c;
            $accounts[$coaId] ??= [
                'coa_id' => $coaId, 'code' => (string) $line->account_code,
                'name' => (string) $line->account_name,
                'account_type' => (string) $line->account_type,
                'normal_balance' => (string) $line->normal_balance,
                'opening_debit_cents' => 0, 'opening_credit_cents' => 0,
                'period_debit_cents' => 0, 'period_credit_cents' => 0,
            ];
            $bucket = $periodFrom !== null && (string) $j->journal_date < $periodFrom
                ? 'opening' : 'period';
            $accounts[$coaId][$bucket.'_debit_cents'] += $d;
            $accounts[$coaId][$bucket.'_credit_cents'] += $c;
        }

        $openingDebit = 0; $openingCredit = 0; $periodDebit = 0; $periodCredit = 0;
        foreach ($headers as $j) {
            $t = $headerTotals[(string) $j->id];
            try {
                if ($t['count'] < 2 || $t['count'] > 100 || $t['debit'] <= 0
                    || $t['debit'] !== $t['credit']
                    || $t['debit'] !== PtJournalDraftPlanner::decimalToCents((string) $j->total_debit)
                    || $t['credit'] !== PtJournalDraftPlanner::decimalToCents((string) $j->total_credit)) {
                    $issues[] = 'PT_JOURNAL_HEADER_LINE_NOT_BALANCED';
                }
            } catch (\Throwable $e) {
                $issues[] = 'PT_JOURNAL_HEADER_DECIMAL_INVALID';
            }
            if ($periodFrom !== null && (string) $j->journal_date < $periodFrom) {
                $openingDebit += $t['debit']; $openingCredit += $t['credit'];
            } else {
                $periodDebit += $t['debit']; $periodCredit += $t['credit'];
            }
            if ($j->source_type === 'GENERAL_REVERSAL') {
                $originalId = (string) $j->reversal_of_journal_id;
                if ($byId->has($originalId)) {
                    $originalTotals = $headerTotals[$originalId];
                    if ($originalTotals['debit'] !== $t['credit']
                        || $originalTotals['credit'] !== $t['debit']) {
                        $issues[] = 'PT_REVERSAL_HEADER_NOT_EXACT_OPPOSITE';
                    }
                    $originalCoas = $journalCoaTotals[$originalId] ?? [];
                    $reverseCoas = $journalCoaTotals[(string) $j->id] ?? [];
                    foreach (array_unique(array_merge(array_keys($originalCoas), array_keys($reverseCoas))) as $coaId) {
                        if (($originalCoas[$coaId]['debit'] ?? 0) !== ($reverseCoas[$coaId]['credit'] ?? 0)
                            || ($originalCoas[$coaId]['credit'] ?? 0) !== ($reverseCoas[$coaId]['debit'] ?? 0)) {
                            $issues[] = 'PT_REVERSAL_COA_NOT_EXACT_OPPOSITE';
                            break;
                        }
                    }
                }
            }
        }
        if ($openingDebit !== $openingCredit || $periodDebit !== $periodCredit) {
            $issues[] = 'PT_TRIAL_BALANCE_TOTALS_MISMATCH';
        }
        $rows = [];
        foreach ($accounts as $account) {
            $openingNet = $account['opening_debit_cents'] - $account['opening_credit_cents'];
            $endingNet = $openingNet + $account['period_debit_cents'] - $account['period_credit_cents'];
            $rows[] = [
                'coa_id' => $account['coa_id'], 'code' => $account['code'],
                'name' => $account['name'], 'account_type' => $account['account_type'],
                'normal_balance' => $account['normal_balance'],
                'opening_debit' => self::amount(max(0, $openingNet)),
                'opening_credit' => self::amount(max(0, -$openingNet)),
                'movement_debit' => self::amount($account['period_debit_cents']),
                'movement_credit' => self::amount($account['period_credit_cents']),
                'ending_debit' => self::amount(max(0, $endingNet)),
                'ending_credit' => self::amount(max(0, -$endingNet)),
            ];
        }
        usort($rows, static fn ($a, $b) => [$a['code'], $a['coa_id']] <=> [$b['code'], $b['coa_id']]);
        $issues = array_values(array_unique($issues));
        return [
            'contract' => 'ERP-FIX-FINANCE-F03-HF07', 'company_code' => $company,
            'period' => $period, 'status' => $issues === []
                ? 'PT_SHADOW_MATH_PASS_NOT_CUTOVER_CERTIFIED' : 'PT_SHADOW_REVIEW_REQUIRED',
            'posted_journal_count' => $headers->count(), 'posted_line_count' => $lines->count(),
            'opening_total_debit' => self::amount($openingDebit),
            'opening_total_credit' => self::amount($openingCredit),
            'period_total_debit' => self::amount($periodDebit),
            'period_total_credit' => self::amount($periodCredit),
            'rows' => $rows, 'journal_findings' => $issues,
            'balance_certified' => $issues === [], 'database_writes' => 0,
        ];
    }

    private static function amount(int $cents): string
    {
        return PtJournalDraftPlanner::centsToDecimal($cents);
    }
}
