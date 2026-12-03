<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Finance\PtJournalPeriodEvidenceService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB, Schema};
use Throwable;

/** Read-only sample regression: no synthetic GP, account maps, or ledger writes. */
final class ErpRaV1I14bAccountingRegressionCommand extends Command
{
    protected $signature = 'erp-ra:i14b-accounting-regression
        {--company= : BKJB/MDMF}
        {--posting= : Existing V11 General Posting ULID}
        {--json : JSON output}';

    protected $description = 'I14-B read-only General Posting to GL/CoA parity evidence; never unlocks posting.';

    private static function cents(string $value): ?int
    {
        if (!preg_match('/^(-?)(\d{1,15})(?:\.(\d{1,2}))?$/D', $value, $m)) return null;
        return ($m[1] === '-' ? -1 : 1) * ((int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0'));
    }

    public function handle(): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        $posting = trim((string) $this->option('posting'));
        $out = ['contract' => 'ERP-RA-V1-I14-B', 'mode' => 'READ_ONLY',
            'company_code' => $company, 'general_posting_id' => $posting,
            'database_writes' => 0, 'auto_post_gl' => false, 'gate' => 'NO_GO',
            'runtime_http_verified' => false, 'manual_uat_passed' => false,
            'status' => 'REVIEW_REQUIRED', 'checks' => [],
            'tax_mdr_discount_variance' => 'MANUAL_SOURCE_AND_ACCOUNTING_PARITY_REQUIRED'];
        $add = static function (string $code, string $status, string $note) use (&$out): void {
            $out['checks'][] = compact('code', 'status', 'note');
        };
        try {
            if (!in_array($company, ['BKJB', 'MDMF'], true)
                || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $posting)) {
                throw new \InvalidArgumentException('Wajib --company=BKJB|MDMF --posting=ULID_GP_VALID');
            }
            foreach (['finance_general_postings', 'finance_general_posting_journals',
                'finance_journal_entries', 'finance_journal_entry_lines',
                'finance_v11_company_coas', 'finance_v11_i10_coa_gl_bridges'] as $table) {
                if (!Schema::hasTable($table)) throw new \RuntimeException('Skema belum siap: '.$table);
            }
            $gp = DB::table('finance_general_postings')->where('id', $posting)
                ->where('company_code', $company)->first();
            if (!$gp) throw new \InvalidArgumentException('General Posting tidak ada pada PT ini.');
            $out['gp'] = ['status' => $gp->status, 'posting_version' => (int) $gp->posting_version,
                'business_date' => (string) $gp->business_date,
                'journal_date' => (string) $gp->journal_date,
                'is_v11_source' => str_starts_with((string) $gp->source_key, 'ERP11:')];
            $add('V11_SINGLE_WRITER', str_starts_with((string) $gp->source_key, 'ERP11:') ? 'PASS' : 'REVIEW_REQUIRED',
                'Gunakan GP dari modul Payroll/HPP V11; jangan memigrasi transaksi legacy otomatis.');
            $period = app(PtJournalPeriodEvidenceService::class)->inspect(
                $company, (string) $gp->business_date, (string) $gp->journal_date);
            $out['period'] = $period;
            $add('CUTOFF_PERIOD', $period['i06_periods_all_explicit_open'] ? 'EVIDENCE_ONLY' : 'BLOCKED',
                'Metadata I06 bukan bukti GP writer enforcing period; verifikasi HTTP lock/approval.');
            $links = DB::table('finance_general_posting_journals')->where('general_posting_id', $posting)
                ->orderByDesc('posting_version')->limit(100)->get();
            if ($links->count() >= 100) $add('GP_LINKAGE_TRUNCATED', 'BLOCKED', 'Audit manual lebih dari 99 link diperlukan.');
            $replay = $links->groupBy('posting_version')->every(static fn ($group): bool => $group->count() === 1);
            $add('GP_VERSION_UNIQUE', $replay ? 'PASS' : 'BLOCKED', 'Setiap versi GP maksimal satu journal link.');
            $current = $links->first();
            $out['linked_journal_count'] = $links->count();
            if ($gp->status === 'POSTED') {
                if (!$current || (int) $current->posting_version !== (int) $gp->posting_version) {
                    $add('POSTED_GP_GL_LINK', 'BLOCKED', 'GP POSTED tidak punya link GL versi terbaru.');
                } else {
                    $j = DB::table('finance_journal_entries')->where('id', $current->journal_entry_id)->first();
                    $add('POSTED_GP_GL_LINK', $j && $j->status === 'POSTED'
                        && $j->company_code === $company && $j->source_type === 'GENERAL'
                        && $j->source_id === $posting ? 'PASS' : 'BLOCKED',
                        'Jurnal GL harus POSTED dan ditulis satu GP pada PT sama.');
                    if ($j) {
                        $lines = DB::table('finance_journal_entry_lines')
                            ->where('journal_entry_id', $j->id)->orderBy('line_no')
                            ->limit(201)->get(['account_id', 'account_code', 'debit', 'credit']);
                        $debit = 0; $credit = 0; $valid = $lines->count() > 1 && $lines->count() <= 200;
                        $bridgeCount = 0;
                        foreach ($lines as $line) {
                            $dr = self::cents((string) $line->debit);
                            $cr = self::cents((string) $line->credit);
                            if ($dr === null || $cr === null || $dr < 0 || $cr < 0 || ($dr > 0 && $cr > 0)) $valid = false;
                            $debit += $dr ?? 0; $credit += $cr ?? 0;
                            $matches = DB::table('finance_v11_i10_coa_gl_bridges as b')
                                ->join('finance_v11_company_coas as c', 'c.id', '=', 'b.v11_coa_id')
                                ->where('b.company_code', $company)->where('b.legacy_coa_id', $line->account_id)
                                ->where('b.is_active', true)->where('c.company_code', $company)
                                ->where('c.is_active', true)->where('c.code', $line->account_code)
                                ->limit(2)->count();
                            if ($matches === 1) $bridgeCount++;
                        }
                        $balanced = $valid && $debit > 0 && $debit === $credit
                            && self::cents((string) $j->total_debit) === $debit
                            && self::cents((string) $j->total_credit) === $credit;
                        $out['journal'] = ['lines' => $lines->count(), 'debit_cents' => $debit,
                            'credit_cents' => $credit, 'bridge_matched_lines' => $bridgeCount];
                        $add('DOUBLE_ENTRY_BALANCE', $balanced ? 'PASS' : 'BLOCKED',
                            'Dr/Cr per baris dan header GL harus identik; tidak boleh sisi ganda atau negatif.');
                        $add('I10_PER_PT_COA_BRIDGE', $valid && $bridgeCount === $lines->count() ? 'PASS' : 'BLOCKED',
                            'Setiap GL account harus punya tepat satu CoA Perusahaan aktif lewat bridge I10.');
                    }
                }
            } else {
                $add('POSTED_GP_GL_LINK', 'PENDING_STAGE', 'GP belum POSTED; jangan menyimpulkan GL parity dari draft.');
            }
            $add('SOURCE_COMPONENTS_TAX_MDR_DISCOUNT_VARIANCE', 'MANUAL_UAT_REQUIRED',
                'Bandingkan dokumen sumber, jurnal draft, biaya/pajak/MDR/potongan, bank dan report aktual.');
            $add('HTTP_MATRIX_SPATIE_REPLAY_CROSS_PT', 'MANUAL_UAT_REQUIRED',
                'Uji dua aktor, periode tertutup, replay, lintas PT/outlet, callback GP dan saldo report.');
        } catch (Throwable $e) {
            $out['error'] = $e->getMessage();
            $add('QUERY_OR_SCHEMA', 'BLOCKED', 'Audit gagal tertutup. Tidak ada mutasi.');
        }
        $out['blockers'] = array_values(array_map(static fn (array $r): string => $r['code'],
            array_filter($out['checks'], static fn (array $r): bool => $r['status'] === 'BLOCKED')));
        if ($this->option('json')) $this->line(json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        else $this->table(['Check', 'Status', 'Note'], array_map('array_values', $out['checks']));
        return 0;
    }
}
