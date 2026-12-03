<?php

namespace App\Console\Commands;

use App\Services\ErpV11\I08CompanyCoaService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

final class ErpV11I08CompanyCoaCommand extends Command
{
    protected $signature = 'erp-v11:i08-coa
        {--company=ALL : ALL|BKJB|MDMF|APB}
        {--resolutions= : Path to human-approved code resolution JSON (must match workbook fingerprint)}
        {--apb-name-source= : hierarchy|mirror; REQUIRED to import/verify APB with differing source names}
        {--import : Import validated company account master (does not migrate existing journals)}
        {--verify : Compare imported master to validated worksheet snapshot, no writes}
        {--confirm-source-sha256= : Exact workbook fingerprint, required for --import}
        {--operator= : Human/operator identifier required for audit of imports}
        {--ack-production : Confirm backup and staged verification before writing on production}
        {--report-file= : Optional JSON validation report destination; preview only}
        {--show=12 : Maximum errors and warnings displayed per company}';

    protected $description = 'ERP V11 I08 company CoA: preview by default, approved duplicate resolution, safe import, verify.';

    public function handle(I08CompanyCoaService $service): int
    {
        try {
            $company = strtoupper(trim((string) $this->option('company')));
            if ($company !== 'ALL' && ! in_array($company, I08CompanyCoaService::COMPANIES, true)) {
                throw new RuntimeException('Company must be ALL, BKJB, MDMF or APB.');
            }
            if ($this->option('import') && $this->option('verify')) {
                throw new RuntimeException('--import and --verify are mutually exclusive.');
            }
            $rawPolicy = trim((string) ($this->option('apb-name-source') ?? ''));
            $policy = $rawPolicy === '' ? null : strtolower($rawPolicy);
            if ($policy !== null && ! in_array($policy, ['hierarchy', 'mirror'], true)) {
                throw new RuntimeException('--apb-name-source must be hierarchy or mirror.');
            }
            $source = $service->source();
            $resolutionPath = trim((string) ($this->option('resolutions') ?? ''));
            $resolutions = $service->resolutions($resolutionPath ?: null, $source['workbook_sha256']);
            $selected = $company === 'ALL' ? I08CompanyCoaService::COMPANIES : [$company];
            $builds = [];
            foreach ($selected as $code) {
                $builds[] = $service->build($source, $code,
                    (array) ($resolutions['companies'][$code] ?? []), $policy);
            }
            $this->info('ERP V11 I08 company-CoA source fingerprint: '.$source['workbook_sha256']);
            $this->line('Legacy finance_chart_of_accounts and all journal postings are NOT modified.');
            $maxShow = max(0, min(80, (int) $this->option('show')));
            $report = ['workbook_sha256' => $source['workbook_sha256'],
                'policy' => $policy, 'companies' => []];
            foreach ($builds as $b) {
                $this->table(['Company', 'Accounts', 'Duplicate source code groups', 'APB name differences', 'Blockers'], [[
                    $b['company'], count($b['rows']), $b['duplicate_count'], $b['mirror_conflict_count'], count($b['errors']),
                ]]);
                foreach (array_slice($b['errors'], 0, $maxShow) as $error) $this->error('[BLOCK] '.$error);
                if (count($b['errors']) > $maxShow) $this->warn('... '.(count($b['errors'])-$maxShow).' more blockers not shown');
                foreach (array_slice($b['warnings'], 0, $maxShow) as $warning) $this->warn('[SOURCE] '.$warning);
                if (count($b['warnings']) > $maxShow) $this->line('... '.(count($b['warnings'])-$maxShow).' more source notices');
                $report['companies'][$b['company']] = [
                    'row_count' => count($b['rows']), 'errors' => $b['errors'],
                    'warnings' => $b['warnings'], 'duplicate_groups' => $b['duplicate_count'],
                    'name_conflicts' => $b['mirror_conflict_count'],
                ];
            }
            if (! $this->option('import') && ! $this->option('verify')) {
                if ($path = trim((string) $this->option('report-file'))) {
                    if (is_dir($path) || ! is_dir(dirname($path))) {
                        throw new RuntimeException('Report destination must be a writable file in an existing directory.');
                    }
                    if (file_exists($path)) {
                        throw new RuntimeException('Report destination exists: refusing overwrite: '.$path);
                    }
                    $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    if (file_put_contents($path, $json, LOCK_EX) === false) {
                        throw new RuntimeException('Cannot write validation report.');
                    }
                    $this->info('Validation report saved: '.$path);
                }
                $this->warn('PREVIEW ONLY: no database writes. Fix duplicate codes and choose APB naming before import.');
                return self::SUCCESS;
            }
            $blockers = array_sum(array_map(static fn (array $b): int => count($b['errors']), $builds));
            if ($blockers > 0) {
                $this->error('BLOCKED: '.$blockers.' validation errors across selected companies. No database writes.');
                return self::FAILURE;
            }
            if ($this->option('verify')) {
                $result = $service->verify($builds, $source);
                foreach ($result as $code => $data) {
                    $this->line("VERIFY {$code}: {$data['status']} — {$data['count']} accounts");
                    foreach (array_slice($data['differences'], 0, $maxShow) as $diff) $this->warn('  '.$diff);
                }
                return collect($result)->every(fn ($r) => $r['status'] === 'PASS') ? self::SUCCESS : self::FAILURE;
            }
            if ((string) $this->option('confirm-source-sha256') !== $source['workbook_sha256']) {
                throw new RuntimeException('Import requires --confirm-source-sha256=exact printed fingerprint.');
            }
            $operator = trim((string) ($this->option('operator') ?? ''));
            if ($operator === '') throw new RuntimeException('Import requires --operator=YOUR_IDENTIFICATION.');
            if (app()->environment('production') && ! $this->option('ack-production')) {
                throw new RuntimeException('Production import requires --ack-production after confirmed database backup.');
            }
            $result = $service->importMany($builds, $source, $resolutions['sha256'], $operator, $policy);
            foreach ($result as $code => $message) $this->info("IMPORT {$code}: {$message}");
            $this->warn('No legacy account/journal backfill or posting activation performed. Continue with I09/I10.');
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('ERP V11 I08 STOPPED: '.$e->getMessage());
            return self::FAILURE;
        }
    }
}
