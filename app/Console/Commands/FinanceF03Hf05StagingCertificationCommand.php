<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF03Hf02CallbackFkCompatibilityService;
use App\Services\Finance\FinanceF03Hf05StagingIntegrationService;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/** No INSERT / UPDATE / DELETE. Staging requires an independently cloned DB. */
final class FinanceF03Hf05StagingCertificationCommand extends Command
{
    protected $signature = 'finance:f03-hf05-certify
        {--company=BKJB : BKJB / MDMF / APB}
        {--posting= : Existing live DRAFT GP for safe preflight}
        {--staging : Require isolated staging DB; perform posted/reversed sample certification}
        {--expected-db= : Exact staging DB name (must end _staging/_stage/_test/_testing/_uat)}
        {--posted= : POSTED PT journal GP ULID in staging}
        {--reversed= : DRAFT GP with previously reversed PT journal in staging}
        {--module=* : Repeat I11:GP_ULID through I18:GP_ULID from POSTED staging sources}
        {--outlet= : Outlet ULID for I12 and I17 sample}
        {--i11-link= : Posted I11 reconciliation link ULID for actual PT I12/I17 read tests}
        {--json : Print JSON only}';

    protected $description = 'READ-ONLY F03-HF05 staging integration test; never arms GP writer or production callbacks.';

    public function handle(
        FinanceF03Hf05StagingIntegrationService $integration,
        FinanceF03Hf02CallbackFkCompatibilityService $inventory
    ): int {
        try {
            $company = strtoupper(trim((string) $this->option('company')));
            if (!in_array($company, ['BKJB','MDMF','APB'], true)) {
                throw new InvalidArgumentException('PT harus BKJB/MDMF/APB.');
            }
            $draft = trim((string) $this->option('posting'));
            $staging = (bool) $this->option('staging');
            $sampleIds = [trim((string) $this->option('posted')),
                trim((string) $this->option('reversed')),
                trim((string) $this->option('i11-link')), trim((string) $this->option('outlet'))];
            if (!$staging && (array_filter($sampleIds) || $this->option('module') !== []
                || trim((string) $this->option('expected-db')) !== '')) {
                throw new InvalidArgumentException('Sample POSTED/REVERSED hanya boleh di mode --staging.');
            }
            $proof = $staging ? $integration->assertStagingDatabase(trim((string) $this->option('expected-db'))) : null;
            $inv = $inventory->inspect($company, $draft !== '' ? $draft : null);
            $findings = $inv['findings'] ?? [];
            $callbackGate = $draft !== '' ? $integration->lockedCallbackProof($company, $draft) : null;
            $draftSample = $draft !== '' ? $integration->inspectPosting($company, $draft, 'DRAFT') : null;
            if ($draftSample) $findings = array_merge($findings, $draftSample['findings']);

            $posted = null; $reversed = null; $moduleSamples = []; $reader = null;
            $missing = [];
            if ($staging) {
                foreach (['posted','reversed','outlet','i11-link'] as $option) {
                    if (trim((string) $this->option($option)) === '') $missing[] = $option;
                }
                if ($sampleIds[0] !== '') {
                    $posted = $integration->inspectPosting($company, $sampleIds[0], 'POSTED');
                    $findings = array_merge($findings, $posted['findings']);
                }
                if ($sampleIds[1] !== '') {
                    $reversed = $integration->inspectPosting($company, $sampleIds[1], 'REVERSED');
                    $findings = array_merge($findings, $reversed['findings']);
                }
                $provided = [];
                foreach ((array) $this->option('module') as $sample) {
                    if (!preg_match('/^(I1[1-8]):([0-9A-HJKMNP-TV-Z]{26})$/iD', trim((string) $sample), $match)) {
                        throw new InvalidArgumentException('Format --module wajib I11:ULID sampai I18:ULID.');
                    }
                    $module = strtoupper($match[1]);
                    if (isset($provided[$module])) throw new InvalidArgumentException('Sample modul duplikat: '.$module);
                    $provided[$module] = $match[2];
                    $row = $integration->inspectPosting($company, $match[2], 'POSTED');
                    $moduleSamples[$module] = [
                        'gp_id' => $match[2], 'source_module_detected' => $row['source_module'],
                        'findings' => $row['findings'],
                    ];
                    if ($row['source_module'] !== $module) $findings[] = 'MODULE_GP_SOURCE_MISMATCH_'.$module;
                    $findings = array_merge($findings, $row['findings']);
                }
                foreach ($integration::allModules() as $module) {
                    if (!isset($provided[$module])) $missing[] = 'module:'.$module;
                }
                if ($sampleIds[2] !== '' && $sampleIds[3] !== '') {
                    $reader = $integration->readerProof($company, $sampleIds[3], $sampleIds[2]);
                    $findings = array_merge($findings, $reader['findings']);
                }
            }
            $findings = array_values(array_unique($findings));
            $status = $findings !== [] ? 'STAGING_INTEGRATION_REVIEW_REQUIRED_CUTOVER_LOCKED'
                : ($staging ? ($missing === [] ? 'STAGING_READ_ONLY_CERTIFICATION_PASS_CUTOVER_LOCKED'
                    : 'STAGING_FIXTURES_REQUIRED_CUTOVER_LOCKED')
                    : 'STAGING_PREFLIGHT_PASS_FIXTURES_PENDING_CUTOVER_LOCKED');
            $result = [
                'contract' => 'ERP-FIX-FINANCE-F03-HF05',
                'mode' => $staging ? 'STAGING_READ_ONLY_CERTIFICATION' : 'LIVE_READ_ONLY_PREFLIGHT',
                'status' => $status,
                'company_code' => $company,
                'staging_database_proof' => $proof,
                'callback_negative_gate_test' => $callbackGate,
                'callback_source_count' => count($inv['callback_coverage'] ?? []),
                'draft_gp_sample' => $draftSample,
                'posted_gp_sample' => $posted,
                'reversed_gp_sample' => $reversed,
                'module_samples' => $moduleSamples,
                'i12_i17_reader_proof' => $reader,
                'required_staging_samples_missing' => $missing,
                'findings' => $findings,
                'remaining_go_live_blockers' => [
                    'PT_CALLBACK_PRODUCTION_DISPATCH_AND_BUSINESS_LIFECYCLE_NOT_WIRED',
                    'I12_I17_PRODUCTION_READERS_NOT_SWITCHED',
                    'ACTIVE_GL_AND_SINGLE_WRITER_STILL_LEGACY',
                    'HTTP_SPATIE_NEGATIVE_TESTS_AND_PERIOD_ENFORCEMENT_NOT_CERTIFIED',
                    'HISTORICAL_OPENING_BALANCE_TRIAL_BALANCE_NOT_SIGNED',
                    'CONTROLLER_DBA_SIGNOFF_NOT_RECEIVED',
                ],
                'active_gp_writer' => 'LEGACY_UNCHANGED',
                'active_gl_consumer' => 'LEGACY_UNCHANGED',
                'production_callback_dispatch_enabled' => false,
                'database_writes' => 0,
                'gl_posted' => false,
                'next' => $staging
                    ? 'Review complete fixture evidence; separate production cutover approval still required.'
                    : 'Clone DB to *_staging with APP_ENV=staging and provide real PT POSTED/REVERSED module fixtures; never fabricate production journal rows.',
            ];
            $exit = $findings === [] && $missing === [] ? self::SUCCESS : ($staging ? self::FAILURE : self::SUCCESS);
        } catch (Throwable $error) {
            $result = [
                'contract' => 'ERP-FIX-FINANCE-F03-HF05',
                'mode' => (bool) $this->option('staging') ? 'STAGING_READ_ONLY_CERTIFICATION' : 'LIVE_READ_ONLY_PREFLIGHT',
                'status' => 'SAFE_STOP_CERTIFICATION_FAILED',
                'findings' => [substr($error->getMessage(), 0, 240)],
                'database_writes' => 0,
                'gl_posted' => false,
                'production_callback_dispatch_enabled' => false,
            ];
            $exit = self::FAILURE;
        }
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info($result['status']);
            foreach ($result['findings'] as $finding) $this->warn((string) $finding);
            $this->warn('READ ONLY: tidak ada jurnal POST/reversal; cutover PT tetap LOCKED.');
        }
        return $exit;
    }
}
