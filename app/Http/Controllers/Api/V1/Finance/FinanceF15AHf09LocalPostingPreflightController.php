<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF15AHf09LocalPostingPreflightService;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

/** GP VIEW-only preview. POST/REOPEN continue through the original guarded routes. */
final class FinanceF15AHf09LocalPostingPreflightController extends Controller
{
    public function __construct(private readonly FinanceF15AHf09LocalPostingPreflightService $service) {}

    public function __invoke(Request $request, string $id): mixed
    {
        $data = $request->validate([
            'action' => ['required', 'in:post,reverse'],
            'journal_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        try {
            return ApiResponse::ok($this->service->inspect($id, $data['action'], $data['journal_date'] ?? null))
                ->header('Cache-Control', 'no-store');
        } catch (InvalidArgumentException $error) {
            return ApiResponse::error($error->getMessage(), 'F15A_HF09_BAD_PREVIEW', 422);
        } catch (Throwable $error) {
            report($error);
            return ApiResponse::error('Preflight gagal; periksa log backend.', 'F15A_HF09_PREFLIGHT_FAILED', 503);
        }
    }
}
