<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2ExecutiveAdminOverrideService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * I03 read-only discovery. Does not decide or reverse an approval.
 * Every returned document passes the existing I21 admin-override eligibility check.
 */
final class FundRequestV2I03OverrideCandidatesController extends Controller
{
    public function __construct(private readonly FundRequestV2ExecutiveAdminOverrideService $overrides) {}

    public function index(Request $request)
    {
        $params = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'company_code' => ['nullable', 'in:BKJB,MDMF,APB'],
            'chamber_code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Z_]+$/D'],
        ]);
        $actor = $this->actor($request);
        // Coarse permission gate; I21 verifies Admin/Default AND Matrix+Spatie
        // AND exact document PT/chamber + requester separation for every row.
        if (!$actor->can('purchasing_v2.approval.admin_override.process')) {
            throw new AuthorizationException('Hak memproses Admin Override tidak tersedia.');
        }
        $q = trim((string) ($params['q'] ?? ''));
        if ($q !== '' && mb_strlen($q) < 3) {
            return ApiResponse::error('Pencarian minimal 3 karakter.', 'PUR_V2_I03_SEARCH', 422);
        }
        $query = FundRequestV2::query()->where('mode', 'PENGAJUAN')
            ->whereIn('status', ['GA_REVIEW', 'FINANCE_REVIEW'])
            ->whereHas('approvalTasks', fn ($task) => $task->where('step_code', 'EXECUTIVE')
                ->where('status', 'APPROVED')->where('decision', 'APPROVE'))
            ->whereHas('approvalTasks', fn ($task) => $task->where('status', 'PENDING')
                ->whereIn('step_code', ['GA', 'FINANCE_REVIEW']));
        if (!empty($params['company_code'])) $query->where('company_code', $params['company_code']);
        if (!empty($params['chamber_code'])) $query->where('source_chamber', $params['chamber_code']);
        if ($q !== '') {
            // Escape wildcard input so it is interpreted as a literal search.
            $literal = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
            $query->where(fn ($builder) => $builder->where('request_number', 'like', '%'.$literal.'%')
                ->orWhere('id', $q));
        }
        $scanLimit = $q === '' ? 60 : 100;
        $candidates = $query->orderByDesc('status_changed_at')->orderByDesc('id')
            ->limit($scanLimit + 1)->get();
        $items = [];
        foreach ($candidates->take($scanLimit) as $doc) {
            try {
                $eligibility = $this->overrides->eligibility($actor, (string) $doc->getKey());
                if (($eligibility['can_override'] ?? false) !== true) continue;
            } catch (AuthorizationException|DomainException $ignored) {
                continue; // No disclosure about unauthorized rows.
            }
            $items[] = [
                'id' => (string) $doc->getKey(),
                'request_number' => (string) $doc->request_number,
                'company_code' => (string) $doc->company_code,
                'source_chamber' => (string) $doc->source_chamber,
                'category_code' => (string) $doc->category_code,
                'requester_name' => (string) $doc->requester_name_snapshot,
                'status' => (string) $doc->status,
                'lock_version' => (int) $eligibility['expected_version'],
            ];
            if (count($items) >= 25) break;
        }
        return ApiResponse::ok([
            'items' => $items,
            'scan_truncated' => count($items) >= 25,
            'searched' => $q !== '',
        ]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        if (!$actor || !(bool) $actor->is_active) {
            throw new AuthorizationException('Akun Backoffice tidak aktif.');
        }
        $token = strtolower((string) ($actor->currentAccessToken()?->name ?? ''));
        if ($token === 'pos' || str_starts_with($token, 'pos:')) {
            throw new AuthorizationException('Token Android POS tidak diizinkan.');
        }
        return $actor;
    }
}
