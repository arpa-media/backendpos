<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\User;
use App\Models\UserAccessAssignment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;

/**
 * ERP V8 I03 HF05 — post-sync integrity guard.
 *
 * This is not an authorization shortcut. It runs ONLY after the existing
 * UserManagementService::syncUserPermissions() flow and can restore ONLY the
 * canonical direct Spatie approvals independently proven by the current,
 * effective V7 Access Matrix. Document/PT/task/SoD checks stay with V7 Gate.
 */
final class ErpV8I03Hf05ExecutiveSyncGuard
{
    public function inspect(User $user, ?UserAccessAssignment $assignment): array
    {
        $matrix = app(ErpV8I03Hf04ExecutivePermissionMatrix::class)->inspect($assignment);
        $report = [
            'matrix_status' => (string) ($matrix['status'] ?? 'UNKNOWN'),
            'identity' => $matrix['identity'] ?? [],
            'matrix_checks' => $matrix['checks'] ?? [],
            'desired' => [],
            'current_direct' => [],
            'missing' => [],
            'active' => false,
        ];

        // Fail closed when Matrix, identity, guard, team mode or assignment is invalid.
        if (($matrix['status'] ?? '') !== 'OK'
            || strtoupper((string) ($matrix['identity']['role'] ?? '')) !== 'EXECUTIVE'
            || !($matrix['identity']['active'] ?? false)
            || !$assignment || (string) $assignment->user_id !== (string) $user->getKey()
            || (bool) config('permission.teams', false)
            || (string) config('auth.defaults.guard', 'web') !== 'web') {
            return $report;
        }

        $desired = array_values(array_unique(array_map('strval', $matrix['desired'] ?? [])));
        // Only canonical V7 chamber permission names may be reconciled.
        $catalog = \App\Support\PurchasingV2\FundRequestV2V7I02MatrixCatalog::chamberEntitlements();
        $allowed = [];
        foreach ($catalog as $entry) {
            $allowed[] = (string) $entry['approval_view'];
            $allowed[] = (string) $entry['approval_process'];
        }
        if (array_diff($desired, $allowed) !== []) {
            $report['matrix_status'] = 'NON_CANONICAL_PERMISSION';
            return $report;
        }

        $pivot = (string) config('permission.table_names.model_has_permissions', 'model_has_permissions');
        $modelType = $user->getMorphClass();
        $direct = DB::table($pivot)
            ->join('permissions', 'permissions.id', '=', $pivot . '.permission_id')
            ->where($pivot . '.model_id', (string) $user->getKey())
            ->where($pivot . '.model_type', $modelType)
            ->where('permissions.guard_name', 'web')
            ->whereIn('permissions.name', $allowed)
            ->pluck('permissions.name')->map(static fn ($v) => (string) $v)->all();

        $report['active'] = true;
        $report['desired'] = $desired;
        $report['current_direct'] = array_values(array_unique($direct));
        $report['missing'] = array_values(array_diff($desired, $direct));
        return $report;
    }

    /**
     * Reconcile ONLY missing direct Matrix-derived approval grants.  No new
     * roles, no general menu grants, no task mutation or document decisions.
     */
    public function reconcile(User $user, ?UserAccessAssignment $assignment): array
    {
        $before = $this->inspect($user, $assignment);
        $out = [
            'status' => $before['active'] ? 'ALREADY_SYNCED' : 'NOT_ELIGIBLE',
            'expected' => count($before['desired']),
            'missing_before' => count($before['missing']),
            'inserted' => 0,
            'missing_after' => count($before['missing']),
            'matrix_status' => $before['matrix_status'],
        ];
        if (!$before['active'] || $before['missing'] === []) return $out;

        $names = $before['missing'];
        $ids = DB::table('permissions')->where('guard_name', 'web')
            ->whereIn('name', $names)->pluck('id', 'name')->all();
        if (count($ids) !== count($names)) {
            $out['status'] = 'PERMISSION_CATALOG_INCOMPLETE';
            return $out;
        }

        $pivot = (string) config('permission.table_names.model_has_permissions', 'model_has_permissions');
        $modelType = $user->getMorphClass();
        $userId = (string) $user->getKey();
        $rows = [];
        foreach ($names as $name) {
            $rows[] = ['permission_id' => $ids[$name], 'model_type' => $modelType, 'model_id' => $userId];
        }
        // DB unique constraint keeps repeated /auth/me or parallel sync idempotent.
        $inserted = (int) DB::table($pivot)->insertOrIgnore($rows);
        $user->unsetRelation('permissions');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $after = $this->inspect($user, $assignment);
        $out['inserted'] = $inserted;
        $out['missing_after'] = count($after['missing']);
        $out['status'] = $out['missing_after'] === 0 ? 'REPAIRED' : 'POST_SYNC_STILL_MISSING';

        // Only identifiers and counts, never document content or auth tokens.
        Log::warning('ERP-V8-I03-HF05 executive post-sync repair', [
            'user_id' => $userId,
            'source' => app()->runningInConsole() ? 'CLI' : 'HTTP',
            'expected' => $out['expected'],
            'missing_before' => $out['missing_before'],
            'inserted' => $out['inserted'],
            'missing_after' => $out['missing_after'],
            'php_file' => __FILE__,
        ]);
        return $out;
    }
}
