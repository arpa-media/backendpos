<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Finance;

use App\Domain\PurchasingV2\FundRequestV2I20FinanceApproverContract;
use App\Http\Controllers\Controller;
use App\Services\Finance\ErpRaV1I06TreasuryCoaMappingService;
use App\Services\PurchasingV2\FundRequestV2V7I03DataScopeService;
use App\Services\UserManagementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Every action checks the exact Access Matrix cell AND Spatie permission. */
final class ErpRaV1I06TreasuryCoaMappingController extends Controller
{
    private const MENU = 'erp-ra-v1-i06-treasury-coa-mapping';
    private const RIGHTS = [
        'view' => ['can_view', 'finance.treasury_coa_mapping.view'],
        'propose' => ['can_create', 'finance.treasury_coa_mapping.propose'],
        'approve' => ['can_edit', 'finance.treasury_coa_mapping.approve'],
    ];

    public function __construct(private readonly ErpRaV1I06TreasuryCoaMappingService $service) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['company_code' => 'required|in:BKJB,MDMF']);
        $actor = $this->authorizeAction($request, 'view', (string) $data['company_code']);
        return $this->ok($this->service->catalog((string) $data['company_code'], (string) $actor->getKey()));
    }

    public function propose(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'treasury_account_id' => 'required|string|size:26',
            'canonical_coa_id' => 'required|string|size:26',
            'evidence_reference' => 'required|string|min:8|max:180',
            'proposal_note' => 'required|string|min:20|max:500',
            'bank_identity_confirmed' => 'accepted',
        ]);
        $actor = $this->authorizeAction($request, 'propose', $data['company_code']);
        return $this->ok($this->service->propose($data, (string) $actor->getKey()));
    }

    public function decide(Request $request, string $mappingId): JsonResponse
    {
        $data = $request->validate([
            'company_code' => 'required|in:BKJB,MDMF',
            'expected_revision' => 'required|integer|min:1',
            'decision' => 'required|in:APPROVE,REJECT',
            'decision_note' => 'required|string|min:15|max:500',
        ]);
        $actor = $this->authorizeAction($request, 'approve', $data['company_code']);
        return $this->ok($this->service->decide($data['company_code'], $mappingId,
            $data, (string) $actor->getKey()));
    }

    private function authorizeAction(Request $request, string $action, string $company): object
    {
        $actor = $request->user();
        if (!$actor || !(bool) $actor->is_active) {
            throw new AuthorizationException('Sesi Backoffice Finance tidak aktif.');
        }
        $name = strtolower((string) ($actor->currentAccessToken()?->name ?? ''));
        if ($name === 'pos' || str_starts_with($name, 'pos:')) {
            throw new AuthorizationException('Mapping CoA Treasury tidak tersedia di Android POS.');
        }
        $scope = app(FundRequestV2V7I03DataScopeService::class);
        $identity = $scope->identity($actor);
        $reviewer = (bool) $identity['active'] && $identity['role'] === 'FINANCE'
            && $identity['level'] === 'REVIEWER';
        $approver = (bool) $identity['active']
            && FundRequestV2I20FinanceApproverContract::actor($identity['role'], $identity['level']);
        $admin = (bool) $identity['active'] && $identity['role'] === 'ADMIN'
            && $identity['level'] === 'DEFAULT';
        if ($action === 'propose' ? !$reviewer
            : ($action === 'approve' ? !$approver : (!$reviewer && !$approver && !$admin))) {
            throw new AuthorizationException('Role/level Finance tidak memiliki aksi mapping ini.');
        }
        if (!in_array($company, (array) ($scope->scopeForActor($actor)['company_codes'] ?? []), true)) {
            throw new AuthorizationException('PT berada di luar scope akun Finance.');
        }
        [$flag, $permission] = self::RIGHTS[$action];
        if (!$actor->can($permission)) {
            throw new AuthorizationException('Hak Spatie Mapping Treasury belum diberikan.');
        }
        $snapshot = app(UserManagementService::class)->currentSessionSnapshot($actor);
        $portal = false;
        foreach ((array) data_get($snapshot, 'access.portals', []) as $entry) {
            if (is_array($entry) && (string) ($entry['code'] ?? '') === 'finance'
                && (bool) ($entry['can_view'] ?? false)) {
                $portal = true;
            }
        }
        if (!$portal) throw new AuthorizationException('Access Matrix Finance Portal View tidak aktif.');
        foreach ((array) data_get($snapshot, 'access.menus', []) as $entry) {
            if (!is_array($entry)) continue;
            if ((string) ($entry['code'] ?? '') === self::MENU
                && (string) ($entry['portal_code'] ?? '') === 'finance'
                && (string) ($entry['path'] ?? '') === '/finance/treasury-coa-mapping'
                && (bool) ($entry['can_view'] ?? false)
                && (bool) ($entry[$flag] ?? false)
                && !in_array($entry['is_active'] ?? true, [false, 0, '0'], true)
                && (string) ($entry['permission_view'] ?? '') === self::RIGHTS['view'][1]) {
                return $actor;
            }
        }
        throw new AuthorizationException('Access Matrix Mapping Treasury tidak mengizinkan aksi ini.');
    }

    private function ok(array $payload): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $payload])
            ->header('Cache-Control', 'private, no-store');
    }
}
