<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PurchasingV2\ErpV8I03Hf04ExecutivePermissionMatrix;
use Illuminate\Console\Command;

/** Read-only check for one actor. No login/sync, no grants, no Matrix writes. */
final class ErpV8I08MatrixCheckCommand extends Command
{
    protected $signature = 'erp-v8:dana-i08-matrix-check {--user= : ULID account to inspect}';
    protected $description = 'Read-only ERP V8 I08 compare Matrix-derived Executive grants with direct Spatie permissions';

    public function handle(): int
    {
        $userId = trim((string) $this->option('user'));
        if ($userId === '') { $this->error('--user=ULID wajib diisi.'); return self::FAILURE; }
        $user = User::query()->with(['accessAssignment.role', 'accessAssignment.level'])->find($userId);
        if (!$user) { $this->error('User tidak ditemukan.'); return self::FAILURE; }
        $report = app(ErpV8I03Hf04ExecutivePermissionMatrix::class)->inspect($user->accessAssignment);
        $prefix = 'purchasing_v2.approval.chamber.';
        $desired = array_values(array_unique($report['desired'] ?? []));
        sort($desired);
        $direct = $user->permissions()->where('name', 'like', $prefix.'%')->pluck('name')->all();
        $direct = array_values(array_unique($direct));
        sort($direct);
        $missing = array_values(array_diff($desired, $direct));
        $extra = array_values(array_diff($direct, $desired));
        $status = (string) ($report['status'] ?? 'UNKNOWN');
        $this->line(json_encode([
            'command' => 'ERP-V8-I08', 'mode' => 'READ_ONLY', 'user' => $userId,
            'identity' => $report['identity'] ?? [], 'matrix_status' => $status,
            'matrix_checks' => $report['checks'] ?? [], 'matrix_expected' => $desired,
            'spatie_direct' => $direct, 'missing' => $missing, 'extra' => $extra,
            'synced' => $status === 'OK' ? (!$missing && !$extra) : null,
            'note' => $status === 'OK' ? 'Validasi approval per dokumen tetap melalui V7 Gate, PT, task dan SoD.' : 'Non Executive / invalid identity: inspection does not infer Admin override grants.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->info('READ-ONLY: tidak ada permission, session, approval, task atau database row yang diubah oleh command ini.');
        return self::SUCCESS;
    }
}
