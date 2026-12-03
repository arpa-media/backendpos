<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserAccessAssignment;
use App\Services\UserManagementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Read-only assessment of Sanctum auth guard, Matrix and Spatie web state. */
final class ErpFixV1I09MatrixReadinessCommand extends Command
{
    protected $signature = 'erp-fix:i09-matrix-readiness {--login= : Exact username or NISJ} {--strict : Fail on any guard or Matrix mismatch}';
    protected $description = 'Read-only I09 Access Matrix / Spatie web guard diagnostic';

    public function handle(UserManagementService $management): int
    {
        try {
            $identifier = trim((string) $this->option('login'));
            if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $identifier)) {
                throw new \RuntimeException('Provide --login=<exact-username-or-NISJ>.');
            }
            $user = User::query()->where(function ($query) use ($identifier) {
                $query->where('username', $identifier)->orWhere('nisj', $identifier);
            })->limit(2)->get();
            if ($user->count() !== 1) throw new \RuntimeException('Expected one exact user.');
            $subject = $user->first();
            $assignments = UserAccessAssignment::query()->with(['role', 'level'])
                ->where('user_id', $subject->getKey())->limit(2)->get();
            $assignment = $assignments->count() === 1 ? $assignments->first() : null;

            $teams = (bool) config('permission.teams', false);
            $webConfigured = array_key_exists('web', (array) config('auth.guards', []));
            $role = strtoupper((string) ($assignment?->role?->code ?? ''));
            $level = strtoupper((string) ($assignment?->level?->code ?? ''));
            $active = (bool) $subject->is_active
                && (bool) ($assignment?->role?->is_active ?? false)
                && (bool) ($assignment?->level?->is_active ?? false);
            $desired = $assignment ? $management->matrixPermissionNamesForUser($subject) : [];
            $required = ['user_management.view', 'user_management.edit'];
            $matrixReady = $active && ! array_diff($required, $desired);

            $permissionTable = (string) config('permission.table_names.permissions', 'permissions');
            if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $permissionTable)
                || ! Schema::hasTable($permissionTable)) {
                throw new \RuntimeException('Configured Spatie permissions table missing/unsafe.');
            }
            $catalog = DB::table($permissionTable)->where('guard_name', 'web')
                ->whereIn('name', $required)->pluck('name')->map('strval')->all();
            $missingCatalog = array_values(array_diff($required, $catalog));
            $ready = ! $teams && $webConfigured && $matrixReady && $missingCatalog === [];
            $this->line(json_encode([
                'contract' => 'ERP-FIX-V1-I09',
                'mode' => 'READ_ONLY',
                'status' => $ready ? 'READY_FOR_MATRIX_MANAGEMENT' : 'REVIEW_REQUIRED',
                'auth_default_guard' => (string) config('auth.defaults.guard'),
                'spatie_canonical_permission_guard' => 'web',
                'spatie_teams' => $teams,
                'web_guard_configured' => $webConfigured,
                'account_sha256' => hash('sha256', (string) $subject->getKey()),
                'assignment_count' => $assignments->count(),
                'access_role' => $role,
                'access_level' => $level,
                'active_assignment' => $active,
                'matrix_um_view_edit' => $matrixReady,
                'missing_web_permission_catalog' => $missingCatalog,
                'database_writes' => 0,
                'note' => 'Matrix rights decide User Management; login identity never grants rights.',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            return (! $ready && $this->option('strict')) ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('I09 READ-ONLY SAFE STOP: '.$error->getMessage());
            return self::FAILURE;
        }
    }
}
