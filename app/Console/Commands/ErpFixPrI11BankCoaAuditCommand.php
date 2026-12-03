<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PurchasingV2\FundRequestV2I11BankCoaCatalogService;
use Illuminate\Console\Command;
use Throwable;

/** Read-only classification/mapping probe; no GL, ledger, or Treasury mutations. */
final class ErpFixPrI11BankCoaAuditCommand extends Command
{
    protected $signature = 'erp-fix-pr:i11-bank-coa-audit {--company=BKJB : BKJB atau MDMF}';
    protected $description = 'Audit read-only daftar BANK COA dan mapping Treasury untuk PT BKJB/MDMF.';

    public function handle(FundRequestV2I11BankCoaCatalogService $catalog): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        if (!in_array($company, ['BKJB', 'MDMF'], true)) {
            $this->error('Gunakan --company=BKJB atau --company=MDMF. Tidak ada DB write.');
            return self::FAILURE;
        }
        try {
            $result = $catalog->forCompany($company);
            // Intentionally omit ULIDs and any bank account numbers from CLI output.
            $items = array_map(static fn (array $a): array => [
                'code' => $a['code'], 'name' => $a['name'],
                'mapping' => $a['treasury_mapping'],
                'linked_treasury_count' => $a['linked_treasury_count'],
            ], $result['items']);
            $this->line(json_encode([
                'contract' => 'ERP-FIX-PR-I11', 'mode' => 'READ_ONLY',
                'status' => $result['status'], 'company_code' => $company,
                'coa_source' => $result['source'],
                'active_bank_coa_count' => $result['active_bank_coa_count'],
                'linked_bank_coa_count' => $result['linked_bank_coa_count'],
                'inactive_or_header_bank_count' => $result['inactive_or_header_bank_count'],
                'items' => $items, 'database_writes' => 0,
                'next_step' => 'Untuk COA yang belum linked, minta Finance admin verifikasi bridge COA PT dan Treasury BANK PT. Tidak membuat mapping secara otomatis.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            return $result['status'] === 'READY' ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $error) {
            $this->error('SAFE_STOP READ_ONLY: '.$error->getMessage());
            return self::FAILURE;
        }
    }
}
