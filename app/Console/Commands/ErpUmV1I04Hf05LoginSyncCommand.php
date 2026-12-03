<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ErpUmV1I04Hf05LoginPermissionBridge;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/** Only --rollback-db removes direct rows; inspection and --arm are not grant operations. */
final class ErpUmV1I04Hf05LoginSyncCommand extends Command
{
    protected $signature = 'erp-um:i04-hf05-login-sync
        {--arm : Record the existing direct-permission baseline and opt in to scoped login repair}
        {--verify : Verify exact HR/UM target permissions after login}
        {--rollback-db : Restore the target direct grants to the pre-arm baseline, then disarm}';
    protected $description = 'Guarded, targeted USER MANAGEMENT login-sync recovery; never changes Fund Request permissions';

    public function handle(ErpUmV1I04Hf05LoginPermissionBridge $bridge): int
    {
        try {
            if (intval((bool)$this->option('arm')) + intval((bool)$this->option('verify'))
                + intval((bool)$this->option('rollback-db')) > 1) {
                throw new \RuntimeException('Choose only one of --arm, --verify, --rollback-db.');
            }
            $user = User::query()->where('username', '10012501000')->firstOrFail();
            $report = $bridge->inspect($user);
            $arm = $bridge->loadArm();
            $this->line('== ERP-UM I04-HF05 targeted login-sync diagnostic ==');
            $this->line('User: '.(string)$user->username.' / '.(string)$user->getKey());
            $this->line('Eligible: '.($report['eligible'] ? 'YES' : 'NO').' | reason='.$report['reason']);
            $this->line('Required: '.implode(', ', $report['required']));
            $this->line('Direct: '.implode(', ', $report['direct']));
            $this->line('Effective: '.implode(', ', $report['effective']));
            $this->line('Armed: '.($arm ? 'YES' : 'NO'));
            $this->line('Other grants/roles SHA256: '.$report['other_grants_hash']);

            if ($this->option('rollback-db')) {
                if (!$arm || ($arm['version'] ?? '') !== 'ERP-UM-V1-I04-HF05'
                    || ($arm['user_id'] ?? '') !== (string)$user->getKey()) {
                    $this->warn('Nothing owned by HF05 to roll back.');
                    return self::SUCCESS;
                }
                if (!$report['eligible'] || $arm['scope_hash'] !== $report['scope_hash']) {
                    throw new \RuntimeException('Access Matrix/role/route changed. Refusing automatic rollback.');
                }
                $baseline = $arm['baseline_direct_ids'] ?? [];
                $safeIds = array_values($report['permissions']);
                if (!is_array($baseline) || array_diff($baseline, $safeIds)) {
                    throw new \RuntimeException('Invalid baseline journal; refusing rollback.');
                }
                $owned = array_values(array_map('strval', $arm['owned_permission_ids'] ?? []));
                if (array_diff($owned, $safeIds) || array_intersect($owned, $baseline)) {
                    throw new \RuntimeException('Ownership journal invalid; refusing rollback.');
                }
                $toRemove = $owned;
                $deleted = DB::transaction(function () use ($user, $toRemove): int {
                    $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
                    if (!$toRemove) return 0;
                    return (int) DB::table((string)config('permission.table_names.model_has_permissions', 'model_has_permissions'))
                        ->where('model_type', $locked->getMorphClass())
                        ->where('model_id', (string)$locked->getKey())
                        ->whereIn('permission_id', $toRemove)->delete();
                }, 3);
                $bridge->disarm();
                app(PermissionRegistrar::class)->forgetCachedPermissions();
                $this->info('ROLLBACK-DB PASS: removed '.$deleted.' HF05-only direct pivots; preserved all pre-arm grants.');
                $this->warn('Now run node ERP-UM-V1-I04-HF05/ROLLBACK.mjs --apply from project root.');
                return self::SUCCESS;
            }
            if (!$report['eligible']) {
                throw new \RuntimeException('Unsafe identity/matrix/route. No changes.');
            }
            if ($this->option('arm')) {
                if ($arm) throw new \RuntimeException('Already armed; refusing overwrite of baseline.');
                $baseline = [];
                foreach ($report['direct'] as $name) $baseline[] = $report['permissions'][$name];
                $bridge->writeArm([
                    'version' => 'ERP-UM-V1-I04-HF05', 'user_id' => (string)$user->getKey(),
                    'username' => (string)$user->username, 'scope_hash' => $report['scope_hash'],
                    'other_grants_hash' => $report['other_grants_hash'],
                    'baseline_direct_ids' => $baseline, 'owned_permission_ids' => [],
                    'required' => $report['required'],
                    'created_at' => now()->toIso8601String(),
                ]);
                $this->info('ARM PASS: no database writes; target bridge active on subsequent login sync.');
                return self::SUCCESS;
            }
            if ($this->option('verify')) {
                if (!$arm || ($arm['scope_hash'] ?? '') !== $report['scope_hash']) {
                    throw new \RuntimeException('Not armed / scope changed.');
                }
                $missing = array_diff($report['required'], $report['effective']);
                if ($missing) throw new \RuntimeException('VERIFY FAIL: '.implode(', ', $missing).' missing.');
                if (($arm['other_grants_hash'] ?? '') !== $report['other_grants_hash']) {
                    $this->warn('WARNING: non-target grants/roles changed after --arm; investigate other sync flows.');
                }
                $this->info('VERIFY PASS: required HR/UM permissions effective after login; check HTTP requests in browser.');
                return self::SUCCESS;
            }
            $this->info('READ ONLY. To activate guarded synchronization use --arm, then log out and in.');
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('ERP-UM I04-HF05: '.$e->getMessage());
            return self::FAILURE;
        }
    }
}
