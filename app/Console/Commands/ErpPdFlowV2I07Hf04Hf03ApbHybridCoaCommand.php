<?php

namespace App\Console\Commands;

use App\Services\ErpV11\ErpPdFlowV2I07Hf04Hf03ApbHybridCoaService;
use App\Services\ErpV11\I08CompanyCoaService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/** Explicit hybrid APB adapter; does not alter the canonical ERP V11 I08 CLI. */
final class ErpPdFlowV2I07Hf04Hf03ApbHybridCoaCommand extends Command
{
    protected $signature = 'erp-pd:v2-i07-apb-hybrid-coa
        {--company=APB : Intentionally APB-only; BKJB/MDMF use existing V11 I08 CLI}
        {--verify : Read-only compare against imported APB master}
        {--import : Execute separately approved APB master import}
        {--json : Return a concise machine-readable audit}
        {--confirm-source-sha256= : Exact immutable workbook fingerprint required to import}
        {--confirm-resolution-sha256= : Exact hybrid resolution payload fingerprint required to import}
        {--operator= : Human operator ID required to import}
        {--ack-finance-naming-review : Confirm Finance approved all parent, QRIS, bank and inventory labels}
        {--ack-settlement-dual-path : Confirm 1040202 vs 10403 GoPay mapping examined, no double-posting}
        {--ack-production : Confirm production backup and staging validation before import}';

    protected $description = 'APB hybrid CoA naming, source-locked preview / verify / separately approved import.';

    public function handle(
        I08CompanyCoaService $base,
        ErpPdFlowV2I07Hf04Hf03ApbHybridCoaService $hybrid
    ): int {
        $mode = $this->option('import') ? 'IMPORT' : ($this->option('verify') ? 'VERIFY' : 'PREVIEW');
        $result = [
            'contract' => ErpPdFlowV2I07Hf04Hf03ApbHybridCoaService::CONTRACT,
            'company_code' => 'APB',
            'mode' => $mode,
            'workbook_sha256' => ErpPdFlowV2I07Hf04Hf03ApbHybridCoaService::WORKBOOK_SHA256,
            'resolution_sha256' => ErpPdFlowV2I07Hf04Hf03ApbHybridCoaService::RESOLUTION_SHA256,
            'database_writes' => 0,
            'gp_drafts_created' => 0,
            'gl_writes' => 0,
        ];
        try {
            if ($this->option('verify') && $this->option('import')) {
                throw new RuntimeException('--verify and --import cannot run together.');
            }
            if (strtoupper(trim((string) $this->option('company'))) !== 'APB') {
                throw new RuntimeException('Hybrid CoA applies only to APB; run legacy erp-v11:i08-coa for BKJB/MDMF.');
            }
            $prepared = $hybrid->prepare($base);
            $build = $prepared['build'];
            $result += [
                'accounts' => count($build['rows']),
                'original_duplicate_groups' => $build['duplicate_count'],
                'blockers' => count($build['errors']),
                'original_name_differences' => $prepared['original_name_differences'],
                'hybrid_overrides' => $prepared['hybrid_name_overrides'],
                'remaining_hierarchy_choices' => $prepared['remaining_hierarchy_choices'],
                'review_gates' => $prepared['review_gates'],
            ];
            if ($build['errors'] !== []) {
                $result['status'] = 'BLOCKED_BUILD';
                $result['findings'] = array_slice($build['errors'], 0, 12);
                return $this->emitHybridAudit($result, self::FAILURE);
            }

            if ($mode === 'VERIFY') {
                $verified = $base->verify([$build], $prepared['source']);
                $result['verification'] = $verified['APB'];
                $result['status'] = $verified['APB']['status'] === 'PASS' ? 'VERIFY_PASS' : 'VERIFY_FAIL';
                return $this->emitHybridAudit($result, $result['status'] === 'VERIFY_PASS' ? self::SUCCESS : self::FAILURE);
            }
            if ($mode === 'IMPORT') {
                if ((string) $this->option('confirm-source-sha256') !== $result['workbook_sha256']
                    || (string) $this->option('confirm-resolution-sha256') !== $result['resolution_sha256']) {
                    throw new RuntimeException('Import requires both exact source and hybrid-resolution SHA256 confirmations.');
                }
                if (! $this->option('ack-finance-naming-review') || ! $this->option('ack-settlement-dual-path')) {
                    throw new RuntimeException('APB hybrid import requires Finance naming and GoPay dual-path review acknowledgements.');
                }
                $operator = trim((string) $this->option('operator'));
                if ($operator === '') {
                    throw new RuntimeException('Import requires an accountable --operator.');
                }
                if (app()->environment('production') && ! $this->option('ack-production')) {
                    throw new RuntimeException('Production import requires --ack-production after verified backup.');
                }
                // Canonical I08 transaction controls handle active PT, migration,
                // idempotence, partial/foreign CoA refusal and audit batch writing.
                $import = $base->importMany([$build], $prepared['source'],
                    $prepared['resolution_sha256'], $operator, 'HYBRID_HIERARCHY_MIRROR_5');
                $result['import_result'] = $import['APB'] ?? null;
                $result['status'] = str_starts_with((string) $result['import_result'], 'IMPORTED')
                    ? 'IMPORTED_APB_MASTER_ONLY' : 'SKIPPED_ALREADY_IMPORTED_IDENTICAL';
                $result['database_writes'] = $result['status'] === 'IMPORTED_APB_MASTER_ONLY'
                    ? 'MASTER_AND_AUDIT_BATCH_ONLY' : 0;
                return $this->emitHybridAudit($result, self::SUCCESS);
            }
            $result['status'] = 'PREVIEW_READY_FINANCE_APPROVAL_REQUIRED';
            $result['note'] = 'No DB writes. Existing ERP V11 importer, source and GL unchanged. Review QRIS/parent, dual GoPay paths, bank/inventory labels before import.';
            return $this->emitHybridAudit($result, self::SUCCESS);
        } catch (Throwable $e) {
            $result['status'] = 'SAFE_STOP';
            $result['error'] = $e->getMessage();
            return $this->emitHybridAudit($result, self::FAILURE);
        }
    }

    private function emitHybridAudit(array $result, int $exit): int
    {
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } else {
            $this->info('APB Hybrid CoA '.$result['mode'].': '.$result['status']);
            $this->line('Source: '.$result['workbook_sha256']);
            $this->line('Resolution: '.$result['resolution_sha256']);
            $this->line('Accounts: '.($result['accounts'] ?? 'not checked').'; blockers: '.($result['blockers'] ?? 'not checked'));
            $this->line('Name policy: hierarchy baseline + 5 mirror selections; Finance review is required.');
            foreach (($result['review_gates'] ?? []) as $gate) {
                $this->warn('[REVIEW] '.$gate);
            }
            if (isset($result['error'])) {
                $this->error($result['error']);
            }
            if (isset($result['verification'])) {
                $this->line('Verify: '.$result['verification']['status'].'; rows: '.$result['verification']['count']);
            }
        }
        return $exit;
    }
}
