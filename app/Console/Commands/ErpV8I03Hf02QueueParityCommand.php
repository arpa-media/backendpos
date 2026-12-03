<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PurchasingV2\ErpV8I03Hf02QueueParityService;
use Illuminate\Console\Command;

/** CLI equivalent of the HTTP parity probe; no data modifications. */
final class ErpV8I03Hf02QueueParityCommand extends Command
{
    protected $signature = 'erp-v8:dana-i03hf02-parity
        {--user= : ULID user Executive}
        {--company=BKJB : PT}
        {--chamber=HUMAN_RESOURCE : Chamber}
        {--mode=PENGAJUAN : PENGAJUAN, REIMBURSE, ALL}';
    protected $description = 'Read-only compare I06 queue in CLI vs authenticated HTTP runtime';

    public function handle(ErpV8I03Hf02QueueParityService $probe): int
    {
        $id = trim((string) $this->option('user'));
        if ($id === '') {
            $this->error('Gunakan --user=ULID_USER.');
            return self::FAILURE;
        }
        $user = User::query()->whereKey($id)->first();
        if (!$user) {
            $this->error('User tidak ditemukan.');
            return self::FAILURE;
        }
        try {
            $report = $probe->report($user,
                $this->option('company'), $this->option('chamber'), $this->option('mode'));
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $this->warn('READ-ONLY: tidak ada permission, task, approval, GL, atau data yang diubah.');
            return self::SUCCESS;
        } catch (\Throwable $error) {
            $this->error('Diagnostik gagal: ' . class_basename($error));
            return self::FAILURE;
        }
    }
}
