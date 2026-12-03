<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2DecisionPolicy;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
// ERP V7 I03: V17 navigation import retired from this PRv2 service.
use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DENY-BY-DEFAULT runtime policy. All identity/membership values are read
 * from the server's DB, not token claims or browser-provided chamber filters.
 * The I02 workflow's constructor stays deny-all unless a later endpoint
 * explicitly injects SpatieMatrixTransitionAuthorizer.
 */
final class FundRequestV2MatrixAccessService
{
    public function __construct(
        private readonly FundRequestV2LauncherPermissionService $launcherPermissions,
        private readonly FundRequestV2V7I03DataScopeService $v7Scope,
        private readonly FundRequestV2V7I05ChamberApprovalGate $v7I05Gate,
        private readonly FundRequestV2I02OperationalOutletCatalog $i02Outlets,
    ) {}

    /**
     * I21: Admin override is an explicit two-factor permission:
     * ADMIN/DEFAULT assignment AND current Matrix+Spatie process grant.
     * Requires document View and separation from requester.
     */
    public function assertCanAdminOverride(FundRequestV2 $request, User $actor): void
    {
        // V7 I05: retired separate Admin Override entrypoint is NOT an
        // alternative to the same locked Executive decision endpoint.
        // Administrator decides through per-chamber Executive approval only.
        throw new AuthorizationException('Admin Override lama dinonaktifkan. Gunakan persetujuan Executive per chamber.');
    }

    /** @var list<string> */
    private const TABLES = [
        'users', 'finance_companies',
        'access_roles', 'access_levels', 'user_access_assignments',
        'access_menus', 'access_portals', 'access_role_menu_permissions',
        'access_role_portal_permissions', 'permissions',
        'pur_v2_request_events',
    ];

    public function authorize(FundRequestV2 $request, string $action, string $actorUserId): void
    {
        $this->assertReady();
        $actor = User::query()->whereKey($actorUserId)->first();
        if (!$actor || (string) $actor->getKey() !== $actorUserId || !$actor->is_active) {
            throw new AuthorizationException('Akun tidak aktif atau tidak ditemukan.');
        }
        $this->assertRequestScopeIntegrity($request);
        // V7 I05: both approval modes use one strict, per-chamber Matrix gate.
        // Do not admit generic Executive, cross-chamber, or Admin-Override grants.
        if (Catalog::actionClass($action) === 'executive') {
            $this->v7I05Gate->assertProcess($actor, $request);
            return;
        }
        // Requester rights follow Access Matrix, ownership and HR-derived PT/outlet scope.
        // Executive approval uses V6 assigned PT + primary role/level; other
        // steps preserve their existing membership/SoD/Spatie checks below.
        if (Catalog::actionClass($action) === 'requester') {
            if ((string) $request->requester_user_id !== (string) $actor->getKey()) {
                throw new AuthorizationException('Pengajuan tidak terotorisasi.');
            }
            $this->assertCanCreate($actor, (string) $request->source_chamber,
                (string) $request->company_code, (string) $request->scope_type,
                $request->outlet_id === null ? null : (string) $request->outlet_id);
            return;
        }
        $context = $this->actorContext($actor, $request);
        $grants = $this->effectiveGrants($actor);
        $reviewerIds = DB::table('pur_v2_request_events')
            ->where('request_id', $request->getKey())
            ->whereIn('action_code', $this->reviewActions())
            ->distinct()->pluck('actor_user_id')->map(fn ($id) => (string) $id)->all();
        try {
            FundRequestV2DecisionPolicy::assertAllowed([
                'requester_user_id' => (string) $request->requester_user_id,
                'company_code' => (string) $request->company_code,
                'source_chamber' => (string) $request->source_chamber,
                'category_code' => (string) $request->category_code,
            ], $context, $action, $grants, $reviewerIds);
        } catch (\DomainException $exception) {
            // Public clients receive no sensitive role or scope details.
            throw new AuthorizationException($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * I04 must call before displaying/enabling an entry's create action.
     * The source chamber, PT and outlet are revalidated against the server.
     */
    public function assertCanCreate(
        User $actor,
        string $sourceChamber,
        string $companyCode,
        string $scopeType = 'COMPANY',
        ?string $outletId = null,
    ): void {
        if (!(bool) $actor->is_active) throw new AuthorizationException('Access denied.');
        $this->launcherPermissions->assertCanCreate($actor, $sourceChamber);
        // I02-HF01: BKJB/MDMF may be selected across assignments, but APB
        // must remain exclusive to Warehouse. Never trust a forged API value.
        if ($sourceChamber !== 'WAREHOUSE' && $companyCode === 'APB') {
            throw new AuthorizationException('PT APB hanya tersedia pada chamber Warehouse.');
        }
        $doc = new FundRequestV2();
        $doc->forceFill([
            'requester_user_id' => (string) $actor->getKey(),
            'source_chamber' => $sourceChamber,
            'filter_chamber' => $sourceChamber === 'HUMAN_RESOURCE' ? 'OPERASIONAL' : $sourceChamber,
            'approval_chamber' => $sourceChamber,
            'company_code' => $companyCode,
            'scope_type' => $scopeType,
            'outlet_id' => $outletId,
            'category_code' => 'PURCHASE',
        ]);
        $this->assertRequestScopeIntegrity($doc);
        // I02: reject non-outlet types, inactive/mis-mapped or cross-PT IDs
        // on every create/re-submit, independently of frontend selections.
        if ($scopeType === 'OUTLET' && !$this->i02Outlets->contains($companyCode, $outletId)) {
            throw new AuthorizationException('Outlet bukan outlet aktif yang terhubung ke PT terotorisasi.');
        }
        $this->assertWithinNavigationScope($actor, $doc);
    }

    /**
     * An Access Matrix view grant alone never reveals another user's documents:
     * requester ownership AND current PT/outlet assignment are both mandatory.
     */
    private function assertWithinNavigationScope(User $actor, FundRequestV2 $request): void
    {
        $this->v7Scope->assertWithin($actor, $request);
    }

    /**
     * Read authorization is always request-local. The batch variant reuses
     * immutable actor/menu/membership lookups only for this one HTTP request;
     * there is no application, Redis or process-level permission cache.
     */
    public function assertCanView(FundRequestV2 $request, User $actor): void
    {
        $memo = [];
        $this->assertCanViewWithMemo($request, $actor, $memo);
    }

    /**
     * Reuse policy lookups while scanning the CURRENT request's bounded page.
     * The caller owns the local memo: no cache can survive another HTTP request.
     * Authorization exceptions are deliberately not exposed to the list UI.
     *
     * @param array<string,mixed> $memo
     */
    public function canReadInBatch(FundRequestV2 $document, User $actor, array &$memo): bool
    {
        try {
            $this->assertCanViewWithMemo($document, $actor, $memo);
            return true;
        } catch (AuthorizationException|\DomainException $exception) {
            return false;
        }
    }

    /**
     * ERP-PD-FIX I05: a Finance Reviewer View grant is independent of Process.
     * Both Matrix and Spatie must allow the exact reviewer menu, AND the actor
     * must be FINANCE/REVIEWER with a valid HR-derived PT/outlet scope.
     * An owner/Executive View fallback must not bypass reviewer Matrix View.
     */
    public function assertCanViewFinanceReviewerDocument(FundRequestV2 $document, User $actor): void
    {
        $memo = [];
        $this->assertFinanceReviewerVisibleWithMemo($document, $actor, $memo);
    }

    /** @param array<string,mixed> $memo */
    public function canReadFinanceReviewerInBatch(FundRequestV2 $document, User $actor, array &$memo): bool
    {
        try {
            $this->assertFinanceReviewerVisibleWithMemo($document, $actor, $memo);
            return true;
        } catch (AuthorizationException|\DomainException $exception) {
            return false;
        }
    }

    /** @param array<string,mixed> $memo */
    private function assertFinanceReviewerVisibleWithMemo(FundRequestV2 $document, User $actor, array &$memo): void
    {
        $this->assertCanViewWithMemo($document, $actor, $memo);
        if (!isset($memo['i05_reviewer_identity'])) {
            $memo['i05_reviewer_identity'] = $this->v7Scope->identity($actor);
            $memo['i05_reviewer_scope'] = $this->v7Scope->scopeForActor($actor);
        }
        $identity = $memo['i05_reviewer_identity'];
        if (!$identity['active'] || $identity['role'] !== 'FINANCE' || $identity['level'] !== 'REVIEWER'
            || !$this->v7Scope->permitsWithScope($identity, $memo['i05_reviewer_scope'], $document)) {
            throw new AuthorizationException('Finance Reviewer di luar role/level atau scope PT terotorisasi.');
        }
        if (!isset($memo['i05_reviewer_grants'])) {
            $memo['i05_reviewer_grants'] = $this->effectiveGrants($actor);
        }
        if (!in_array('purchasing_v2.approval.finance_reviewer.view', $memo['i05_reviewer_grants'], true)) {
            throw new AuthorizationException('View Finance Reviewer belum aktif pada Matrix dan Spatie.');
        }
    }

    /** @param array<string,mixed> $memo */
    private function assertCanViewWithMemo(FundRequestV2 $request, User $actor, array &$memo): void
    {
        if (!$actor->is_active) throw new AuthorizationException('Access denied.');
        $this->assertReadScopeIntegrity($request, $memo);
        $chamber = (string) $request->source_chamber;
        if ((string) $request->requester_user_id === (string) $actor->getKey()) {
            // ERP V11 I02: admin's OWN document in Review Chamber must use
            // the same live Executive per-chamber View gate, not legacy HR
            // assignment. Otherwise retain requester+HR scope unchanged.
            if (app(FundRequestV2V7I01MatrixIdentityResolver::class)->resolve($actor)['active']
                && $this->v7Scope->isAdmin($actor)
                && $this->v7I05Gate->capabilities($actor, $request)['can_view']) return;
            if (!array_key_exists($chamber, $memo['owner_access'] ?? [])) {
                $memo['owner_access'][$chamber] = $this->launcherPermissions->capabilities($actor, $chamber)['can_view'];
            }
            if (!$memo['owner_access'][$chamber]) throw new AuthorizationException('Access denied.');
            if (!isset($memo['v7_hr_scope'])) {
                $memo['v7_hr_scope'] = $this->v7Scope->scopeForActor($actor);
                $memo['v7_identity'] = $this->v7Scope->identity($actor);
            }
            if (!$this->v7Scope->permitsWithScope($memo['v7_identity'], $memo['v7_hr_scope'], $request)) {
                throw new AuthorizationException('PT/outlet di luar penugasan akun.');
            }
            return;
        }
        // Executive/ADMIN read only when this PRv2 source-chamber's I02
        // approval menu has active View in BOTH Matrix and Spatie.
        if ($this->v7I05Gate->capabilities($actor, $request)['can_view']) return;
        if (!isset($memo['ready'])) {
            $this->assertReady();
            $memo['ready'] = true;
        }
        // I04: outlet-aware cache key. Cross-chamber scope may allow one
        // outlet of a PT but MUST NOT authorize another outlet in the same PT.
        $contextKey = (string) $request->company_code . ':' . $chamber . ':'
            . (string) $request->scope_type . ':' . (string) ($request->outlet_id ?? '');
        if (!isset($memo['actor_context'][$contextKey])) {
            $memo['actor_context'][$contextKey] = $this->actorContext($actor, $request);
        }
        $context = $memo['actor_context'][$contextKey];
        if (!isset($memo['effective_grants'])) {
            $memo['effective_grants'] = $this->effectiveGrants($actor);
        }
        $grants = $memo['effective_grants'];
        // Legacy administrator override is no longer a data-scope bypass.
        if (empty($context['company_member'])) {
            throw new AuthorizationException('Access denied.');
        }
        $requestView = Catalog::requestPermission($chamber, 'view');
        $isOwner = (string) $request->requester_user_id === (string) $actor->id
            && !empty($context['origin_chamber_member'])
            && in_array((string) $requestView, $grants, true);
        // Only the strict V7 I05 gate (above) authorizes Executive/Admin.
        // Legacy generic Executive / cross-chamber / Admin Override grants
        // must never reveal another requester's document.
        $isExecutive = false;
        $isCrossExecutive = false;
        $isAdmin = false;
        $isGa = in_array((string) $request->category_code, ['ASSET', 'SERVICE'], true)
            && !empty($context['ga_chamber_member'])
            && in_array('purchasing_v2.approval.ga.view', $grants, true);
        $isReviewer = !empty($context['is_finance_reviewer'])
            && in_array('purchasing_v2.approval.finance_reviewer.view', $grants, true);
        $isApprover = !empty($context['is_finance_approver'])
            && in_array('purchasing_v2.approval.finance_approver.view', $grants, true);
        if (!$isOwner && !$isExecutive && !$isCrossExecutive && !$isAdmin && !$isGa && !$isReviewer && !$isApprover) {
            throw new AuthorizationException('Access denied.');
        }
    }

    /** @param array<string,mixed> $memo */
    private function assertReadScopeIntegrity(FundRequestV2 $request, array &$memo): void
    {
        // Shape checks remain identical to transactional validation.
        $this->assertRequestScopeShape($request);
        $company = (string) $request->company_code;
        if (!array_key_exists($company, $memo['active_companies'] ?? [])) {
            $memo['active_companies'][$company] = DB::table('finance_companies')
                ->where('code', $company)->where('is_active', true)->exists();
        }
        if (!$memo['active_companies'][$company]) {
            throw new AuthorizationException('Company not active.');
        }
        if ((string) $request->scope_type !== 'OUTLET') return;
        $key = $company . ':' . (string) $request->outlet_id;
        if (!array_key_exists($key, $memo['outlet_mappings'] ?? [])) {
            $today = now('Asia/Makassar')->toDateString();
            $memo['outlet_mappings'][$key] = Schema::hasTable('finance_outlet_company_mappings')
                && DB::table('finance_outlet_company_mappings')
                    ->where('outlet_id', $request->outlet_id)
                    ->where('company_code', $company)->where('is_active', true)
                    ->where(fn ($q) => $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', $today))
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
                    ->exists();
        }
        if (!$memo['outlet_mappings'][$key]) {
            throw new AuthorizationException('Outlet/PT mapping is invalid.');
        }
    }

    /**
     * Executive dashboard is separate from Finance/GA and requester views.
     * A View grant alone permits reading, never PROCESS. Never trust filters.
     */
    public function assertCanViewExecutiveDocument(FundRequestV2 $request, User $actor): void
    {
        $this->assertCanView($request, $actor); // validates transaction PT/outlet
        $this->v7I05Gate->assertView($actor, $request);
    }

    /**
     * I04 decision justification discriminator, derived solely from DB role/level,
     * server-side PT/outlet assignment and effective Matrix+Spatie grants.
     * Caller must have already authorized the exact action and document.
     */
    public function executiveDecisionAuthority(FundRequestV2 $request, User $actor): string
    {
        $this->assertRequestScopeIntegrity($request);
        return $this->v7I05Gate->authority($actor, $request);
    }

    /**
     * ERP_RA_V1_I18A_GLOBAL_FINANCE_RELEASE
     * Permission scope is corporate Finance, not the request creator chamber/HR outlet.
     * Finance payments remain bound to document PT, bank identity and immutable PO status.
     */
    public function assertFinanceReleaseGlobal(FundRequestV2 $request, User $actor): void
    {
        $this->assertReady();
        if (!(bool) $actor->is_active) throw new AuthorizationException('Akun Finance tidak aktif.');
        $this->assertRequestScopeIntegrity($request); // PT/outlet on DOCUMENT must remain valid
        $identity = $this->v7Scope->identity($actor); // single active Matrix role+level
        $role = (string) ($identity['role'] ?? '');
        $level = (string) ($identity['level'] ?? '');
        $permitted = ($role === 'FINANCE' && in_array($level, ['REVIEWER', 'APPROVER'], true))
            || ($role === 'EXECUTIVE' && $level === 'APPROVER')
            || ($role === 'ADMIN' && $level === 'DEFAULT');
        if (empty($identity['active']) || !$permitted) {
            throw new AuthorizationException('Role Finance Release belum memenuhi ketentuan.');
        }
        if (hash_equals((string) $request->requester_user_id, (string) $actor->getKey())) {
            throw new AuthorizationException('Requester tidak dapat mentransfer pengajuannya sendiri.');
        }
        $grants = $this->effectiveFinanceTransferGrants($actor); // ERP_RA_V1_I18A_HF02_FINANCE_MATRIX
        foreach (['purchasing_v2.finance.release.view',
            'purchasing_v2.finance.release.process'] as $permission) {
            if (!in_array($permission, $grants, true)) {
                throw new AuthorizationException('Hak Transfer Dana belum diaktifkan pada Matrix dan Spatie.');
            }
        }
    }
    /**
     * ERP_RA_V1_I18A_HF02_FINANCE_MATRIX: dedicated Finance Matrix entitlement for PO transfer.
     * Preserve I08 purchasing-portal grants; allow the new Finance portal
     * menu as an alternative. Every effective permission still needs Spatie.
     * No chamber/PT-actor shortcuts and no implicit role grants.
     *
     * @return list<string>
     */
    private function effectiveFinanceTransferGrants(User $actor): array
    {
        $grants = $this->effectiveGrants($actor); // Preserve I08 opt-in grants.
        $assignments = DB::table('user_access_assignments as a')
            ->join('access_roles as r', 'r.id', '=', 'a.access_role_id')
            ->leftJoin('access_levels as l', 'l.id', '=', 'a.access_level_id')
            ->where('a.user_id', $actor->getKey())->limit(2)
            ->get(['a.access_role_id', 'a.access_level_id',
                'r.is_active as role_active', 'l.is_active as level_active']);
        if ($assignments->count() !== 1) return $grants;
        $assignment = $assignments->first();
        if (!(bool) $assignment->role_active || ($assignment->access_level_id !== null
            && !(bool) $assignment->level_active)) return $grants;

        $portal = DB::table('access_portals')->where('code', 'finance')
            ->where('is_active', true)->first(['id']);
        if ($portal === null) return $grants;
        $portalRows = DB::table('access_role_portal_permissions')
            ->where('access_role_id', $assignment->access_role_id)
            ->where('portal_id', $portal->id)
            ->where(function ($q) use ($assignment): void {
                $q->whereNull('access_level_id');
                if ($assignment->access_level_id) $q->orWhere('access_level_id', $assignment->access_level_id);
            })->get(['access_level_id', 'can_view']);
        $portalGrant = $this->chooseLevelRow($portalRows->all(), $assignment->access_level_id);
        if ($portalGrant === null || !(bool) $portalGrant->can_view) return $grants;

        $menu = DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('code', 'finance-po-advance-transfer')
            ->where('is_active', true)->first(['id', 'permission_view', 'permission_update']);
        if ($menu === null || (string) $menu->permission_view !== 'purchasing_v2.finance.release.view'
            || (string) $menu->permission_update !== 'purchasing_v2.finance.release.process') return $grants;

        $rows = DB::table('access_role_menu_permissions')
            ->where('access_role_id', $assignment->access_role_id)
            ->where('menu_id', $menu->id)
            ->where(function ($q) use ($assignment): void {
                $q->whereNull('access_level_id');
                if ($assignment->access_level_id) $q->orWhere('access_level_id', $assignment->access_level_id);
            })->get(['access_level_id', 'can_view', 'can_edit']);
        $grant = $this->chooseLevelRow($rows->all(), $assignment->access_level_id);
        if ($grant === null || !(bool) $grant->can_view) return $grants;
        if ($actor->can('purchasing_v2.finance.release.view')) $grants[] = 'purchasing_v2.finance.release.view';
        if ((bool) $grant->can_edit && $actor->can('purchasing_v2.finance.release.process')) {
            $grants[] = 'purchasing_v2.finance.release.process';
        }
        return array_values(array_unique($grants));
    }

    /** @return list<string> */
    private function reviewActions(): array
    {
        $list = [];
        foreach (Catalog::ACTION_CLASSES as $action => $class) {
            if ($class === 'reviewer') $list[] = $action;
        }
        return $list;
    }

    private function assertReady(): void
    {
        foreach (self::TABLES as $table) {
            if (!Schema::hasTable($table)) {
                throw new AuthorizationException('Konfigurasi hak akses Pengajuan Dana belum siap.');
            }
        }
    }

    private function assertRequestScopeIntegrity(FundRequestV2 $request): void
    {
        $this->assertRequestScopeShape($request);
        $company = (string) $request->company_code;
        $scope = (string) $request->scope_type;
        if (!DB::table('finance_companies')->where('code', $company)->where('is_active', true)->exists()) {
            throw new AuthorizationException('Company not active.');
        }
        if ($scope === 'OUTLET') {
            if (!Schema::hasTable('finance_outlet_company_mappings')
                || !DB::table('finance_outlet_company_mappings')
                    ->where('outlet_id', $request->outlet_id)
                    ->where('company_code', $company)->where('is_active', true)
                    ->where(fn ($q) => $q->whereNull('effective_from')->orWhereDate('effective_from', '<=', now('Asia/Makassar')->toDateString()))
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', now('Asia/Makassar')->toDateString()))
                    ->exists()) {
                throw new AuthorizationException('Outlet/PT mapping is invalid.');
            }
        }
    }

    /** Pure structural request validation shared by transactional and read paths. */
    private function assertRequestScopeShape(FundRequestV2 $request): void
    {
        $source = (string) $request->source_chamber;
        $company = (string) $request->company_code;
        $scope = (string) $request->scope_type;
        if (!isset(Catalog::CHAMBERS[$source])
            || !in_array($company, ['BKJB', 'MDMF', 'APB'], true)
            || ($source === 'WAREHOUSE' && $company !== 'APB')
            || (string) $request->approval_chamber !== $source
            || (string) $request->filter_chamber !== ($source === 'HUMAN_RESOURCE' ? 'OPERASIONAL' : $source)
            || !in_array($scope, ['COMPANY', 'OUTLET'], true)
            || ($source !== 'OPERASIONAL' && $scope !== 'COMPANY')
            || ($scope === 'COMPANY' && $request->outlet_id !== null)
            || ($scope === 'OUTLET' && !$request->outlet_id)) {
            throw new AuthorizationException('PT atau chamber tidak termasuk dalam hak akses akun.');
        }
    }

    /** @return array<string, mixed> */
    private function actorContext(User $actor, FundRequestV2 $request): array
    {
        // No V17 company membership, chamber nomination or Executive hierarchy.
        return $this->v7Scope->actorContext($actor, $request);
    }

    /**
     * Permission must be BOTH effective in DB Access Matrix and present in
     * Spatie current user grants. This eliminates stale Spatie grant bypass.
     * Exact level row overrides base row, including explicit DENY.
     * @return list<string>
     */
    private function effectiveGrants(User $actor): array
    {
        // I03: duplicate, inactive or dangling assignment never confers a
        // Finance/GA Process grant through stale Spatie permission pivots.
        $assignments = DB::table('user_access_assignments as a')
            ->join('access_roles as r', 'r.id', '=', 'a.access_role_id')
            ->leftJoin('access_levels as l', 'l.id', '=', 'a.access_level_id')
            ->where('a.user_id', $actor->getKey())->limit(2)
            ->get(['a.access_role_id', 'a.access_level_id',
                'r.is_active as role_active', 'l.is_active as level_active']);
        if ($assignments->count() !== 1) return [];
        $assignment = $assignments->first();
        if (!(bool) $assignment->role_active || ($assignment->access_level_id !== null
            && !(bool) $assignment->level_active)) return [];
        $portal = DB::table('access_portals')->where('code', Catalog::PORTAL_CODE)
            ->where('is_active', true)->first(['id']);
        if ($portal === null) return [];
        $portalRows = DB::table('access_role_portal_permissions')
            ->where('access_role_id', $assignment->access_role_id)
            ->where('portal_id', $portal->id)
            ->where(function ($q) use ($assignment): void {
                $q->whereNull('access_level_id');
                if ($assignment->access_level_id) $q->orWhere('access_level_id', $assignment->access_level_id);
            })->get(['access_level_id', 'can_view']);
        $effectivePortal = $this->chooseLevelRow($portalRows->all(), $assignment->access_level_id);
        if (!$effectivePortal || !(bool) $effectivePortal->can_view) return [];

        $menus = DB::table('access_menus')->where('portal_id', $portal->id)
            ->where('is_active', true)->whereIn('code', array_keys(Catalog::menus()))
            ->get(['id','code','permission_view','permission_create','permission_update']);
        $permissionRows = DB::table('access_role_menu_permissions')
            ->where('access_role_id', $assignment->access_role_id)
            ->whereIn('menu_id', $menus->pluck('id')->all())
            ->where(function ($q) use ($assignment): void {
                $q->whereNull('access_level_id');
                if ($assignment->access_level_id) $q->orWhere('access_level_id', $assignment->access_level_id);
            })->get(['menu_id','access_level_id','can_view','can_create','can_edit']);
        $byMenu = [];
        foreach ($permissionRows as $row) $byMenu[(string) $row->menu_id][] = $row;
        $grants = [];
        foreach ($menus as $menu) {
            $effective = $this->chooseLevelRow($byMenu[(string) $menu->id] ?? [], $assignment->access_level_id);
            if ($effective === null || !(bool) $effective->can_view) continue;
            // Process/Create requires View AND a catalog mapping matching the
            // current Access Matrix. Never trust an alias on a stale menu row.
            $registered = Catalog::menus()[(string) $menu->code] ?? null;
            if ($registered === null) continue;
            if ((string) ($menu->permission_view ?? '') !== (string) ($registered['permission_view'] ?? '')
                || (string) ($menu->permission_create ?? '') !== (string) ($registered['permission_create'] ?? '')
                || (string) ($menu->permission_update ?? '') !== (string) ($registered['permission_update'] ?? '')) continue;
            foreach (['can_view' => 'permission_view', 'can_create' => 'permission_create', 'can_edit' => 'permission_update'] as $field => $permissionColumn) {
                $permission = (string) ($menu->{$permissionColumn} ?? '');
                if ($permission !== '' && (bool) $effective->{$field} && $actor->can($permission)) {
                    $grants[] = $permission;
                }
            }
        }
        return array_values(array_unique($grants));
    }

    /** @param array<int, object> $rows */
    private function chooseLevelRow(array $rows, ?string $levelId): ?object
    {
        if ($levelId !== null) {
            $exact = array_values(array_filter($rows, static fn ($row): bool =>
                (string) ($row->access_level_id ?? '') === $levelId));
            if (count($exact) > 1) return null;
            if (count($exact) === 1) return $exact[0];
        }
        $base = array_values(array_filter($rows, static fn ($row): bool => $row->access_level_id === null));
        return count($base) === 1 ? $base[0] : null;
    }
}
