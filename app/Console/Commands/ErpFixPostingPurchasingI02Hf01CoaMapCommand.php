<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpFixPostingPurchasing\I02Hf01CoaMappingCliService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Add-only CLI: R02 mapping through existing Spatie/Matrix/audit writer. */
final class ErpFixPostingPurchasingI02Hf01CoaMapCommand extends Command
{
    protected $signature = 'erp:fix-purchasing-i02-hf01-coa-map
        {--preview : READ_ONLY; always the default when --apply is omitted}
        {--apply : Persist only an already previewed, matching plan}
        {--preset=NONE : NONE or CORE_REVIEW (two candidate roles x BKJB/MDMF)}
        {--map=* : Repeatable PT|PROCESS|CATEGORY|ROLE|COA_CODE; e.g. BKJB|REIMBURSE|ALL|RB_AP|2010201}
        {--plan-id= : Exact plan_id from the preview output}
        {--actor-nisj= : Active user NISJ with finance.coa.update AND Access Matrix can_edit}
        {--ack-core-classification : Finance has approved CORE_REVIEW classifications}
        {--ack-asset-review : Finance has approved inventory/fixed-asset classification per category}
        {--ack-production : Explicit permission for production mapping writes}
        {--confirm= : Exact text APPLY I02 HF01 COA MAPPING}
        {--json : Output structured JSON}';

    protected $description = 'I02-HF01: preview and safely apply BKJB/MDMF Purchasing/Reimburse CoA PT mappings; never post GL.';

    public function handle(I02Hf01CoaMappingCliService $service): int
    {
        try {
            $apply = (bool) $this->option('apply');
            if ($apply && (bool) $this->option('preview')) {
                throw new \InvalidArgumentException('Pilih --preview ATAU --apply, bukan keduanya.');
            }
            $preset = strtoupper(trim((string) $this->option('preset')));
            $lines = $this->option('map');
            if (!is_array($lines)) $lines = [];
            if (!in_array($preset, ['NONE', 'CORE_REVIEW'], true)) {
                throw new \InvalidArgumentException('--preset hanya NONE atau CORE_REVIEW.');
            }
            if ($preset !== 'NONE' && $lines !== []) {
                throw new \InvalidArgumentException('Gunakan --preset atau --map, jangan digabung.');
            }
            if ($preset === 'CORE_REVIEW') $lines = $service->coreReview();
            if ($apply) {
                if ($preset === 'CORE_REVIEW' && !(bool) $this->option('ack-core-classification')) {
                    throw new \InvalidArgumentException('CORE_REVIEW memerlukan --ack-core-classification setelah review Finance.');
                }
                if (app()->environment('production') && !(bool) $this->option('ack-production')) {
                    throw new \InvalidArgumentException('Production memerlukan --ack-production.');
                }
                if ((string) $this->option('confirm') !== 'APPLY I02 HF01 COA MAPPING') {
                    throw new \InvalidArgumentException('Konfirmasi wajib persis: --confirm="APPLY I02 HF01 COA MAPPING".');
                }
                $result = $service->apply($lines, (string) $this->option('plan-id'),
                    (string) $this->option('actor-nisj'), (bool) $this->option('ack-asset-review'));
            } else {
                $result = $service->preview($lines, (bool) $this->option('ack-asset-review'));
            }
            $result['environment'] = app()->environment();
            $this->outputResult($result);
            return ($result['status'] ?? '') === 'NEEDS_REVIEW' ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $error) {
            $message = $error instanceof ValidationException
                ? implode(' | ', array_merge(...array_values($error->errors())))
                : ($error instanceof \InvalidArgumentException
                    || $error instanceof \RuntimeException
                    || $error instanceof AuthorizationException
                    ? $error->getMessage() : 'SAFE_STOP: '.class_basename($error));
            $this->outputResult([
                'contract' => I02Hf01CoaMappingCliService::CONTRACT,
                'mode' => (bool) $this->option('apply') ? 'APPLY' : 'READ_ONLY',
                'status' => 'SAFE_STOP', 'message' => $message,
                'database_writes' => 0, 'gp_drafts_created' => 0, 'gl_posted' => 0,
            ]);
            return self::FAILURE;
        }
    }

    private function outputResult(array $result): void
    {
        if ((bool) $this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            return;
        }
        $this->line(($result['contract'] ?? 'I02-HF01').' / '.($result['status'] ?? 'UNKNOWN'));
        if (isset($result['plan_id'])) $this->line('Plan ID: '.$result['plan_id']);
        if (isset($result['mapping_count'])) $this->line('Mapping entries: '.$result['mapping_count']);
        if (isset($result['mapping_rows_saved'])) $this->line('Saved: '.$result['mapping_rows_saved']);
        if (isset($result['message'])) $this->error($result['message']);
        foreach ($result['blockers'] ?? [] as $issue) $this->warn($issue);
        $this->line('Gunakan --json untuk rincian per akun.');
    }
}
