<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2MonitorService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * I06: a narrow, read-only PRv2 projection inside Purchasing's Fund Requests.
 * It never queries legacy pur_fund_requests or creates a cross-source write ID.
 * The existing MonitorService invokes MatrixAccessService per document; the
 * 'launcherAccess' flag avoids only the *optional I17 monitor UI switch*, not
 * per-document authorization. No view/process grant is synthesized here.
 */
final class ErpPdFixV1I06PurchasingBridgeController extends Controller
{
    public function __construct(private readonly FundRequestV2MonitorService $monitor) {}

    public function index(Request $request)
    {
        return $this->safe(function () use ($request) {
            $params = $request->validate([
                'date_from' => 'nullable|date_format:Y-m-d',
                'date_to' => 'nullable|date_format:Y-m-d',
                'page_size' => 'nullable|integer|between:1,40',
                'mine_only' => 'nullable|boolean',
                'company_code' => 'nullable|in:BKJB,MDMF,APB',
                'source_chamber' => 'nullable|in:OPERASIONAL,HUMAN_RESOURCE,FINANCE,GENERAL_AFFAIR,PURCHASING,BRAND,EXECUTIVE',
                'mode' => 'nullable|in:PENGAJUAN,REIMBURSE',
                'category_code' => 'nullable|in:PURCHASE,ASSET,SERVICE,TRANSPORT_ACCOMMODATION,RESEARCH_TRAINING', // ERP-PD-FIX-V1-I21
                'status' => 'nullable|string|max:48|regex:/^[A-Z_]+$/',
                'search' => 'nullable|string|max:64|regex:/^[A-Za-z0-9_\-\/\.]+$/',
                'cursor' => 'nullable|string|max:2048',
                'document_stage' => 'nullable|in:PRE_PO,PO_ISSUED,PO_ACTIVE,POST_RELEASE', // ERP_RA_V1_I19B
            ]);
            $params['mode'] = $params['mode'] ?? 'PENGAJUAN';
            $data = $this->monitor->listing($this->actor($request), $params, true, null);
            $data['items'] = $this->withPoNumbers(array_map(static fn (array $row): array => [
                ...$row, 'source' => 'PRV2', 'source_id' => $row['id'],
            ], $data['items']));
            return ApiResponse::ok([...$data, 'source' => 'PRV2', 'read_only' => true])
                ->header('Cache-Control', 'private, no-store');
        });
    }

    /** ERP_RA_V1_I19C_R01: same authenticated Backoffice bridge and per-document Matrix gate. */
    public function attention(Request $request)
    {
        return $this->safe(function () use ($request) {
            $params = $request->validate([
                'date_from' => 'nullable|date_format:Y-m-d',
                'date_to' => 'nullable|date_format:Y-m-d',
                'company_code' => 'nullable|in:BKJB,MDMF,APB',
                'source_chamber' => 'nullable|in:OPERASIONAL,HUMAN_RESOURCE,FINANCE,GENERAL_AFFAIR,PURCHASING,BRAND,EXECUTIVE',
                'mine_only' => 'nullable|boolean',
                'document_stage' => 'required|in:PO_ACTIVE,POST_RELEASE',
            ]);
            $data = $this->monitor->attention($this->actor($request), $params);
            return ApiResponse::ok([...$data, 'read_only' => true])
                ->header('Cache-Control', 'private, no-store');
        });
    }
    public function show(Request $request, string $id)
    {
        return $this->safe(function () use ($request, $id) {
            $detail = $this->monitor->detail($this->actor($request), $id, true);
            $detail['record'] = $this->withPoNumbers([
                [...$detail['record'], 'source' => 'PRV2', 'source_id' => $id],
            ])[0];
            return ApiResponse::ok([...$detail, 'source' => 'PRV2', 'read_only' => true])
                ->header('Cache-Control', 'private, no-store');
        });
    }

    /** One bounded batch *after* MonitorService has applied per-request Matrix authorization. */
    /** Numbers are batched only AFTER MonitorService has authorized each PRv2 row. */
    private function withPoNumbers(array $authorizedRows): array
    {
        if (!$authorizedRows) return [];
        // ERP_RA_V1_I19B: no number fabricated from request/PO ULIDs.
        $ids = array_values(array_unique(array_column($authorizedRows, 'id')));
        $poNumbers = []; $grNumbers = []; $acceptance = [];
        if (Schema::hasTable('pur_v2_purchase_orders')) {
            foreach (DB::table('pur_v2_purchase_orders')->whereIn('request_id', $ids)
                ->whereNotNull('issued_at')->whereNotNull('order_number')->where('order_number', '<>', '')
                ->get(['request_id', 'company_code', 'order_number']) as $po) {
                $poNumbers[(string)$po->request_id] = ['pt' => (string)$po->company_code, 'number' => (string)$po->order_number];
            }
        }
        if (Schema::hasTable('pur_v2_goods_receipts')) {
            foreach (DB::table('pur_v2_goods_receipts')->whereIn('request_id', $ids)
                ->where('status', 'COMPLETED')->whereNotNull('goods_receipt_number')
                ->get(['request_id', 'company_code', 'goods_receipt_number']) as $gr) {
                $grNumbers[(string)$gr->request_id] = ['pt' => (string)$gr->company_code, 'number' => (string)$gr->goods_receipt_number];
            }
        }
        if (Schema::hasTable('pur_v2_i12_completions') && Schema::hasTable('pur_v2_i11_acceptance_drafts')) {
            foreach (DB::table('pur_v2_i12_completions as c')
                ->join('pur_v2_i11_acceptance_drafts as d', 'c.draft_id', '=', 'd.id')
                ->whereIn('c.request_id', $ids)->where('c.status', 'COMPLETED')
                ->whereColumn('c.company_code', 'd.company_code')
                ->get(['c.request_id', 'c.company_code', 'c.document_type', 'd.draft_reference']) as $row) {
                $acceptance[(string)$row->request_id] = ['pt' => (string)$row->company_code,
                    'reference' => (string)$row->draft_reference, 'type' => (string)$row->document_type];
            }
        }
        return array_map(static function (array $row) use ($poNumbers, $grNumbers, $acceptance): array {
            $id = (string)$row['id']; $pt = (string)$row['company_code'];
            $po = ($poNumbers[$id]['pt'] ?? null) === $pt ? $poNumbers[$id]['number'] : null;
            $gr = ($grNumbers[$id]['pt'] ?? null) === $pt ? $grNumbers[$id]['number'] : null;
            $i12 = ($acceptance[$id]['pt'] ?? null) === $pt ? $acceptance[$id] : null;
            $type = $i12['type'] ?? (in_array((string)$row['category_code'],
                ['SERVICE', 'TRANSPORT_ACCOMMODATION', 'RESEARCH_TRAINING'], true) ? 'SERVICE_ACCEPTANCE' : 'GOODS_RECEIPT');
            return [...$row, 'pr_number' => (string)($row['request_number'] ?? ''),
                'po_number' => $po, 'gr_sa_number' => $gr,
                'gr_sa_kind' => $type === 'SERVICE_ACCEPTANCE' ? 'SA' : 'GR',
                'acceptance_reference' => $i12['reference'] ?? null];
        }, $authorizedRows);
    }
    private function actor(Request $request): User
    {
        $actor = $request->user();
        if (!$actor || !(bool) $actor->is_active) {
            throw new AuthorizationException('Akun Backoffice tidak aktif.');
        }
        $tokenName = strtolower((string) ($actor->currentAccessToken()?->name ?? ''));
        if ($tokenName === 'pos' || str_starts_with($tokenName, 'pos:')) {
            throw new AuthorizationException('Bridge Purchasing hanya untuk token Backoffice.');
        }
        return $actor;
    }

    private function safe(callable $callback)
    {
        try { return $callback(); }
        catch (DomainException $exception) {
            return ApiResponse::error($exception->getMessage(), 'ERP_PD_I06_BRIDGE_VALIDATION', 422);
        }
    }
}
