<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Read-only, per-GP status for the existing F15-A PT writer.
 * This is NOT a second writer and never grants permissions or switches GL.
 */
final class FinanceF15AHf09LocalPostingPreflightService
{
    public function __construct(private readonly FinanceF15ALocalGpWriterService $writer) {}

    public function inspect(string $id, string $action, ?string $reversalDate): array
    {
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $id)
            || !in_array($action, ['post', 'reverse'], true)) {
            throw new InvalidArgumentException('ID GP atau aksi preview tidak valid.');
        }
        $lane = $this->writer->laneStatus();
        if (!$lane['enabled']) {
            return $this->blocked($action, 'Lane lokal F15-A belum aktif; cek APP_ENV=local, MySQL loopback pos_jaya dan FINANCE_F15A_LOCAL_ENABLED.');
        }
        $gp = DB::table('finance_general_postings')->where('id', $id)
            ->whereIn('company_code', ['BKJB', 'MDMF'])->first(['id', 'company_code', 'status', 'source_code', 'metadata']);
        if (!$gp) throw new InvalidArgumentException('Posting BKJB/MDMF tidak ditemukan. APB hanya di Housemade.');

        $meta = json_decode((string) $gp->metadata, true);
        $identity = is_array($meta) ? (string) ($meta['source_identity'] ?? '') : '';
        $isI20 = preg_match('/^ERP_RA_I20[B-D]:/D', $identity) === 1;
        if ($isI20 && !($lane['i20_dummy_enabled'] ?? false)) {
            return $this->blocked($action,
                'GP Purchasing I20B/C/D memerlukan instalasi HF07-HF01 dan FINANCE_F15A_HF07_HF01_I20_DUMMY_ENABLED=true pada database dummy lokal.',
                $gp);
        }
        if ($action === 'reverse' && (!$reversalDate
            || !preg_match('/^\d{4}-(0[1-9]|1[0-2])-([0-2]\d|3[01])$/D', $reversalDate))) {
            return $this->blocked($action, 'Tanggal reversal YYYY-MM-DD wajib untuk periode yang OPEN.', $gp);
        }
        try {
            $preflight = $this->writer->preflight($id, $action, $reversalDate);
            return [
                'contract' => 'ERP-FIX-FINANCE-F15-A-HF09', 'mode' => 'LOCAL_READ_ONLY_GP_PREFLIGHT',
                'status' => $preflight['status'], 'action' => $action,
                'general_posting_id' => $id, 'company_code' => (string) $gp->company_code,
                'source_code' => (string) $gp->source_code,
                'blockers' => $preflight['blockers'] ?? [], 'database_writes' => 0,
                'gl_posted' => false, 'test_only' => true, 'production_writer_armed' => false,
            ];
        } catch (InvalidArgumentException|LogicException $error) {
            return $this->blocked($action, $error->getMessage(), $gp);
        }
    }

    private function blocked(string $action, string $message, ?object $gp = null): array
    {
        return [
            'contract' => 'ERP-FIX-FINANCE-F15-A-HF09', 'mode' => 'LOCAL_READ_ONLY_GP_PREFLIGHT',
            'status' => 'BLOCKED', 'action' => $action,
            'general_posting_id' => $gp?->id, 'company_code' => $gp?->company_code,
            'source_code' => $gp?->source_code, 'blockers' => [$message],
            'database_writes' => 0, 'gl_posted' => false, 'test_only' => true,
            'production_writer_armed' => false,
        ];
    }
}
