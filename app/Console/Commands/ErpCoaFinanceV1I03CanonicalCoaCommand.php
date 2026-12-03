<?php

namespace App\Console\Commands;

use App\Services\ErpCoaFinanceV1\I03CanonicalCoaService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

final class ErpCoaFinanceV1I03CanonicalCoaCommand extends Command
{
    protected $signature = 'erp-coa-finance:i03-canonical
        {--company=ALL : ALL|BKJB|MDMF|APB}
        {--db-check : Read-only schema and existing-master comparison}
        {--import : Explicit append-only import into I03 canonical shadow tables}
        {--verify : Read-only exact comparison against committed I03 canonical master}
        {--confirm-source-sha256= : Approved latest Excel workbook fingerprint}
        {--operator= : Real Finance operator name/identifier}
        {--backup-ref= : Verified live DB backup evidence reference}
        {--restore-ref= : Staging restore rehearsal evidence reference}
        {--db-probe-ref= : Read-only live FK and historical posting audit reference}
        {--ack-legacy-preserved : Explicitly accept that old masters and postings remain untouched}
        {--ack-production : Additional production environment confirmation}';

    protected $description = 'ERP COA FINANCE V1 I03 append-only per-PT canonical master; source preview by default.';

    public function handle(I03CanonicalCoaService $service): int
    {
        try {
            $company = strtoupper(trim((string) $this->option('company')));
            if ($company !== 'ALL' && ! array_key_exists($company, I03CanonicalCoaService::EXPECTED)) {
                throw new RuntimeException('Invalid --company. Choose ALL, BKJB, MDMF or APB.');
            }
            if ($this->option('import') && $this->option('verify')) {
                throw new RuntimeException('--import and --verify cannot run together.');
            }
            $builds = $service->builds($company);
            if ($this->option('verify')) {
                $result = $service->verify($builds);
                $this->printReport(['contract' => I03CanonicalCoaService::CONTRACT,
                    'mode' => 'VERIFY_READ_ONLY', 'source_sha256' => I03CanonicalCoaService::WORKBOOK_SHA256,
                    'companies' => $result, 'db_writes' => 0]);
                return collect($result)->every(fn (array $row): bool => $row['status'] === 'PASS')
                    ? self::SUCCESS : self::FAILURE;
            }
            if (! $this->option('import')) {
                $preview = $service->preview($builds, (bool) $this->option('db-check'));
                $this->printReport($preview);
                return in_array($preview['status'], ['BLOCKED', 'BLOCKED_SOURCE'], true)
                    ? self::FAILURE : self::SUCCESS;
            }
            if ((string) $this->option('confirm-source-sha256') !== I03CanonicalCoaService::WORKBOOK_SHA256) {
                throw new RuntimeException('Required --confirm-source-sha256 does not match approved workbook.');
            }
            if (! $this->option('ack-legacy-preserved')) {
                throw new RuntimeException('Required --ack-legacy-preserved. This I03 stage does not replace legacy CoA.');
            }
            if (app()->environment('production') && ! $this->option('ack-production')) {
                throw new RuntimeException('Production requires --ack-production after backup and restore evidence review.');
            }
            $operator = trim((string) ($this->option('operator') ?? ''));
            $backup = trim((string) ($this->option('backup-ref') ?? ''));
            $restore = trim((string) ($this->option('restore-ref') ?? ''));
            $probe = trim((string) ($this->option('db-probe-ref') ?? ''));
            $result = $service->import($builds, $operator, $backup, $restore, $probe);
            $this->printReport([
                'contract' => I03CanonicalCoaService::CONTRACT,
                'mode' => 'APPEND_ONLY_IMPORT', 'source_sha256' => I03CanonicalCoaService::WORKBOOK_SHA256,
                'companies' => $result,
                'legacy_coa_or_journal_updates' => 0,
                'posting_cutover_activated' => false,
                'next_step' => 'Run --verify; no I06 bridge/cutover before Finance signoff.',
            ]);
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('ERP COA FINANCE I03 BLOCKED: '.$exception->getMessage());
            return self::FAILURE;
        }
    }

    private function printReport(array $report): void
    {
        $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
