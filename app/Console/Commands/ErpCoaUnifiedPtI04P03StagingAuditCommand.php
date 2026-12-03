<?php

namespace App\Console\Commands;

use App\Services\Finance\PtGpGlStagingParityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Operator-only, no HTTP route; never writes a journal or changes GP status. */
final class ErpCoaUnifiedPtI04P03StagingAuditCommand extends Command
{
    protected $signature = 'erp-coa:pt-gp-gl-staging
        {--company=ALL : ALL|BKJB|MDMF|APB}
        {--posting= : Exact GP ULID, requires one company}
        {--json : JSON report}';
    protected $description = 'Read-only GP to per-company CoA journal staging parity';

    private const COUNTS = [
        'BKJB' => ['accounts' => 523, 'postable' => 410],
        'MDMF' => ['accounts' => 475, 'postable' => 362],
        'APB' => ['accounts' => 415, 'postable' => 302],
    ];

    public function handle(PtGpGlStagingParityService $service): int
    {
        $pt = strtoupper(trim((string) $this->option('company')));
        $posting = trim((string) ($this->option('posting') ?? ''));
        if ($pt !== 'ALL' && !array_key_exists($pt, self::COUNTS)) {
            $this->error('PT harus BKJB, MDMF, APB, atau ALL.');
            return self::FAILURE;
        }
        if ($posting !== '' && $pt === 'ALL') {
            $this->error('Audit satu posting membutuhkan --company yang spesifik.');
            return self::FAILURE;
        }
        try {
            $required = [
                'finance_v11_company_coas', 'finance_pt_journal_entries',
                'finance_pt_journal_lines', 'finance_general_postings',
                'finance_chart_of_accounts', 'finance_journal_entries',
                'finance_journal_entry_lines', 'finance_general_posting_journals',
            ];
            $missing = [];
            foreach ($required as $table) {
                if (!Schema::hasTable($table)) $missing[] = $table;
            }
            $selected = $pt === 'ALL' ? array_keys(self::COUNTS) : [$pt];
            $companyRows = [];
            foreach ($selected as $company) {
                $all = 0;
                $postable = 0;
                if (Schema::hasTable('finance_v11_company_coas')) {
                    $q = DB::table('finance_v11_company_coas')->where('company_code', $company);
                    $all = (clone $q)->count();
                    $postable = (clone $q)->where('is_active', true)
                        ->where('is_header', false)->where('is_postable', true)->count();
                }
                $companyRows[$company] = [
                    'master_accounts' => $all,
                    'postable_accounts' => $postable,
                    'master_ready' => $all === self::COUNTS[$company]['accounts']
                        && $postable === self::COUNTS[$company]['postable'],
                ];
            }
            $canInspect = $posting !== '' && $missing === []
                && $companyRows[$pt]['master_ready'];
            $sample = null;
            if ($canInspect) {
                $sample = $service->inspect($pt, $posting);
            }
            $status = 'STAGING_SOURCE_READY_POSTING_LOCKED';
            if ($missing !== []) {
                $status = 'STAGING_SCHEMA_REVIEW_REQUIRED';
            } else {
                foreach ($companyRows as $row) {
                    if (!$row['master_ready']) $status = 'STAGING_MASTER_REVIEW_REQUIRED';
                }
            }
            if ($sample !== null && $sample['findings'] !== []) {
                $status = 'STAGING_GP_GL_MAPPING_REVIEW_REQUIRED';
            }

            $result = [
                'contract' => 'ERP-COA-UNIFIED-PT-I04-P03',
                'mode' => 'CLI_READ_ONLY_NO_HTTP_SCOPE',
                'status' => $status,
                'company_filter' => $pt,
                'missing_tables' => $missing,
                'companies' => $companyRows,
                'posting_sample' => $sample,
                'master_account_ownership' => 'STRICT_PT',
                'combined_header_report' => ['BKJB', 'MDMF'],
                'apb_separate' => true,
                'gp_legacy_writer' => 'UNCHANGED',
                'gl_legacy_reader' => 'UNCHANGED',
                'pt_writer_armed' => false,
                'legacy_posting_deletion' => false,
                'database_writes' => 0,
                'gp_drafts_created' => 0,
                'gl_writes' => 0,
                'next_step' => 'Review exact GP samples, source-code mapping, existing legacy links, period/role/scope and Finance/DBA signoff before a single-writer cutover.',
            ];
            if ($this->option('json')) {
                $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } else {
                $this->info('GP/GL staging: '.$status);
                $this->warn('Tidak ada jurnal baru yang ditulis.');
            }
            return self::SUCCESS;
        } catch (Throwable $error) {
            $result = [
                'contract' => 'ERP-COA-UNIFIED-PT-I04-P03',
                'status' => 'SAFE_STOP_REVIEW_REQUIRED',
                'mode' => 'READ_ONLY',
                'company_filter' => $pt,
                'error' => $error->getMessage(),
                'database_writes' => 0,
                'gl_writes' => 0,
            ];
            if ($this->option('json')) {
                $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            } else {
                $this->error($error->getMessage());
            }
            return self::FAILURE;
        }
    }
}
