<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2I20FinanceApproverContract;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\PurchasingV2\ErpRaV1I05TreasuryPreflightService;
use App\Services\PurchasingV2\FundRequestV2V7I03DataScopeService;
use App\Services\UserManagementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * ERP-RA-V1-I05: diagnosis ONLY; no decision, account, mapping or payment write.
 * Existing Finance Reviewer/Approver Matrix and Spatie VIEW grants are reused.
 */
final class ErpRaV1I05TreasuryPreflightController extends Controller
{
    public function __construct(private readonly ErpRaV1I05TreasuryPreflightService $preflight) {}

    public function show(Request $request)
    {
        $input = $request->validate([
            'company_code' => 'required|string|in:BKJB,MDMF,APB',
        ]);
        $actor = $request->user();
        if (!$actor || !(bool) $actor->is_active) {
            throw new AuthorizationException('Sesi Backoffice Finance tidak aktif.');
        }
        $token = strtolower((string) ($actor->currentAccessToken()?->name ?? ''));
        if ($token === 'pos' || str_starts_with($token, 'pos:')) {
            throw new AuthorizationException('Diagnosis Treasury hanya tersedia di Backoffice.');
        }

        $scopeService = app(FundRequestV2V7I03DataScopeService::class);
        $identity = $scopeService->identity($actor);
        $reviewer = (bool) $identity['active']
            && $identity['role'] === 'FINANCE' && $identity['level'] === 'REVIEWER';
        $approver = (bool) $identity['active']
            && FundRequestV2I20FinanceApproverContract::actor($identity['role'], $identity['level']);
        if (!$reviewer && !$approver) {
            throw new AuthorizationException('Hanya Finance Reviewer / Executive Finance Approver.');
        }
        $company = (string) $input['company_code'];
        if (!in_array($company, (array) ($scopeService->scopeForActor($actor)['company_codes'] ?? []), true)) {
            throw new AuthorizationException('PT di luar penugasan Finance.');
        }

        $permission = $reviewer
            ? 'purchasing_v2.approval.finance_reviewer.view'
            : 'purchasing_v2.approval.finance_approver.view';
        if (!$actor->can($permission)) {
            throw new AuthorizationException('Spatie Finance View belum diizinkan.');
        }
        $snapshot = app(UserManagementService::class)->currentSessionSnapshot($actor);
        $portals = (array) data_get($snapshot, 'access.portals', []);
        $portalGranted = false;
        foreach ($portals as $portal) {
            if (!is_array($portal)) continue;
            if (in_array(strtolower((string) ($portal['code'] ?? '')), ['purchasing', 'pur-v2-fund-requests'], true)
                && (bool) ($portal['can_view'] ?? false)) {
                $portalGranted = true;
            }
        }
        if (!$portalGranted) {
            throw new AuthorizationException('Portal Finance/Purchasing tidak diizinkan Access Matrix.');
        }
        // Accept the existing V7 stage menu or I08 Finance navigation menu.
        // Never introduce an implicit new menu/grant for this read-only panel.
        $validCodes = $reviewer
            ? ['pur-v2-approval-finance-reviewer', 'erp-fix-pr-i08-finance-reviewer']
            : ['pur-v2-approval-finance-approver', 'erp-fix-pr-i08-finance-approver'];
        $menuGranted = false;
        foreach ((array) data_get($snapshot, 'access.menus', []) as $menu) {
            if (!is_array($menu)) continue;
            if (in_array((string) ($menu['code'] ?? ''), $validCodes, true)
                && (string) ($menu['permission_view'] ?? '') === $permission
                && (bool) ($menu['can_view'] ?? false)
                && !in_array($menu['is_active'] ?? true, [false, 0, '0'], true)) {
                $menuGranted = true;
                break;
            }
        }
        if (!$menuGranted) {
            throw new AuthorizationException('Access Matrix Finance View tidak diizinkan.');
        }

        return ApiResponse::ok($this->preflight->inspect($company));
    }
}
