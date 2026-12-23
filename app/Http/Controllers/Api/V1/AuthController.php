<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\LoginRequest;
use App\Http\Resources\Api\V1\Auth\MeResource;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\Backoffice\V19PortalPtSnapshotService;
use App\Services\PosDeviceTokenService;
use App\Services\PosProvisionService;
use App\Services\ReportPortalAccessService;
use App\Services\UserManagementService;
use App\Support\Auth\UserAuthContextResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use App\Support\PosAuthRecoveryA01;
use App\Support\ErpFixBugV1I03ProvisionGate as ProvisionGate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(
        private readonly UserAuthContextResolver $resolver,
        private readonly UserManagementService $userManagement,
        private readonly ReportPortalAccessService $reportPortalAccess,
        private readonly PosProvisionService $posProvision,
        private readonly PosDeviceTokenService $deviceTokens,
        private readonly V19PortalPtSnapshotService $ptSnapshot,
    ) {
    }

    public function login(LoginRequest $request)
    {
        $validated = $request->validated();
        $loginAs = strtoupper((string) ($validated['login_as'] ?? 'BACKOFFICE'));

        $identifier = trim((string) ($validated['login'] ?? $validated['username'] ?? $validated['nisj'] ?? ''));
        if ($identifier === '') {
            throw ValidationException::withMessages([
                'login' => ['Username atau NISJ wajib diisi.'],
            ]);
        }

        $user = User::query()
            ->where(function ($query) use ($identifier) {
                $query->where('nisj', $identifier)
                    ->orWhere('username', $identifier)
                    ->orWhere('email', $identifier);
            })
            ->with(['roles', 'permissions', 'employee.assignment.outlet', 'outlet', 'reportOutletAssignments.outlet'])
            ->first();

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'login' => ['Invalid credentials.'],
            ]);
        }

        $ctx = $this->resolver->resolve($user);

        if (!($ctx['is_active'] ?? true)) {
            return ApiResponse::error('User is inactive', 'USER_INACTIVE', 403);
        }

        if (($ctx['classification'] ?? 'unassigned') === 'unassigned') {
            return ApiResponse::error('User has no HR assignment context', 'AUTH_CONTEXT_MISSING', 403);
        }

        $strictHr = (bool) config('pos_sync.auth.require_hr_assignment', false);
        // ERP-V7-I10: reporting-only sessions have their own outlet whitelist.
        if ($strictHr && !in_array(($ctx['auth_source'] ?? 'none'), ['hr', 'report-only'], true)) {
            return ApiResponse::error('Legacy auth fallback is disabled. User must have HR assignment context.', 'HR_ASSIGNMENT_REQUIRED', 403);
        }

        if ($loginAs === 'POS') {
            $outletCode = strtoupper(trim((string) ($validated['outlet_code'] ?? '')));
            if ($outletCode === '') {
                throw ValidationException::withMessages([
                    'outlet_code' => ['Outlet code is required for POS login.'],
                ]);
            }

            if (($ctx['classification'] ?? null) !== 'squad') {
                return ApiResponse::error('Only squad users can login to POS', 'FORBIDDEN', 403);
            }

            $resolvedCode = strtoupper((string) ($ctx['resolved_outlet_code'] ?? ''));
            if ($resolvedCode === '' || $resolvedCode !== $outletCode) {
                throw ValidationException::withMessages([
                    'outlet_code' => ['Outlet code does not match this user assignment.'],
                ]);
            }
        }

        if ($loginAs === 'POS') {
            return $this->loginPosA01($request, $user, $ctx, $validated);
        }

        // ERP-PERMISSION-V1-I03: Backoffice authentication must not rewrite
        // Spatie pivots, Access Matrix rows, or catalogs. Explicit, authorized
        // User Management mutations remain responsible for reconciliation.
        $user = $user->fresh()->loadMissing(['roles', 'permissions', 'employee.assignment.outlet', 'outlet', 'reportOutletAssignments.outlet']);
        $fullSnapshot = $this->userManagement->currentSessionSnapshot($user);
        $snapshot = $fullSnapshot;
        $abilities = $fullSnapshot['permissions'] ?? [];
        // Never elevate an empty permission snapshot to a wildcard token.

        $token = $this->issueToken($request, $user, $loginAs, $validated, $abilities);
        $deviceSync = null;
        $offlineSeed = null;

        return ApiResponse::ok([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'abilities' => $abilities,
            'auth_context' => $ctx,
            'device_sync' => $deviceSync,
            'offline_seed' => $offlineSeed,
            'user' => new MeResource($user),
            'access' => $snapshot['access'] ?? ['portals' => [], 'menus' => []],
            'visible_backoffice_portals' => $snapshot['visible_backoffice_portals'] ?? [],
            'can_edit_user_management' => (bool) ($snapshot['can_edit_user_management'] ?? false),
            'report_access' => $snapshot['report_access'] ?? $this->reportPortalAccess->snapshot($user),
            'permissions' => $snapshot['permissions'] ?? [],
            'portal_pt_snapshot' => $this->ptSnapshot->forUser($user, $snapshot['access'] ?? []),
        ], 'Login success');
    }


    /** A01: prepare the complete session payload before rotating credentials. */
    private function loginPosA01(LoginRequest $request, User $user, array $ctx, array $validated)
    {
        $trace = new PosAuthRecoveryA01($request, 'login');
        $outletCode = (string) ($validated['outlet_code'] ?? '');
        // HF01: authentication is not a global catalog/permission repair operation.
        $user = $trace->stage('reload_user', fn () => $user->fresh()->loadMissing(['roles', 'permissions', 'employee.assignment.outlet', 'outlet', 'reportOutletAssignments.outlet']));
        $ctx = $trace->stage('auth_context', fn () => $this->resolver->resolve($user));
        // Recheck scope before reading current Matrix authority; no grant by login.
        if (!($ctx['is_active'] ?? true) || ($ctx['classification'] ?? null) !== 'squad'
            || strtoupper((string) ($ctx['resolved_outlet_code'] ?? '')) !== strtoupper(trim($outletCode))
            || empty($ctx['resolved_outlet_id'])
            || ((bool) config('pos_sync.auth.require_hr_assignment', false) && !in_array($ctx['auth_source'] ?? 'none', ['hr', 'report-only'], true))) {
            return ApiResponse::error('POS assignment changed during login.', 'POS_ASSIGNMENT_CHANGED', 403);
        }
        // I03: reject explicit Blocked before Matrix snapshot, seed or token issuance.
        $denial = ProvisionGate::denialFor((string) $user->id, (string) $ctx['resolved_outlet_id']);
        if ($denial !== null) {
            return ApiResponse::error(ProvisionGate::message($denial), $denial, 403);
        }
        $snapshot = $trace->stage('pos_authority_readonly', fn () => $this->userManagement->authorizedPosLoginSnapshotA01Hf01($user));
        if ($snapshot === null) {
            return ApiResponse::error('Izin POS belum sesuai Access Matrix dan permission web. Hubungi admin untuk sinkronisasi akses melalui User Management.', 'POS_ACCESS_RECONCILIATION_REQUIRED', 403);
        }
        $abilities = $snapshot['permissions'];
        $offlineSeed = $trace->stage('offline_seed', fn () => $this->posProvision->buildOfflineSeedForUser($user, $outletCode, $snapshot));
        if ($offlineSeed === null) {
            $denial = ProvisionGate::denialFor((string) $user->id, (string) $ctx['resolved_outlet_id']);
            if ($denial !== null) return ApiResponse::error(ProvisionGate::message($denial), $denial, 403);
            return ApiResponse::error('Offline seed user tidak tersedia. Periksa NISJ dan assignment outlet.', 'POS_OFFLINE_SEED_UNAVAILABLE', 422);
        }
        $payload = $trace->stage('response_payload', fn () => [
            'token_type' => 'Bearer',
            'abilities' => $abilities,
            'auth_context' => $ctx,
            'offline_seed' => $offlineSeed,
            'user' => $this->userManagement->buildPosUserPayload($user, $ctx),
            'access' => $snapshot['access'] ?? ['portals' => [], 'menus' => []],
            'visible_backoffice_portals' => $snapshot['visible_backoffice_portals'] ?? [],
            'can_edit_user_management' => (bool) ($snapshot['can_edit_user_management'] ?? false),
            'report_access' => $snapshot['report_access'] ?? $this->reportPortalAccess->snapshot($user),
            'permissions' => $snapshot['permissions'] ?? [],
            'portal_pt_snapshot' => null,
        ]);
        return $trace->stage('token_commit', fn () => DB::transaction(function () use ($request, $user, $ctx, $validated, $abilities, $outletCode, $payload) {
            // Serialize with User Management's provision control update, including absent rows.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $denial = ProvisionGate::denialFor((string) $user->id, (string) $ctx['resolved_outlet_id'], true);
            if ($denial !== null) return ApiResponse::error(ProvisionGate::message($denial), $denial, 403);
            $token = $this->issueToken($request, $user, 'POS', $validated, $abilities);
            $deviceSync = $this->deviceTokens->issueForPosSession($user, $ctx, $request, $outletCode);
            return ApiResponse::ok(array_merge($payload, [
                'token' => $token->plainTextToken,
                'device_sync' => $deviceSync,
            ]), 'Login success');
        }));
    }


    public function posDeviceBind(Request $request)
    {
        $user = $request->user()->loadMissing(['roles', 'permissions', 'employee.assignment.outlet', 'outlet', 'reportOutletAssignments.outlet']);
        $ctx = $this->resolver->resolve($user);

        if (!($ctx['is_active'] ?? true)) {
            return ApiResponse::error('User is inactive', 'USER_INACTIVE', 403);
        }

        if (($ctx['classification'] ?? null) !== 'squad') {
            return ApiResponse::error('Only squad users can bind POS device sync token', 'FORBIDDEN', 403);
        }

        $outletCode = strtoupper(trim((string) ($request->input('outlet_code') ?: ($ctx['resolved_outlet_code'] ?? ''))));
        if ($outletCode === '') {
            return ApiResponse::error('Outlet code is required for POS device bind', 'OUTLET_CODE_REQUIRED', 422);
        }

        $resolvedCode = strtoupper((string) ($ctx['resolved_outlet_code'] ?? ''));
        if ($resolvedCode === '' || $resolvedCode !== $outletCode) {
            return ApiResponse::error('Outlet code does not match this user assignment.', 'OUTLET_CODE_MISMATCH', 422);
        }

        $trace = new PosAuthRecoveryA01($request, 'device_bind');
        return $trace->stage('token_commit', fn () => DB::transaction(function () use ($user, $ctx, $request, $outletCode) {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $denial = ProvisionGate::denialFor((string) $user->id, (string) ($ctx['resolved_outlet_id'] ?? ''), true);
            if ($denial !== null) return ApiResponse::error(ProvisionGate::message($denial), $denial, 403);
            return ApiResponse::ok([
                'device_sync' => $this->deviceTokens->issueForPosSession($user, $ctx, $request, $outletCode),
                'auth_context' => $ctx,
            ], 'POS device sync token bound');
        }));
    }

    public function posDeviceSession(Request $request)
    {
        $user = $request->user()->loadMissing(['roles', 'permissions', 'employee.assignment.outlet', 'outlet', 'reportOutletAssignments.outlet']);
        $ctx = $this->resolver->resolve($user);
        $record = $request->attributes->get('pos_device_sync_record');

        return ApiResponse::ok([
            'ready' => true,
            'auth_mode' => (string) $request->attributes->get('pos_auth_mode', 'sanctum'),
            'auth_context' => $ctx,
            'user' => $this->userManagement->buildPosUserPayload($user, $ctx),
            'device_sync' => $record ? $this->deviceTokens->toPayload($record) : null,
        ], 'POS server session ready');
    }

    public function changePassword(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed', 'different:current_password'],
        ]);

        if (! Hash::check((string) $data['current_password'], (string) $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Password saat ini tidak sesuai.'],
            ]);
        }

        $user->forceFill([
            'password' => (string) $data['password'],
        ])->save();

        $freshUser = $user->fresh()->loadMissing(['roles', 'permissions', 'employee.assignment.outlet', 'outlet', 'reportOutletAssignments.outlet']);

        return ApiResponse::ok([
            'user' => new MeResource($freshUser),
            'permissions' => $this->userManagement->currentSessionSnapshot($freshUser)['permissions'] ?? [],
        ], 'Password berhasil diperbarui');
    }

    public function posProvisionPayload(Request $request)
    {
        try {
            $payload = $this->posProvision->buildForUser($request->user());
            $reason = $payload['reason'] ?? null;
            if (in_array($reason, [ProvisionGate::BLOCKED, ProvisionGate::UNAVAILABLE], true)) {
                return ApiResponse::error(ProvisionGate::message($reason), $reason, 403);
            }

            return ApiResponse::ok($payload, 'OK');
        } catch (\Throwable $exception) {
            Log::error('POS provision payload failed', [
                'user_id' => optional($request->user())->id,
                'message' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            return ApiResponse::ok([
                'ready' => false,
                'reason' => 'PROVISION_PAYLOAD_FAILED',
                'outlet' => null,
                'outlet_id' => null,
                'outlet_code' => null,
                'outlet_name' => null,
                'outlet_timezone' => null,
                'channel' => 'PROVISION',
                'channels' => ['DINE_IN', 'TAKEAWAY', 'DELIVERY'],
                'default_channel' => 'DINE_IN',
                'users' => [],
                'snapshot' => null,
                'snapshots' => [],
                'manifest' => null,
                'manifests' => [],
                'meta' => [
                    'generated_at' => now()->toIso8601String(),
                    'contract' => 'pos-device-provision-package',
                    'version' => 3,
                    'error' => $exception->getMessage(),
                ],
            ], 'Provision payload fallback');
        }
    }

    public function me(Request $request)
    {
        $user = $request->user()->loadMissing(['roles', 'permissions', 'employee.assignment.outlet', 'outlet', 'reportOutletAssignments.outlet']);

        // ERP-PERMISSION-V1-I03: GET /auth/me only hydrates this authenticated
        // user's session. It must never repair catalogs, create assignments,
        // or sync Spatie pivots (for Executive or any other access role).
        $user = $user->fresh()->loadMissing(['roles', 'permissions', 'employee.assignment.outlet', 'outlet', 'reportOutletAssignments.outlet']);

        $tokenName = strtolower((string) optional($user->currentAccessToken())->name);
        $isPosSession = $tokenName === 'pos' || str_starts_with($tokenName, 'pos:');
        $authContext = $this->resolver->resolve($user);
        $snapshot = $isPosSession
            ? $this->userManagement->currentPosSessionSnapshot($user)
            : $this->userManagement->currentSessionSnapshot($user);

        return ApiResponse::ok([
            'user' => $isPosSession
                ? $this->userManagement->buildPosUserPayload($user, $authContext)
                : new MeResource($user),
            'abilities' => $snapshot['permissions'] ?? [],
            'permissions' => $snapshot['permissions'] ?? [],
            'report_access' => $snapshot['report_access'] ?? $this->reportPortalAccess->snapshot($user),
            'access' => $snapshot['access'] ?? ['portals' => [], 'menus' => []],
            'visible_backoffice_portals' => $snapshot['visible_backoffice_portals'] ?? [],
            'can_edit_user_management' => (bool) ($snapshot['can_edit_user_management'] ?? false),
            'portal_pt_snapshot' => $isPosSession
                ? null
                : $this->ptSnapshot->forUser($user, $snapshot['access'] ?? []),
        ], 'OK');
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();

        return ApiResponse::ok(null, 'Logged out');
    }

    private function issueToken(Request $request, User $user, string $loginAs, array $validated, array $abilities)
    {
        $tokenName = $this->buildTokenName($request, $loginAs, $validated);
        $token = $user->createToken($tokenName, $abilities);

        $this->pruneLegacyAndOverflowTokens($user, $loginAs, $token->accessToken->id);

        return $token;
    }

    private function buildTokenName(Request $request, string $loginAs, array $validated): string
    {
        $mode = $loginAs === 'POS' ? 'pos' : 'backoffice';
        $scope = $loginAs === 'POS'
            ? strtoupper(trim((string) ($validated['outlet_code'] ?? '')))
            : 'GLOBAL';

        $clientVariant = strtoupper(trim((string) ($request->header('X-App-Variant') ?: $request->input('app_variant', ''))));
        $clientAgent = trim((string) ($request->header('X-Cap-User-Agent') ?: $request->userAgent() ?: 'unknown-client'));
        $fingerprint = substr(hash('sha256', implode('|', [
            $mode,
            $scope ?: 'GLOBAL',
            Str::lower($clientVariant ?: 'default'),
            Str::lower($clientAgent),
        ])), 0, 12);

        return sprintf(
            '%s:%s:%s:%s',
            $mode,
            $scope ?: 'GLOBAL',
            $fingerprint,
            now()->format('YmdHisv')
        );
    }

    private function pruneLegacyAndOverflowTokens(User $user, string $loginAs, int $currentTokenId): void
    {
        $legacyName = $loginAs === 'POS' ? 'pos' : 'backoffice';
        $prefixedName = $legacyName . ':';
        $maxActiveTokens = 20;
        $staleBefore = now()->subDays(30);

        $query = $user->tokens()
            ->where(function ($builder) use ($legacyName, $prefixedName) {
                $builder->where('name', $legacyName)
                    ->orWhere('name', 'like', $prefixedName . '%');
            });

        $staleIds = (clone $query)
            ->where('id', '<>', $currentTokenId)
            ->whereNotNull('last_used_at')
            ->where('last_used_at', '<', $staleBefore)
            ->pluck('id')
            ->all();

        if (!empty($staleIds)) {
            $user->tokens()->whereIn('id', $staleIds)->delete();
        }

        $keepIds = (clone $query)
            ->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$currentTokenId])
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->limit($maxActiveTokens)
            ->pluck('id')
            ->all();

        if (empty($keepIds)) {
            return;
        }

        $overflowIds = (clone $query)
            ->whereNotIn('id', $keepIds)
            ->pluck('id')
            ->all();

        if (!empty($overflowIds)) {
            $user->tokens()->whereIn('id', $overflowIds)->delete();
        }
    }
}
