<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PurchasingV2\I19ReadinessService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

/** Manual-only final release gate; never writes to operational tables. */
final class PurchasingV2I19ReadinessCommand extends Command
{
    protected $signature = 'purchasing:v2-i19-readiness
        {--sample : Audit sample V2 terbaru, maks 500 transaksi, READ ONLY}
        {--max=100 : Maksimum request yang diperiksa saat --sample (1..500)}
        {--strict : Exit non-zero jika ada blocker; warning manual UAT tetap harus diselesaikan}
        {--report= : Simpan laporan tanpa PII ke storage/app/purchasing-v2/i19/<nama>.json}';

    protected $description = 'I19: audit release Purchasing V2 read-only (schema, indexes, permissions, invariant transaksi, GL guard).';

    public function handle(I19ReadinessService $audit): int
    {
        try {
            $limit = filter_var((string)$this->option('max'), FILTER_VALIDATE_INT,
                ['options'=>['min_range'=>1,'max_range'=>500]]);
            if ($limit === false) throw new \InvalidArgumentException('--max harus integer 1..500.');
            $report=$audit->inspect((bool)$this->option('sample'), (int)$limit);
            $this->info('I19 READ-ONLY RELEASE GATE: '.$report['gate']);
            $this->table(['Bidang','Hasil'], [
                ['Environment', $report['environment']],
                ['Database (SHA fingerprint)', $report['database_fingerprint']],
                ['Sample checked', $report['sample_checked']],
                ['Blockers', $report['blocker_count']],
                ['Warnings', $report['warning_count']],
                ['Mutations performed', '0 (READ ONLY)'],
            ]);
            foreach (array_slice($report['blockers'],0,30) as $issue) $this->error('[BLOCK] '.$issue['code'].' : '.$issue['detail']);
            if ($report['blocker_count']>30) $this->warn('Ada blocker lain dalam laporan JSON jika --report digunakan.');
            foreach (array_slice($report['warnings'],0,15) as $issue) $this->warn('[WARN] '.$issue['code'].' : '.$issue['detail']);
            $this->warn('READ_ONLY_PASS bukan GO-LIVE. Akun nyata, PowerShell Windows, Vite, MySQL UAT, transfer dan GL perlu sign-off manual.');
            $name=trim((string)$this->option('report'));
            if ($name!=='') {
                if (!preg_match('/^[A-Za-z0-9_-]{1,90}\.json$/D',$name)) {
                    throw new \InvalidArgumentException('--report harus nama .json tanpa path.');
                }
                $path=storage_path('app/purchasing-v2/i19/'.$name);
                if (File::exists($path)) throw new \RuntimeException('Laporan sudah ada; tidak ditimpa.');
                File::ensureDirectoryExists(dirname($path),0700);
                File::put($path,json_encode($report, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
                $this->line('Laporan: '.$path);
            }
            return $report['blocker_count'] > 0 && (bool)$this->option('strict') ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Readiness audit gagal aman: '.$e->getMessage());
            return self::FAILURE;
        }
    }
}
