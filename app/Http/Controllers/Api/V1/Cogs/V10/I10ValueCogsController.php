<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Cogs\V10;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Cogs\V10\I10ValueCogsGate;
use App\Services\Cogs\V10\I10ValueCogsReadService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class I10ValueCogsController extends Controller
{
    private const ULID = ['required', 'string', 'size:26', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/Di'];

    public function __construct(
        private readonly I10ValueCogsGate $gate,
        private readonly I10ValueCogsReadService $read,
    ) {}

    public function outlets(Request $request): JsonResponse
    {
        $this->gate->assert($request);
        if ($err = $this->notReady()) return $err;
        return ApiResponse::ok(['items' => $this->read->outlets($this->gate->listScope($request))]);
    }

    public function opnames(Request $request): JsonResponse
    {
        $this->gate->assert($request);
        $data = $request->validate([
            'outlet_id' => self::ULID,
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $id = $this->gate->outlet($request, $data['outlet_id']);
        if (CarbonImmutable::parse($data['from'])->diffInDays(CarbonImmutable::parse($data['to'])) > 62) {
            return ApiResponse::error('Rentang maksimum 62 hari.', 'I10_RANGE_TOO_WIDE', 422);
        }
        if ($err = $this->notReady()) return $err;
        return ApiResponse::ok(['items' => $this->read->opnames($id, $data['from'], $data['to'])]);
    }

    public function preview(Request $request): JsonResponse
    {
        $this->gate->assert($request);
        $data = $request->validate([
            'outlet_id' => self::ULID,
            'stock_opname_id' => self::ULID,
            'page' => ['sometimes', 'integer', 'min:1', 'max:5000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'string', 'max:100'],
            'expected_source_fingerprint' => ['sometimes', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        $outlet = $this->gate->outlet($request, $data['outlet_id']);
        if ($err = $this->notReady()) return $err;
        try {
            $result = $this->read->preview($outlet, $data['stock_opname_id'],
                (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 50), trim((string) ($data['search'] ?? '')));
        } catch (RuntimeException $e) {
            // Safety limit is a hard stop, not an empty or misleading report.
            return ApiResponse::error('Laporan terlalu besar atau source belum siap; lakukan audit/read-model terlebih dahulu.',
                'I10_READ_MODEL_UNAVAILABLE', 503);
        }
        if (! empty($data['expected_source_fingerprint'])
            && ! hash_equals($result['source_fingerprint'], $data['expected_source_fingerprint'])) {
            return ApiResponse::error('Sumber data berubah. Klik Load ulang untuk menghitung ulang.', 'I10_STALE_FINGERPRINT', 409);
        }
        return ApiResponse::ok($result);
    }

    private function notReady(): ?JsonResponse
    {
        try { $this->read->assertReady(); }
        catch (RuntimeException) {
            return ApiResponse::error('Migrasi atau prerequisite ERP V10 I01–I09 belum lengkap.', 'I10_PREREQUISITE_MISSING', 503);
        }
        return null;
    }
}
