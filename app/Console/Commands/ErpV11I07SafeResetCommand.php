<?php

namespace App\Console\Commands;

use App\Services\ErpV11\I07SafeResetService;
use Illuminate\Console\Command;
use Throwable;

final class ErpV11I07SafeResetCommand extends Command
{
    protected $signature = 'erp-v11:i07-reset
        {--scope=all : all|purchasing|stock-request|outlet-shopping}
        {--scan=estimate : estimate|exact; read-only preview}
        {--prepare : Create signed plan, requires verified backup, exact counts and zero blockers}
        {--backup-file= : Absolute path to restored/tested SQL backup (.sql/.sql.gz/.zip)}
        {--backup-sha256= : Actual file SHA256 from Get-FileHash or sha256sum}
        {--apply : Execute a previously prepared signed plan}
        {--plan= : Signed plan ID V11I07-...}
        {--confirm= : Exact confirmation phrase for destructive apply}
        {--ack-maintenance : Maintenance window confirmed}
        {--ack-writers-stopped : API/POS/scheduler/queue writers and autopost are OFF}
        {--ack-restore-tested : Backup has been RESTORED and checked on isolated DB}
        {--ack-production : Extra acknowledgment when APP_ENV=production}
        {--verify : Verify zero targets and protected row counts after apply}';

    protected $description = 'ERP V11 I07 safe full-period transactional reset; dry-run by default, strict financial/FK gates.';

    public function handle(I07SafeResetService $service): int
    {
        try {
            $scope = strtolower(trim((string) $this->option('scope')));
            $id = trim((string) $this->option('plan'));
            if ($this->option('verify')) {
                if ($id === '') throw new \RuntimeException('--verify memerlukan --plan=ID.');
                $result = $service->verify($id);
                $this->table(['Item','Value'], [
                    ['Plan', $result['plan_id']], ['Remaining target tables', count($result['remaining'])],
                    ['Protected counts identical', $result['protected_counts_unchanged'] ? 'YES' : 'NO'],
                    ['Total deleted', $result['deleted']], ['Result', $result['success'] ? 'PASS' : 'FAIL']]);
                foreach ($result['remaining'] as $table=>$count) $this->warn('[NONZERO] '.$table.' '.$count);
                return $result['success'] ? self::SUCCESS : self::FAILURE;
            }
            if ($this->option('apply')) {
                if ($this->option('prepare')) throw new \RuntimeException('Tidak bisa --prepare dan --apply bersamaan.');
                $run = $service->apply($id, (string) $this->option('confirm'), [
                    'maintenance'=>(bool) $this->option('ack-maintenance'),
                    'writers_stopped'=>(bool) $this->option('ack-writers-stopped'),
                    'restore_tested'=>(bool) $this->option('ack-restore-tested'),
                    'production'=>(bool) $this->option('ack-production'),
                ]);
                $this->info('Reset commit berhasil. Deleted: '.$run['total_deleted']);
                $this->warn('Jalankan --verify --plan='.$id.' untuk final proof.');
                return self::SUCCESS;
            }
            $prepare = (bool) $this->option('prepare');
            if ($prepare) {
                $report = $service->prepare($scope, trim((string) $this->option('backup-file')),
                    trim((string) $this->option('backup-sha256')));
            } else {
                $scan = strtolower((string) $this->option('scan'));
                if (!in_array($scan, ['estimate','exact'], true)) throw new \RuntimeException('--scan harus estimate atau exact.');
                $report = $service->inspect($scope, $scan === 'exact');
            }
            $this->table(['Property', 'Value'], [
                ['Mode', $prepare ? 'PREPARE READ-ONLY' : 'PREVIEW READ-ONLY'],
                ['Database', $report['database']], ['Environment', $report['environment']],
                ['Scope', $scope], ['Target tables found', count($report['targets'])],
                ['Missing baseline tables', count($report['missing'])],
                ['Rows', number_format($report['total']).($report['exact'] ? ' (exact)' : ' (estimate)')],
                ['FK delete order', count($report['order'])],
                ['Blockers', count($report['blockers'])], ['Result', $report['status']],
                ['Signed plan', $report['plan_id'] ?? '(none)'],
            ]);
            $this->table(['Table', 'Rows'], array_map(static fn($t,$n) => [$t,number_format($n)],
                array_keys($report['counts']), array_values($report['counts'])));
            foreach (array_slice($report['blockers'],0,40) as $problem) $this->warn('[BLOCK] '.$problem);
            if (count($report['blockers']) > 40) $this->warn('... additional blockers not shown');
            foreach (array_slice($report['warnings'],0,5) as $warning) $this->line('[INFO] '.$warning);
            $this->warn('Tidak ada perubahan database. Backup + signed plan + maintenance ack wajib untuk apply.');
            return $report['blockers'] ? self::INVALID : self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('I07 BLOCKED/FAILED: '.$e->getMessage());
            $this->warn('Tidak pernah gunakan reset CLI lama untuk melewati guard ini.');
            return self::FAILURE;
        }
    }
}
