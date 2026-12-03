<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpPdFixV1\I24PostingAuditService;
use Illuminate\Console\Command;
use Throwable;

/** No --apply option by design: this command cannot stage or post a journal. */
final class ErpPdFixV1I24PostingAuditCommand extends Command
{
    protected $signature = 'erp-pd:i24-posting-audit
        {--company= : Wajib BKJB, MDMF, APB (satu PT per audit)}
        {--request= : Opsional request ULID untuk audit mendalam satu PRv2}
        {--limit=80 : Batas 1 sampai 200 PRv2 terbaru, bukan scan seluruh DB}
        {--strict : Exit 2 saat ditemukan gap, drift, atau audit tidak lengkap}
        {--json : Format JSON (output selalu JSON)}';

    protected $description = 'Read-only lineage PRv2 PO / transfer / realization / Reimburse hingga Finance I14, General Posting dan GL.';

    public function handle(I24PostingAuditService $audit): int
    {
        try {
            $company = strtoupper(trim((string) $this->option('company')));
            $request = trim((string) $this->option('request'));
            $limitInput = (string) $this->option('limit');
            if (!preg_match('/^\d{1,3}$/D', $limitInput)) throw new \InvalidArgumentException('limit wajib angka 1-200.');
            $result = $audit->run($company, $request !== '' ? $request : null, (int) $limitInput);
        } catch (Throwable $error) {
            // Never leak SQL parameters or bank data into operator output.
            $result = ['contract' => 'ERP-PD-FIX-V1-I24', 'mode' => 'READ_ONLY', 'status' => 'SAFE_STOP',
                'error_type' => get_class($error), 'next_step' => 'Periksa opsi CLI dan schema/version, jangan memposting jurnal.',
                'database_writes' => 0];
        }
        $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->line($json === false ? '{"contract":"ERP-PD-FIX-V1-I24","status":"JSON_ERROR","database_writes":0}' : $json);
        $status = (string) ($result['status'] ?? 'SAFE_STOP');
        if ($status === 'SAFE_STOP' || $status === 'BLOCKED_SCHEMA') return 2;
        if ((bool) $this->option('strict') && $status !== 'NO_DRIFT_IN_SAMPLED_ROWS') return 2;
        return 0;
    }
}
