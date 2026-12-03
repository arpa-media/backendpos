<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2MatrixAccessService;
use App\Services\PurchasingV2\FundRequestV2MonitorService;
use App\Services\PurchasingV2\FundRequestV2V7I05ChamberApprovalGate;
use App\Support\PurchasingV2\FundRequestV2GrPdf;
use App\Support\PurchasingV2\FundRequestV2PoPdf;
use App\Support\PurchasingV2\FundRequestV2PrPdf;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * ERP V8 I06: unified, read-only monitoring. Not an approval entrypoint.
 * No request ID supplied by the client can create a role, scope or permission.
 */
final class ErpV8I06MonitorController extends Controller
{
    public function __construct(
        private readonly FundRequestV2MonitorService $monitor,
        private readonly FundRequestV2MatrixAccessService $matrix,
        private readonly FundRequestV2V7I05ChamberApprovalGate $gate,
    ) {}

    public function index(Request $request)
    {
        return $this->safe(function () use ($request) {
            $actor = $this->actor($request);
            $input = $request->validate([
                'scope' => 'nullable|in:MINE,REVIEW',
                'date_from' => 'nullable|date_format:Y-m-d',
                'date_to' => 'nullable|date_format:Y-m-d',
                'page_size' => 'nullable|integer|between:1,40',
                'company_code' => 'nullable|in:BKJB,MDMF,APB',
                'source_chamber' => 'nullable|in:OPERASIONAL,HUMAN_RESOURCE,GENERAL_AFFAIR,FINANCE,PURCHASING,BRAND,EXECUTIVE,WAREHOUSE',
                'mode' => 'nullable|in:PENGAJUAN,REIMBURSE',
                'status' => 'nullable|string|max:48|regex:/^[A-Z_]+$/',
                'search' => 'nullable|string|max:64|regex:/^[A-Za-z0-9_\-\/\.]+$/',
                'cursor' => 'nullable|string|max:2048',
            ]);
            $scope = $input['scope'] ?? 'MINE';
            $pairs = $this->reviewPairs($actor);
            $review = $scope === 'REVIEW';
            $filter = array_diff_key($input, ['scope' => true]);
            $filter['mine_only'] = !$review;
            // I06 exact pair prefilter + per-row Matrix check in MonitorService.
            // This new path does not use the legacy global admin/finance scope.
            $result = $this->monitor->listing($actor, $filter, true, null, $review ? $pairs : []);
            $result['scope'] = $scope;
            $result['review_pairs'] = $pairs;
            $result['can_review'] = count($pairs) > 0;
            $result['stats_scope'] = 'VISIBLE_CURRENT_PAGE';
            return ApiResponse::ok($result);
        });
    }

    public function show(Request $request, string $id)
    {
        return $this->safe(function () use ($request, $id) {
            $actor = $this->actor($request);
            $input = $request->validate(['scope' => 'nullable|in:MINE,REVIEW']);
            $scope = $input['scope'] ?? 'MINE';
            $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
            $this->assertScope($actor, $doc, $scope);
            $detail = $this->monitor->detail($actor, $id, true);
            $detail['scope'] = $scope;
            // Read-only finance stage history for ADMIN/DEFAULT. No account
            // numbers, no mutation endpoints, no Finance Process permission.
            if (app(\App\Services\PurchasingV2\FundRequestV2V7I03DataScopeService::class)->isAdmin($actor)
                && $scope === 'REVIEW') {
                $detail['finance_stages'] = app(\App\Services\PurchasingV2\ErpV11I02FinanceStageReader::class)->forDocument($actor, $id);
            }
            $detail['documents'] = array_map(static function (array $entry) use ($id): array {
                $path = (string) ($entry['path'] ?? '');
                if (preg_match('~/records/[^/]+/(pr|po|gr)\.pdf$~', $path, $m)) {
                    $entry['path'] = '/purchasing-v2/v8/i06/monitor/records/'.$id.'/'.$m[1].'.pdf';
                } else {
                    // Fail closed for unrecognized legacy document paths.
                    $entry['path'] = '';
                }
                return $entry;
            }, $detail['documents'] ?? []);
            return ApiResponse::ok($detail);
        });
    }

    public function document(Request $request, string $id, string $type,
        FundRequestV2PrPdf $pr, FundRequestV2PoPdf $po, FundRequestV2GrPdf $gr)
    {
        return $this->safe(function () use ($request, $id, $type, $pr, $po, $gr) {
            $actor = $this->actor($request);
            $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
            $scope = (string) $doc->requester_user_id === (string) $actor->getKey() ? 'MINE' : 'REVIEW';
            $this->assertScope($actor, $doc, $scope);
            $source = $this->monitor->document($actor, $id, $type, true);
            $pdf = match ($type) {
                'pr' => $pr->render($source),
                'po' => $po->render($source),
                'gr' => $gr->render($source),
                default => throw new DomainException('Jenis dokumen tidak valid.'),
            };
            return response($pdf, 200, [
                'Content-Type' => 'application/pdf',
                // ERP_RA_V1_I19A: PR/PO carry business number and PT.
                'Content-Disposition' => in_array($type, ['pr', 'po'], true)
                    ? 'inline; filename="' . \App\Support\PurchasingV2\FundRequestV2PdfName::forType($type, $source) . '"'
                    : 'attachment; filename="purchasing-v2-gr-' . $id . '.pdf"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ]);
        });
    }

    private function assertScope(User $actor, FundRequestV2 $doc, string $scope): void
    {
        $owned = (string) $doc->requester_user_id === (string) $actor->getKey();
        if ($scope === 'MINE' && !$owned) {
            throw new AuthorizationException('Dokumen tidak termasuk Pengajuan Saya.');
        }
        if ($scope === 'REVIEW') {
            if ($owned && !(app(\App\Services\PurchasingV2\FundRequestV2V7I03DataScopeService::class)->isAdmin($actor)
                && (bool) config('erp_v11_i02.admin_self_approval_enabled', false))) {
                throw new AuthorizationException('Pengaju tidak bisa menjadi reviewer dokumennya sendiri.');
            }
            // Strict V7 View gate (ADMIN/DEFAULT still requires per-chamber Matrix+Spatie).
            $this->gate->assertView($actor, $doc);
        }
        // Document-level ownership, PT/outlet integrity, Matrix and Spatie.
        $this->matrix->assertCanView($doc, $actor);
    }

    /** @return list<array{company_code:string,chamber_code:string}> */
    private function reviewPairs(User $actor): array
    {
        return $this->gate->candidatePairs($actor, false)
            ->map(static fn (object $pair): array => [
                'company_code' => (string) $pair->company_code,
                'chamber_code' => (string) $pair->chamber_code,
            ])
            ->unique(static fn (array $pair): string => $pair['company_code'].'/'.$pair['chamber_code'])
            ->values()->all();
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

    private function safe(callable $callback)
    {
        try { return $callback(); }
        catch (DomainException $exception) {
            return ApiResponse::error($exception->getMessage(), 'ERP_V8_I06_FILTER_INVALID', 422);
        }
    }
}
