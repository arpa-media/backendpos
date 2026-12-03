<?php

declare(strict_types=1);
namespace App\Http\Controllers\Api\V1\Cogs\V10;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Cogs\V10\I07ItemSoldGate;
use App\Services\Cogs\V10\I07ItemSoldReadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** I07 read-only endpoints. Never replay, rebuild, mutate inventory or post HPP. */
final class I07ItemSoldController extends Controller
{
    private const OUTLET = ['required', 'string', 'size:26', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/Di'];

    public function __construct(private readonly I07ItemSoldGate $gate,
        private readonly I07ItemSoldReadService $read) {}

    public function outlets(Request $request): JsonResponse
    {
        $this->gate->assertView($request);
        return ApiResponse::ok(['items' => $this->gate->authorizedOutlets($request, $this->read)]);
    }

    public function byProduct(Request $request): JsonResponse
    {
        $this->gate->assertView($request);
        $data = $this->filters($request);
        $outlet = $this->gate->outlet($request, $data['outlet_id'], $this->read);
        if ($unready = $this->readinessError()) return $unready;
        $record = $this->read->outlets($outlet)[0];
        return ApiResponse::ok($this->read->byProduct($outlet, $data['date'], $record['timezone'],
            (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 30), trim((string) ($data['q'] ?? ''))));
    }

    public function bySku(Request $request): JsonResponse
    {
        $this->gate->assertView($request);
        $data = $this->filters($request);
        $outlet = $this->gate->outlet($request, $data['outlet_id'], $this->read);
        if ($unready = $this->readinessError()) return $unready;
        $record = $this->read->outlets($outlet)[0];
        return ApiResponse::ok($this->read->bySku($outlet, $data['date'], $record['timezone'],
            (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 30), trim((string) ($data['q'] ?? ''))));
    }

    public function exceptions(Request $request): JsonResponse
    {
        $this->gate->assertView($request);
        $data = $request->validate([
            'outlet_id' => self::OUTLET, 'date' => ['required', 'date_format:Y-m-d'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $outlet = $this->gate->outlet($request, $data['outlet_id'], $this->read);
        if ($unready = $this->readinessError()) return $unready;
        return ApiResponse::ok(['items' => $this->read->exceptions($outlet, $data['date'], (int) ($data['limit'] ?? 30))]);
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'outlet_id' => self::OUTLET, 'date' => ['required', 'date_format:Y-m-d'],
            'q' => ['nullable', 'string', 'max:120'], 'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
    }

    private function readinessError(): ?JsonResponse
    {
        try { $this->read->assertReady(); }
        catch (RuntimeException $e) {
            return ApiResponse::error('Migrasi I06 belum lengkap. Jalankan migrasi sebelum membuka Item Sold.',
                'V10_I07_PREREQUISITE_MISSING', 503);
        }
        return null;
    }
}
