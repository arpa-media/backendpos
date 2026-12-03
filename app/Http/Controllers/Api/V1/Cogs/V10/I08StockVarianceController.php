<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Cogs\V10;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Cogs\V10\I08VarianceGate;
use App\Services\Cogs\V10\I08VarianceReadService;
use App\Services\Cogs\V10\I08SpoilEvidenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** Preview and audited spoil evidence API. No GL / inventory mutation. */
final class I08StockVarianceController extends Controller
{
    private const ID = ['required', 'string', 'size:26', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/Di'];

    public function __construct(
        private readonly I08VarianceGate $gate,
        private readonly I08VarianceReadService $read,
        private readonly I08SpoilEvidenceService $spoil,
    ) {}

    public function outlets(Request $request): JsonResponse
    {
        $this->gate->assert($request, 'view');
        if ($failed = $this->notReady()) return $failed;
        return ApiResponse::ok(['items' => $this->read->outlets($this->gate->outletListScope($request))]);
    }

    public function opnames(Request $request): JsonResponse
    {
        $this->gate->assert($request, 'view');
        $data = $request->validate([
            'outlet_id' => self::ID,
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $outlet = $this->gate->outlet($request, $data['outlet_id']);
        if ($failed = $this->notReady()) return $failed;
        if (\Carbon\CarbonImmutable::parse($data['from'])->diffInDays(\Carbon\CarbonImmutable::parse($data['to'])) > 62) {
            return ApiResponse::error('Rentang filter opname maksimum 62 hari.', 'I08_RANGE_TOO_WIDE', 422);
        }
        return ApiResponse::ok(['items' => $this->read->opnames($outlet, $data['from'], $data['to'])]);
    }

    public function preview(Request $request): JsonResponse
    {
        $this->gate->assert($request, 'view');
        $data = $request->validate(['outlet_id' => self::ID, 'stock_opname_id' => self::ID]);
        $outlet = $this->gate->outlet($request, $data['outlet_id']);
        if ($failed = $this->notReady()) return $failed;
        return ApiResponse::ok($this->read->preview($outlet, $data['stock_opname_id']));
    }

    public function registerSpoil(Request $request): JsonResponse
    {
        $this->gate->assert($request, 'create');
        $data = $request->validate([
            'outlet_id' => self::ID, 'stock_opname_id' => self::ID,
            'sku_id' => self::ID, 'business_date' => ['required', 'date_format:Y-m-d'],
            'quantity_base' => ['required', 'string', 'regex:/^(?:0|[1-9][0-9]*)(?:\.[0-9]{1,8})?$/D'],
            'source_key' => ['required', 'string', 'min:4', 'max:120'],
            'source_note' => ['nullable', 'string', 'max:300'],
        ]);
        $outlet = $this->gate->outlet($request, $data['outlet_id']);
        if ($failed = $this->notReady()) return $failed;
        return ApiResponse::ok($this->spoil->register($outlet, $data['stock_opname_id'], $data,
            (string) $request->user()->id));
    }

    public function cancelSpoil(Request $request, string $evidenceId): JsonResponse
    {
        $this->gate->assert($request, 'delete');
        $data = $request->validate([
            'outlet_id' => self::ID, 'reason' => ['required', 'string', 'min:6', 'max:300'],
        ]);
        if (! preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/Di', $evidenceId)) abort(404);
        $outlet = $this->gate->outlet($request, $data['outlet_id']);
        if ($failed = $this->notReady()) return $failed;
        return ApiResponse::ok($this->spoil->cancel($outlet, $evidenceId, $data['reason'],
            (string) $request->user()->id));
    }

    private function notReady(): ?JsonResponse
    {
        try { $this->read->assertReady(); }
        catch (RuntimeException $e) {
            return ApiResponse::error('Migrasi I08 atau prerequisite belum tersedia.', 'V10_I08_PREREQUISITE_MISSING', 503);
        }
        return null;
    }
}
