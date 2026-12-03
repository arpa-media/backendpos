<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Cogs\V10;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Cogs\V10\I13HppValuationGate;
use App\Services\Cogs\V10\I13HppValuationReadService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class I13HppValuationController extends Controller
{
    private const ID = ['required', 'string', 'size:26', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/Di'];

    public function __construct(
        private readonly I13HppValuationGate $gate,
        private readonly I13HppValuationReadService $read,
    ) {}

    public function outlets(Request $request): JsonResponse
    {
        $this->gate->assert($request);
        if ($error = $this->notReady()) return $error;
        return ApiResponse::ok(['items' => $this->read->outlets($this->gate->outletListScope($request))]);
    }

    public function preview(Request $request): JsonResponse
    {
        $this->gate->assert($request);
        $input = $request->validate([
            'outlet_id' => self::ID, 'from' => ['required','date_format:Y-m-d'],
            'to' => ['required','date_format:Y-m-d','after_or_equal:from'],
            'part' => ['sometimes','integer','min:1','max:9'],
            'expected_range_anchor_fingerprint' => ['sometimes','string','regex:/^[a-f0-9]{64}$/D'],
        ]);
        $outlet = $this->gate->outlet($request, $input['outlet_id']);
        if ($error = $this->notReady()) return $error;
        try {
            $result = $this->read->preview($outlet, $input['from'], $input['to'], (int) ($input['part'] ?? 1));
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['range' => [$e->getMessage()]]);
        } catch (RuntimeException $e) {
            return ApiResponse::error('Valuasi canonical tidak lengkap atau fingerprint berubah. Load ulang/audit sumber.',
                'I13_SOURCE_UNAVAILABLE', 503);
        }
        if (!empty($input['expected_range_anchor_fingerprint']) &&
            !hash_equals($result['range_anchor_fingerprint'], $input['expected_range_anchor_fingerprint'])) {
            return ApiResponse::error('Anchor opname/Par Stock berubah. Load seluruh periode ulang.', 'I13_STALE_RANGE', 409);
        }
        return ApiResponse::ok($result);
    }

    public function sources(Request $request): JsonResponse
    {
        $this->gate->assert($request);
        $input = $request->validate([
            'outlet_id' => self::ID, 'stock_opname_id' => self::ID, 'sku_id' => self::ID,
            'expected_source_fingerprint' => ['required','string','regex:/^[a-f0-9]{64}$/D'],
        ]);
        $outlet = $this->gate->outlet($request, $input['outlet_id']);
        if ($error = $this->notReady()) return $error;
        try {
            return ApiResponse::ok($this->read->sources($outlet, $input['stock_opname_id'],
                $input['sku_id'], $input['expected_source_fingerprint']));
        } catch (DomainException $e) {
            return ApiResponse::error('Sumber telah berubah. Lakukan Load ulang.', $e->getMessage(), 409);
        } catch (RuntimeException) {
            return ApiResponse::error('Detail valuation belum dapat dibaca.', 'I13_DETAIL_UNAVAILABLE', 503);
        }
    }

    private function notReady(): ?JsonResponse
    {
        try { $this->read->assertReady(); }
        catch (RuntimeException) {
            return ApiResponse::error('Prasyarat ERP V10 I01–I12 belum lengkap.', 'I13_PREREQUISITE_MISSING', 503);
        }
        return null;
    }
}
