<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpFixPostingPurchasing\I04UatHf04bPendingCutoverService as Cutover;
use Illuminate\Console\Command;
use Throwable;

final class ErpFixPurchasingI04UatHf04bCutoverCommand extends Command
{
    protected $signature = 'erp:fix-purchasing-i04-uat-hf04b-cutover
        {--company= : Hanya BKJB}
        {--request= : ULID pengajuan Rp5.000 yang diaudit HF04A}
        {--execute : Ubah SATU pengajuan setelah preview dan konfirmasi}
        {--plan-id= : SHA256 hasil preview terbaru (64 hex)}
        {--actor-nisj= : NISJ Finance Reviewer yang memilih rekening semula}
        {--ack-production : Akui tindakan pada database production}
        {--confirm= : Frasa konfirmasi persis dari preview}
        {--json : Output JSON}';

    protected $description = 'HF04B: Konversi terkontrol satu surplus pending Rp5.000, menyimpan histori dan tidak menulis GL.';

    public function handle(Cutover $cutover): int
    {
        $company = strtoupper(trim((string) $this->option('company')));
        $request = strtoupper(trim((string) $this->option('request')));
        $execute = (bool) $this->option('execute');
        try {
            if (!$execute) {
                $out = $cutover->preview($company, $request);
            } elseif (!(bool) $this->option('ack-production')
                || (string) $this->option('confirm') !== Cutover::CONFIRM
                || !preg_match('/^[0-9a-f]{64}$/D', (string) $this->option('plan-id'))
                || !preg_match('/^[A-Za-z0-9_-]{4,32}$/D', (string) $this->option('actor-nisj'))) {
                $out = [
                    'contract' => Cutover::CONTRACT, 'mode' => 'EXECUTE_SAFE_STOP',
                    'status' => 'SAFE_STOP_CONFIRMATION_REQUIRED', 'database_writes' => 0,
                    'gl_writes' => 0, 'gp_drafts_created' => 0,
                    'message' => 'Gunakan --plan-id asli dari preview, --actor-nisj Reviewer awal, --ack-production, dan --confirm persis.',
                ];
            } else {
                $out = $cutover->execute($company, $request,
                    (string) $this->option('plan-id'), (string) $this->option('actor-nisj'));
            }
        } catch (Throwable $e) {
            $out = [
                'contract' => Cutover::CONTRACT, 'mode' => $execute ? 'EXECUTE_SAFE_STOP' : 'READ_ONLY',
                'status' => 'SAFE_STOP_RUNTIME_CHECK', 'database_writes' => 0,
                'gl_writes' => 0, 'gp_drafts_created' => 0,
                'message' => 'Pemeriksaan gagal. Tidak ada commit sebagian; jangan ubah data melalui SQL manual.',
                'exception_class' => get_class($e),
            ];
        }
        $this->line(json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return in_array((string) ($out['status'] ?? ''), ['READY_TO_CONVERT', 'CONVERTED_VERIFIED'], true)
            ? self::SUCCESS : self::FAILURE;
    }
}
