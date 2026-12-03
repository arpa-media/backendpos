<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use Illuminate\Support\Facades\DB;

/** Read-only: one GP/GL source, immutable audit fingerprint and no policy bypass. */
final class I17AccountingGateService
{
    public function __construct(private readonly I16FinanceReportParityService $i16) {}

    private static function sha(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** Detect changes even to source records outside selected audit sample. */
    private function sourceFingerprint(string $company, string $to): string
    {
        $gp = DB::table('finance_general_postings')->where('company_code', $company)
            ->where('journal_date', '<=', $to)
            ->selectRaw('COUNT(*) as n, MAX(updated_at) as latest, MAX(id) as last_id')->first();
        $bridges = DB::table('finance_v11_i10_coa_gl_bridges')
            ->where('company_code', $company)
            ->orderBy('legacy_coa_id')->get(['legacy_coa_id', 'v11_coa_id', 'is_active',
                'approved_by_user_id', 'updated_at']);
        $coas = DB::table('finance_v11_company_coas')->where('company_code', $company)
            ->orderBy('code')->get(['id', 'code', 'account_type', 'normal_balance',
                'is_active', 'is_header', 'is_postable', 'updated_at']);
        $entries = DB::table('finance_journal_entries')->where('company_code', $company)
            ->where('journal_date', '<=', $to)
            ->selectRaw('COUNT(*) as n, MAX(updated_at) as latest, MAX(id) as last_id')->first();
        $rules = DB::table('finance_financial_statement_rules')
            ->orderBy('account_id')->get(['account_id', 'balance_sheet_section',
                'profit_loss_section', 'cash_flow_section', 'is_cash_account']);
        return self::sha(['gp' => $gp, 'entries' => $entries,
            'bridges' => $bridges->all(), 'company_coas' => $coas->all(),
            'statement_rules' => $rules->all()]);
    }

    public function audit(string $company, string $from, string $to,
        string $marking, ?array $outlets, bool $corporate): array
    {
        $audit = $this->i16->audit($company, $from, $to, $marking, $outlets, $corporate);
        $source = $this->sourceFingerprint($company, $to);
        $issues = $audit['issues'] ?? [];
        if (($audit['status'] ?? '') !== 'STATIC_NUMERIC_PARITY_CANDIDATE') {
            $issues[] = 'I16_NUMERIC_PARITY_NOT_READY';
        }
        if (($audit['legacy_parity']['status'] ?? '') !== 'NUMERIC_MATCH') {
            $issues[] = 'EXISTING_REPORT_PARITY_REQUIRED';
        }
        if (($audit['dual_writer']['overlap_count'] ?? 0) > 0) {
            $issues[] = 'DUAL_WRITER_OVERLAP';
        }
        $issues = array_values(array_unique($issues));
        $fingerprint = self::sha(['source' => $source, 'scope' => [$company, $from, $to, $marking,
            $outlets === null ? null : array_values($outlets), $corporate],
            'summary' => $audit['summary'], 'rows' => $audit['rows'],
            'legacy_parity' => $audit['legacy_parity'], 'invoices' => $audit['invoice_outstanding'],
            'issues' => $issues]);
        return ['contract' => 'ERP-RA-V1-I17', 'mode' => 'READ_ONLY',
            'company_code' => $company, 'date_from' => $from, 'date_to' => $to,
            'marking' => $marking, 'status' => $issues ? 'BLOCKED' : 'PARITY_CANDIDATE',
            'issues' => $issues, 'summary' => $audit['summary'],
            'legacy_parity' => $audit['legacy_parity'], 'dual_writer' => $audit['dual_writer'],
            'parity_fingerprint' => $fingerprint, 'source_fingerprint' => $source,
            'database_writes' => 0, 'auto_post_gl' => false, 'runtime_http_verified' => false,
            'gate' => 'NO_GO_PRODUCTION_UNTIL_UAT_SIGNOFF'];
    }
}
