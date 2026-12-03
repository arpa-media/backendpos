<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Read-only audit: BANK Treasury mappings into active, postable COA by PT. */
final class ErpPdFixV1I19BankCoaAuditCommand extends Command
{
    protected $signature = 'erp-pd:i19-bank-coa-audit {--company= : BKJB, MDMF or APB}';
    protected $description = 'Audit pilihan rekening bank Finance Reviewer dari Treasury dan COA, tanpa writes.';

    public function handle(): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        if (!in_array($company, ['BKJB', 'MDMF', 'APB'], true)) {
            $this->error('Gunakan --company=BKJB|MDMF|APB. READ-ONLY.');
            return self::FAILURE;
        }
        try {
            if (!Schema::hasTable('finance_treasury_accounts') || !Schema::hasTable('finance_chart_of_accounts')) {
                throw new \RuntimeException('Master Finance Treasury/COA belum tersedia.');
            }
            $rows = DB::table('finance_treasury_accounts as ta')
                ->leftJoin('finance_chart_of_accounts as coa', 'coa.id', '=', 'ta.finance_coa_id')
                ->where('ta.company_code', $company)
                ->where('ta.account_type', 'BANK')
                ->orderBy('ta.code')->limit(500)
                ->get(['ta.id', 'ta.code', 'ta.name', 'ta.bank_name', 'ta.is_active',
                    'coa.code as coa_code', 'coa.name as coa_name', 'coa.is_active as coa_active',
                    'coa.is_postable as coa_postable', 'coa.is_header as coa_header']);
            $banks = ['BCA' => 0, 'BRI' => 0, 'MANDIRI' => 0];
            $options = [];
            foreach ($rows as $row) {
                $valid = (bool) $row->is_active && (bool) $row->coa_active
                    && (bool) $row->coa_postable && !(bool) $row->coa_header;
                $label = strtoupper((string) $row->bank_name.' '.(string) $row->name.' '.(string) $row->coa_name);
                $bank = null;
                foreach (array_keys($banks) as $needle) {
                    if (preg_match('/\b'.preg_quote($needle, '/').'\b/u', $label)) {
                        $bank = $needle;
                        if ($valid) $banks[$needle]++;
                        break;
                    }
                }
                $options[] = [
                    'treasury_sha256' => substr(hash('sha256', (string) $row->id), 0, 20),
                    'code' => (string) $row->code,
                    'bank' => $bank ?: trim((string) $row->bank_name),
                    'coa_code' => (string) ($row->coa_code ?? ''),
                    'available_for_review' => $valid,
                    'reason' => $valid ? 'READY' : 'INACTIVE_OR_COA_UNMAPPED',
                ];
            }
            $this->line(json_encode([
                'contract' => 'ERP-PD-FIX-V1-I19', 'mode' => 'READ_ONLY',
                'company_code' => $company,
                'treasury_bank_rows' => count($options),
                'available_count' => count(array_filter($options, fn ($x) => $x['available_for_review'])),
                'available_named_banks' => $banks,
                'items' => $options,
                'next_step' => 'Jika BCA/BRI/MANDIRI count=0, cocokkan COA bank aktif dengan BANK Treasury PT pada master Finance; tidak boleh membuat mapping otomatis melalui approval.',
                'database_writes' => 0,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('SAFE STOP: '.$e->getMessage());
            return self::FAILURE;
        }
    }
}
