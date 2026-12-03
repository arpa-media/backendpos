<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpFixPostingPurchasing\I02Hf02GlDependencyAuditService;
use Illuminate\Console\Command;
use Throwable;

/** No options to mutate any table: source, SQL and output are strictly READ_ONLY. */
final class ErpFixPostingPurchasingI02Hf02GlAuditCommand extends Command
{
    protected $signature = 'erp:fix-purchasing-i02-hf02-gl-audit
        {--company=ALL : ALL, BKJB, or MDMF}
        {--json : Full source-to-GL dependency report}';

    protected $description = 'I02-HF02 READ_ONLY: discover legacy GL FK, posting, journal, report and V11 dependencies.';

    public function handle(I02Hf02GlDependencyAuditService $service): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        try {
            if (!in_array($company, ['ALL', 'BKJB', 'MDMF'], true)) {
                throw new \InvalidArgumentException('--company harus ALL, BKJB, atau MDMF.');
            }
            $result = $service->inspect($company);
            $this->renderResult($result);
            return $result['status'] === 'SAFE_STOP_SCHEMA' ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $error) {
            $this->renderResult([
                'contract' => I02Hf02GlDependencyAuditService::CONTRACT,
                'mode' => 'READ_ONLY', 'database_writes' => 0,
                'status' => 'SAFE_STOP',
                'message' => 'Audit gagal: '.class_basename($error)
                    .'. Periksa schema dan koneksi database. Tidak ada SQL write.',
            ]);
            return self::FAILURE;
        }
    }

    private function renderResult(array $result): void
    {
        if ((bool) $this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            return;
        }
        $this->info(($result['contract'] ?? 'I02-HF02').' / '.($result['status'] ?? 'UNKNOWN'));
        $this->line('READ_ONLY — database writes: 0');
        $this->line('Legacy FK: '.($result['runtime_schema']['legacy_coa_fk_count'] ?? '?'));
        $this->line('V11 FK: '.($result['runtime_schema']['v11_coa_fk_count'] ?? '?'));
        $this->line('Purchasing/Reimburse mapping risks: '.($result['purchasing_reimburse_mapping_risk_count'] ?? '?'));
        $this->line('Gunakan --json untuk keseluruhan hasil audit.');
    }
}
