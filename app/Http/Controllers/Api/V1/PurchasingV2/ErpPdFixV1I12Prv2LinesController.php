<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2MatrixAccessService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * I12: PRv2 item projection for Purchasing's read-only table detail modal.
 * Never reads pur_fund_requests, never creates approval authority, never writes.
 */
final class ErpPdFixV1I12Prv2LinesController extends Controller
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $access) {}

    public function __invoke(Request $request, string $id)
    {
        $actor = $request->user();
        if (!$actor instanceof User || !(bool) $actor->is_active) {
            throw new AuthorizationException('Akun Backoffice tidak aktif.');
        }
        $tokenName = strtolower((string) ($actor->currentAccessToken()?->name ?? ''));
        if ($tokenName === 'pos' || str_starts_with($tokenName, 'pos:')) {
            throw new AuthorizationException('Token Android POS tidak diizinkan.');
        }
        $document = FundRequestV2::query()->whereKey($id)->firstOrFail();
        // Same per-document Matrix+Spatie+PT/outlet check as bridge I06.
        $this->access->assertCanView($document, $actor);

        $mode = (string) $document->mode;
        if ($mode !== 'PENGAJUAN' && $mode !== 'REIMBURSE') {
            throw new DomainException('Mode PRv2 tidak didukung.');
        }
        $table = $mode === 'REIMBURSE' ? 'pur_v2_reimbursement_lines' : 'pur_v2_request_items';
        if (!Schema::hasTable($table)) {
            throw new DomainException('Skema rincian PRv2 belum tersedia.');
        }
        $columns = $mode === 'REIMBURSE'
            ? ['line_no', 'item_name', 'qty', 'uom', 'paid_unit_price', 'paid_total', 'notes']
            : ['line_no', 'item_name', 'qty', 'uom', 'estimated_unit_price', 'estimated_total', 'notes'];
        $items = DB::table($table)->where('request_id', $id)->orderBy('line_no')->limit(501)->get($columns);
        if ($items->count() > 500) throw new DomainException('Rincian PRv2 melebihi batas audit 500 baris.');
        $lines = $items->map(static fn ($line): array => [
            'line_no' => (int) $line->line_no,
            'item_name' => (string) $line->item_name,
            'qty' => (string) $line->qty,
            'uom' => (string) $line->uom,
            'unit_amount' => ($mode === 'REIMBURSE' ? $line->paid_unit_price : $line->estimated_unit_price) === null
                ? null : (string) ($mode === 'REIMBURSE' ? $line->paid_unit_price : $line->estimated_unit_price),
            'line_amount' => ($mode === 'REIMBURSE' ? $line->paid_total : $line->estimated_total) === null
                ? null : (string) ($mode === 'REIMBURSE' ? $line->paid_total : $line->estimated_total),
            'notes' => (string) ($line->notes ?? ''),
        ])->all();
        $hasUnpriced = $mode === 'PENGAJUAN' && $items->contains(static fn ($line): bool => $line->estimated_total === null);
        $total = null;
        if ($mode === 'REIMBURSE') {
            if (!Schema::hasTable('pur_v2_reimbursements')) {
                throw new DomainException('Header Reimburse tidak tersedia.');
            }
            $value = DB::table('pur_v2_reimbursements')->where('request_id', $id)->value('total_paid');
            $total = $value === null ? null : (string) $value;
        } elseif (!$hasUnpriced && $items->count() > 0) {
            // MySQL DECIMAL SUM remains a database decimal; don't round via JS float.
            $row = DB::table($table)->where('request_id', $id)
                ->selectRaw('SUM(estimated_total) as amount')->first();
            $total = $row?->amount === null ? null : (string) $row->amount;
        }
        return ApiResponse::ok([
            'contract' => 'ERP-PD-FIX-V1-I12',
            'source' => 'PRV2', 'read_only' => true,
            'record_id' => (string) $document->getKey(), 'mode' => $mode,
            'company_code' => (string) $document->company_code,
            'lines' => $lines, 'line_count' => count($lines),
            'has_unpriced_lines' => $hasUnpriced,
            'total' => $total, 'total_kind' => $mode === 'REIMBURSE' ? 'PAID' : 'ESTIMATE',
            'database_writes' => 0,
        ], 'Rincian PRv2 terotorisasi')->header('Cache-Control', 'private, no-store');
    }
}
