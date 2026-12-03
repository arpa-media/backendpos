<?php

namespace App\Console\Commands;

use App\Support\Finance\FinanceGeneralPostingReadGate;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * I07: strictly read-only database audit. Output --out writes an evidence JSON
 * locally, never changes CoA mappings, GL journals, permissions or cutover flags.
 */
final class ErpAfV1I07GlBridgeAuditCommand extends Command
{
    protected $signature = 'erp-af:i07-gl-bridge-audit
        {--company=ALL : ALL|BKJB|MDMF|APB}
        {--from= : Business date YYYY-MM-DD, default last 7 days}
        {--to= : Business date YYYY-MM-DD, default current Asia/Makassar date}
        {--sample=10 : Maximum 1..20 anomaly rows per probe}
        {--json : JSON-only output}
        {--out= : Optional safe JSON basename, stored in storage/app/private/erp-af-v1-i07}
        {--strict : Warnings also fail the command}';

    protected $description = 'ERP AF V1 I07 read-only PT CoA crosswalk, Finance mapping and balanced GL preflight.';

    private array $checks = [];
    private array $companies = [];
    private string $fromDate = '';
    private string $toDate = '';
    private int $sample = 10;

    private const EXPECTED = ['BKJB' => 523, 'MDMF' => 475, 'APB' => 415];
    private const WORKBOOK_SHA256 = '9825476fde1c4821ef78f8daa90a0e6798eeb51e7b978e68041080f2b0d4fd04';
    private const REQUIRED = [
        'finance_v11_company_coas', 'finance_v11_coa_mappings', 'finance_v11_i10_coa_gl_bridges',
        'finance_chart_of_accounts', 'finance_general_postings', 'finance_general_posting_journals',
        'finance_journal_entries', 'finance_journal_entry_lines', 'finance_companies',
    ];

    public function handle(): int
    {
        $company = strtoupper(trim((string)$this->option('company')));
        if ($company !== 'ALL' && !array_key_exists($company, self::EXPECTED)) {
            return $this->invalid('Gunakan --company=ALL|BKJB|MDMF|APB.');
        }
        $this->companies = $company === 'ALL' ? array_keys(self::EXPECTED) : [$company];
        $this->sample = (int)$this->option('sample');
        $today = now('Asia/Makassar')->toDateString();
        $this->toDate = trim((string)$this->option('to')) ?: $today;
        $this->fromDate = trim((string)$this->option('from')) ?: date('Y-m-d', strtotime($this->toDate.' -6 days'));
        $validDate = static fn (string $date): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1
            && ($d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date)) !== false && $d->format('Y-m-d') === $date;
        if (!$validDate($this->fromDate) || !$validDate($this->toDate)
            || $this->fromDate > $this->toDate
            || (strtotime($this->toDate) - strtotime($this->fromDate)) > 31*86400
            || $this->sample < 1 || $this->sample > 20) {
            return $this->invalid('Tanggal bisnis harus valid, berurutan, maksimum 32 tanggal; --sample=1..20.');
        }
        $output = trim((string)$this->option('out'));
        if ($output !== '' && !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,95}\.json$/D', $output)) {
            return $this->invalid('--out harus basename JSON aman (tanpa direktori).');
        }
        try {
            $missing = array_values(array_filter(self::REQUIRED, static fn (string $name) => !Schema::hasTable($name)));
            $this->add('schema', $missing ? 'BLOCKER' : 'PASS', ['missing_tables' => $missing]);
            if (!$missing) {
                $this->coaChecks();
                $this->bridgeChecks();
                $this->ledgerChecks();
                $this->cutoverCheck();
            }
        } catch (Throwable $e) {
            report($e);
            $this->add('execution', 'BLOCKER', ['error_type' => get_class($e),
                'note' => 'Baca Laravel log; stack/SQL/identitas dokumen tidak dibocorkan ke output.']);
        }
        $block = count(array_filter($this->checks, static fn ($r) => $r['status'] === 'BLOCKER'));
        $warn = count(array_filter($this->checks, static fn ($r) => $r['status'] === 'WARNING'));
        $status = $block ? 'BLOCKED' : ($warn ? 'WARNINGS' : 'CHECKS_PASS');
        $payload = [
            'version' => 'ERP-AF-V1-I07', 'mode' => 'READ_ONLY', 'status' => $status,
            'scope' => ['companies' => $this->companies, 'business_date_from' => $this->fromDate,
                'business_date_to' => $this->toDate, 'sample' => $this->sample],
            'summary' => ['blockers' => $block, 'warnings' => $warn], 'checks' => $this->checks,
            'note' => 'Tidak mengaktifkan cutover. CHECKS_PASS bukan UAT/sign-off I24 atau jaminan seluruh tanggal historis.',
        ];
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($output !== '') {
            $dir = storage_path('app/private/erp-af-v1-i07');
            if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
                return $this->invalid('Tidak dapat membuat folder evidence private.');
            }
            $destination = $dir.DIRECTORY_SEPARATOR.$output;
            if (file_put_contents($destination, $json."\n", LOCK_EX) === false) {
                return $this->invalid('Gagal menyimpan JSON evidence.');
            }
            @chmod($destination, 0600);
        }
        if ($this->option('json')) $this->line($json);
        else {
            foreach ($this->checks as $r) $this->line(str_pad($r['status'], 9).' '.$r['code'].' '.json_encode($r['details'], JSON_UNESCAPED_SLASHES));
            $this->line("STATUS={$status} blockers={$block} warnings={$warn}");
            if ($output !== '') $this->line('Saved private JSON: '.$output);
        }
        return $block || ($this->option('strict') && $warn) ? self::FAILURE : self::SUCCESS;
    }

    private function coaChecks(): void
    {
        foreach ($this->companies as $company) {
            $row = DB::table('finance_v11_company_coas')->where('company_code', $company)
                ->selectRaw('COUNT(*) as total')
                ->selectRaw('COALESCE(SUM(CASE WHEN is_active = 1 AND is_postable = 1 AND is_header = 0 THEN 1 ELSE 0 END),0) as postable')
                ->selectRaw('COUNT(DISTINCT workbook_sha256) as workbook_versions')->first();
            $badSha = DB::table('finance_v11_company_coas')->where('company_code', $company)
                ->where('workbook_sha256', '<>', self::WORKBOOK_SHA256)->exists();
            $total = (int)($row->total ?? 0);
            $this->add('coa_import_'.$company,
                $total === self::EXPECTED[$company] && !$badSha && (int)$row->workbook_versions === 1 && (int)$row->postable > 0 ? 'PASS' : 'BLOCKER',
                ['actual_count' => $total, 'expected_count' => self::EXPECTED[$company],
                    'postable_active' => (int)$row->postable, 'workbook_sha_match' => !$badSha && $total > 0,
                    'workbook_version_count' => (int)$row->workbook_versions]);
        }
    }

    private function bridgeChecks(): void
    {
        foreach ($this->companies as $company) {
            $active = DB::table('finance_v11_i10_coa_gl_bridges')->where('company_code', $company)
                ->where('is_active', true)->count();
            $invalid = DB::table('finance_v11_i10_coa_gl_bridges as b')
                ->leftJoin('finance_v11_company_coas as c', 'c.id', '=', 'b.v11_coa_id')
                ->leftJoin('finance_chart_of_accounts as gl', 'gl.id', '=', 'b.legacy_coa_id')
                ->where('b.company_code', $company)->where('b.is_active', true)
                ->where(function (Builder $q): void {
                    $q->whereNull('c.id')->orWhereNull('gl.id')
                        ->orWhereColumn('c.company_code', '<>', 'b.company_code')
                        ->orWhereColumn('c.code', '<>', 'gl.code')
                        ->orWhere('c.is_header', true)->orWhere('c.is_active', false)
                        ->orWhere('c.is_postable', false)->orWhere('gl.is_active', false)
                        ->orWhere('gl.is_postable', false);
                })->limit($this->sample)->pluck('b.id')->all();
            $this->add('crosswalk_'.$company, $invalid || $active === 0 ? 'BLOCKER' : 'PASS',
                ['active_crosswalks' => $active, 'invalid_sample_ids' => $invalid]);
            $brokenMappings = DB::table('finance_v11_coa_mappings as m')
                ->leftJoin('finance_v11_company_coas as c', 'c.id', '=', 'm.coa_id')
                ->leftJoin('finance_v11_i10_coa_gl_bridges as b', function ($join): void {
                    $join->on('b.v11_coa_id', '=', 'm.coa_id')
                        ->on('b.company_code', '=', 'm.company_code')->where('b.is_active', true);
                })
                ->leftJoin('finance_chart_of_accounts as gl', 'gl.id', '=', 'b.legacy_coa_id')
                ->where('m.company_code', $company)->where('m.is_active', true)
                ->where(function (Builder $q): void {
                    $q->whereNull('c.id')->orWhereNull('b.id')->orWhereNull('gl.id')
                        ->orWhereColumn('c.company_code', '<>', 'm.company_code')
                        ->orWhereColumn('c.code', '<>', 'gl.code')
                        ->orWhere('c.is_active', false)->orWhere('c.is_postable', false)
                        ->orWhere('c.is_header', true)->orWhere('gl.is_active', false)
                        ->orWhere('gl.is_postable', false);
                })->limit($this->sample)->pluck('m.id')->all();
            $mappingTotal = DB::table('finance_v11_coa_mappings')
                ->where('company_code', $company)->where('is_active', true)->count();
            $this->add('mapping_to_bridge_'.$company,
                $brokenMappings || $mappingTotal === 0 ? 'BLOCKER' : 'PASS',
                ['active_mappings' => $mappingTotal, 'invalid_sample_ids' => $brokenMappings]);
        }
    }

    private function ledgerChecks(): void
    {
        $badJournals = DB::table('finance_journal_entries as e')
            ->leftJoin('finance_journal_entry_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->whereIn('e.company_code', $this->companies)
            ->whereBetween('e.business_date', [$this->fromDate, $this->toDate])
            ->where('e.status', 'POSTED')
            ->groupBy('e.id', 'e.company_code', 'e.total_debit', 'e.total_credit')
            ->havingRaw('ABS(COALESCE(SUM(l.debit),0)-COALESCE(SUM(l.credit),0)) >= 0.005')
            ->orHavingRaw('ABS(COALESCE(SUM(l.debit),0)-e.total_debit) >= 0.005')
            ->orHavingRaw('ABS(COALESCE(SUM(l.credit),0)-e.total_credit) >= 0.005')
            ->orHavingRaw('COALESCE(SUM(l.debit),0) <= 0')
            ->limit($this->sample)->pluck('e.id')->all();
        $this->add('posted_journal_balance', $badJournals ? 'BLOCKER' : 'PASS',
            ['invalid_sample_journal_ids' => $badJournals]);
        $base = DB::table('finance_journal_entries as e')
            ->join('finance_journal_entry_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->leftJoin('finance_v11_i10_coa_gl_bridges as b', function ($join): void {
                $join->on('b.company_code', '=', 'e.company_code')
                    ->on('b.legacy_coa_id', '=', 'l.account_id')->where('b.is_active', true);
            })
            ->leftJoin('finance_v11_company_coas as c', function ($join): void {
                $join->on('c.id', '=', 'b.v11_coa_id')
                    ->on('c.company_code', '=', 'e.company_code')
                    ->on('c.code', '=', 'l.account_code')->where('c.is_active', true)
                    ->where('c.is_header', false)->where('c.is_postable', true);
            })
            ->whereIn('e.company_code', $this->companies)
            ->whereBetween('e.business_date', [$this->fromDate, $this->toDate])
            ->where('e.status', 'POSTED')
            ->whereNull('e.reversal_of_journal_id')->whereNull('e.reversal_journal_id');
        FinanceGeneralPostingReadGate::applyActive($base, 'e');
        $unmapped = $base->whereNull('c.id')->limit($this->sample)
            ->get(['e.id as journal_entry_id', 'e.company_code', 'l.account_code as legacy_code'])->all();
        $this->add('canonical_projection_coverage', $unmapped ? 'BLOCKER' : 'PASS',
            ['unmapped_sample' => array_map(fn ($r) => (array)$r, $unmapped)]);
    }

    private function cutoverCheck(): void
    {
        if (!Schema::hasTable('finance_v11_i24_cutover_modules')) {
            $this->add('cutover_gate_i24', 'WARNING', ['note' => 'I24 cutover table not installed; no new activation requested.']);
            return;
        }
        $rows = DB::table('finance_v11_i24_cutover_modules')
            ->orderBy('module_key')->get(['module_key', 'enabled']);
        $this->add('cutover_gate_i24', 'PASS', ['module_flags' => $rows->map(fn ($r) => [
            'module' => $r->module_key, 'enabled' => (bool)$r->enabled,
        ])->all(), 'note' => 'I07 never changes these flags.']);
    }

    private function add(string $code, string $status, array $details): void
    {
        $this->checks[] = ['code' => $code, 'status' => $status, 'details' => $details];
    }

    private function invalid(string $message): int
    {
        $this->error($message);
        return self::FAILURE;
    }
}
