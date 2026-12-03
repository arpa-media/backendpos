<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Cogs\V10;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Cogs\V10\I09AllocationGate;
use App\Services\Cogs\V10\I09AllocationReadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** ERP V10 I09: GET-only preview; does not persist HPP allocation. */
final class I09HppAllocationController extends Controller
{
    private const ULID = ['required', 'string', 'size:26', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/Di'];

    public function __construct(private readonly I09AllocationGate $gate,
        private readonly I09AllocationReadService $read) {}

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
        $outlet = $this->gate->outlet($request, $data['outlet_id']);
        if ($err = $this->notReady()) return $err;
        if (\Carbon\CarbonImmutable::parse($data['from'])->diffInDays(\Carbon\CarbonImmutable::parse($data['to'])) > 62) {
            return ApiResponse::error('Maksimum rentang 62 hari.', 'I09_RANGE_TOO_WIDE', 422);
        }
        return ApiResponse::ok(['items' => $this->read->opnames($outlet, $data['from'], $data['to'])]);
    }

    public function preview(Request $request): JsonResponse
    {
        $this->gate->assert($request);
        $data = $request->validate([
            'outlet_id' => self::ULID, 'stock_opname_id' => self::ULID,
            'page' => ['sometimes', 'integer', 'min:1', 'max:5000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'expected_source_fingerprint' => ['sometimes', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        $outlet = $this->gate->outlet($request, $data['outlet_id']);
        if ($err = $this->notReady()) return $err;
        $result = $this->read->preview($outlet, $data['stock_opname_id'],
            (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 30));
        if (! empty($data['expected_source_fingerprint']) && ! hash_equals($result['source_fingerprint'], $data['expected_source_fingerprint'])) {
            return ApiResponse::error('Sumber Stock Variance sudah berubah. Muat ulang data dan audit kembali.',
                'I09_STALE_SOURCE_FINGERPRINT', 409);
        }
        return ApiResponse::ok($result);
    }

    private function notReady(): ?JsonResponse
    {
        try { $this->read->assertReady(); }
        catch (RuntimeException) {
            return ApiResponse::error('Migrasi I01–I09 belum lengkap.', 'I09_PREREQUISITE_MISSING', 503);
        }
        return null;
    }
}
