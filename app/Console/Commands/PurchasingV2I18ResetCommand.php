<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PurchasingV2\I18ResetExecutor;
use App\Services\PurchasingV2\I18ResetInventory;
use App\Support\PurchasingV2\I18ResetRules;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

/** Manual-only tool: never registered as HTTP route or scheduler task. */
final class PurchasingV2I18ResetCommand extends Command
{
    protected $signature = 'purchasing:v2-i18-reset
        {--scope=all : all atau purchasing,fnb_purchasing,stock_request,warehouse_movement,finance_posting}
        {--full : Seluruh transaksi pada scope (clone-only untuk execute)}
        {--month= : YYYY-MM (preview only)}
        {--from= : Tanggal mulai YYYY-MM-DD (preview only)}
        {--to= : Tanggal akhir YYYY-MM-DD inklusif (preview only)}
        {--scan=estimate : estimate atau exact; exact COUNT dapat mahal}
        {--dry-run : Preview read-only; default ketika tanpa --prepare/--execute}
        {--prepare : Simpan signed plan pada DB clone/test setelah backup SHA dan preflight lengkap}
        {--backup-file= : Path file backup SQL/ZIP yang sudah diuji restore}
        {--backup-sha256= : SHA256 yang diperoleh dari backup asli}
        {--execute : Jalankan signed plan hanya pada clone/test yang terisolasi}
        {--resume= : Resume plan I18-... yang paused/failed}
        {--plan= : ID signed plan untuk --execute/--verify}
        {--status= : Tampilkan checkpoint run}
        {--verify= : Hitung sisa data setelah eksekusi (read-only)}
        {--confirm= : Harus tepat RESET PURCHASING V2 TRANSACTIONS}
        {--ack-restore-tested : Backup telah diuji restore}
        {--ack-writers-stopped : Semua API/POS/cron/writer berhenti pada clone}
        {--ack-autopost-stopped : Scheduler, queue worker dan auto posting berhenti pada clone}
        {--chunk=500 : Jumlah baris per batch, 50..1000}
        {--max-chunks=0 : Jeda setelah N batch untuk uji resume; 0 tanpa batas}
        {--output= : Nama JSON laporan preview, hanya basename di storage/app/erp-reset/i18}
        {--no-save : Jangan simpan JSON preview}';

    protected $description = 'I18: audit transaksi multi-domain dan guarded clone-only reset. Tidak bisa menghapus production.';

    public function handle(I18ResetInventory $inventory, I18ResetExecutor $executor): int
    {
        try {
            $statusId = trim((string)$this->option('status'));
            if ($statusId !== '') { $this->showState($executor->status($statusId)); return self::SUCCESS; }
            $verifyId = trim((string)$this->option('verify'));
            if ($verifyId !== '') {
                $result = $executor->verify($verifyId);
                $this->info('Verifikasi '.($result['zero'] ? 'ZERO' : 'NOT ZERO').' pada '.$result['checked_tables'].' tabel.');
                foreach (array_slice($result['remaining'], 0, 30, true) as $table => $n) $this->warn($table.' = '.$n);
                return $result['zero'] ? self::SUCCESS : self::INVALID;
            }
            $resume = trim((string)$this->option('resume'));
            $execute = (bool)$this->option('execute') || $resume !== '';
            if ($execute) {
                if ($this->option('prepare') || $this->option('dry-run')) throw new \InvalidArgumentException('Jangan gabungkan execute dan preview/prepare.');
                $planId = $resume !== '' ? $resume : trim((string)$this->option('plan'));
                $result = $executor->execute($planId, (string)$this->option('confirm'), [
                    'restore_tested'=>(bool)$this->option('ack-restore-tested'),
                    'writers_stopped'=>(bool)$this->option('ack-writers-stopped'),
                    'autopost_stopped'=>(bool)$this->option('ack-autopost-stopped'),
                ], (int)$this->option('chunk'), (int)$this->option('max-chunks'), $resume !== '');
                $this->showState($result);
                $this->warn('Jangan aktifkan scheduler/writer sebelum zero proof, file evidence, dan reconciliations diperiksa.');
                return $result['phase'] === 'complete_verified_zero' ? self::SUCCESS : self::INVALID;
            }
            $scopes = I18ResetRules::scopes((string)$this->option('scope'));
            $period = I18ResetRules::period((bool)$this->option('full'), trim((string)$this->option('month')),
                trim((string)$this->option('from')), trim((string)$this->option('to')));
            if ((bool)$this->option('prepare')) {
                if ($this->option('dry-run')) throw new \InvalidArgumentException('Pilih salah satu --prepare atau --dry-run.');
                $plan = $executor->prepare(['scopes'=>$scopes, 'period'=>$period,
                    'backup_file'=>$this->option('backup-file'), 'backup_sha256'=>$this->option('backup-sha256')]);
                $this->table(['Field','Value'], [
                    ['Plan ID',$plan['plan_id']],['Tables',$plan['selected_tables']],
                    ['Rows exact',$plan['estimated_total_rows']],['Scope',implode(',',$plan['scope'])],
                    ['Backup verified',$plan['backup']['sha256']],['Signed plan',$plan['plan_file']],
                ]);
                $this->warn('PREPARED ONLY. Tidak ada baris yang dihapus.');
                return self::SUCCESS;
            }
            $report = $inventory->inspect($scopes, $period, (string)$this->option('scan'));
            $this->info('I18 RESET PREVIEW READ-ONLY');
            $this->table(['Parameter','Nilai'], [
                ['DB / Env',$report['database'].' / '.$report['environment']],
                ['Scope',implode(', ', $scopes)],
                ['Periode',$period['mode'].' '.($period['from'] ?? 'ALL').' - '.($period['to'] ?? 'ALL')],
                ['Tabel live / terpilih',$report['live_tables'].' / '.count($report['selected_tables'])],
                ['Metode hitung',$report['scan'].' (estimate bukan COUNT periode)'],
                ['Delete order / Detach',count($report['delete_order']).' / '.count($report['detaches'])],
                ['Blockers / Warnings',count($report['blockers']).' / '.count($report['warnings'])],
                ['Schema fingerprint',substr($report['schema_sha256'],0,20)],
                ['Can delete now?','NO (preview always read-only)'],
            ]);
            $data = [];
            foreach ($report['domain_counts'] as $domain => $row) {
                if (in_array($domain, $scopes, true)) $data[] = [$domain, $row['tables'], $row['estimated_rows']];
            }
            $this->table(['Domain','Jumlah tabel','Estimated rows (seluruh waktu)'], $data);
            foreach (array_slice($report['blockers'], 0, 20) as $b) $this->warn('[BLOCK] '.$b);
            if (count($report['blockers']) > 20) $this->warn('Blocker lain ada dalam laporan JSON.');
            foreach (array_slice($report['warnings'],0,10) as $warning) $this->line('[WARN] '.$warning);
            $this->warn('PREVIEW ONLY: tidak ada DELETE, UPDATE, TRUNCATE, SET FOREIGN_KEY_CHECKS, jurnal, maupun file yang dihapus.');
            if ($this->option('scan') === 'estimate') $this->warn('TABLE_ROWS InnoDB adalah estimasi, tidak mewakili tanggal/bulan.');
            if (!$this->option('no-save')) $this->saveReport($report, (string)$this->option('output'));
            return $report['blockers'] ? self::INVALID : self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('I18 ditolak/gagal aman: '.$e->getMessage());
            $this->warn('Jika eksekusi sempat berjalan: hentikan writer, baca --status/--verify, lanjutkan --resume atau restore backup clone.');
            return self::FAILURE;
        }
    }

    private function saveReport(array $report, string $name): void
    {
        $name = trim($name);
        if ($name === '') $name = 'preview_'.date('Ymd_His').'_'.substr($report['schema_sha256'],0,12).'.json';
        if (!preg_match('/^[A-Za-z0-9_-]+\.json$/D', $name)) throw new \InvalidArgumentException('Output hanya nama JSON tanpa path.');
        $dir = storage_path('app/erp-reset/i18');
        File::ensureDirectoryExists($dir);
        $file = $dir.DIRECTORY_SEPARATOR.$name;
        if (File::exists($file)) throw new \RuntimeException('Output report sudah ada, tidak ditimpa: '.$file);
        File::put($file, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->line('Report JSON: '.$file);
    }

    private function showState(array $state): void
    {
        $this->table(['Field','Value'], [
            ['Plan ID',$state['plan_id'] ?? '-'],['Phase',$state['phase'] ?? '-'],
            ['Progress table',$state['table_index'] ?? '-'],['Deleted rows',$state['deleted_rows'] ?? '-'],
            ['Detached links',$state['detached_rows'] ?? '-'],['Updated at',$state['updated_at'] ?? '-'],
            ['Last error',$state['last_error'] ?? '-'],
        ]);
    }
}
