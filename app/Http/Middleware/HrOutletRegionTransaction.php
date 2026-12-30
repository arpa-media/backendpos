<?php

namespace App\Http\Middleware;

use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\HumanResource\HrRegionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Region-only validation on existing outlet create/update routes.
 * Existing outlet rules stay in their controller. Hold the region row lock
 * until the outlet write commits; I03 handles DB::afterCommit separately. */
final class HrOutletRegionTransaction
{
    public function handle(Request $request, Closure $next)
    {
        if (!array_key_exists('region_id', $request->all())) return $next($request);

        // Empty selections clear the relation. Omitted fields above preserve it.
        $value = $request->input('region_id');
        if (is_string($value) && trim($value) === '') {
            $request->merge(['region_id' => null]);
        }

        $validator = Validator::make($request->all(), [
            'region_id' => ['bail', 'sometimes', 'nullable', 'string', 'max:26'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::error('Data wilayah tidak valid.', 'VALIDATION_ERROR', 422, $validator->errors()->toArray());
        }

        $region = $request->input('region_id');
        if ($region === null) return $next($request);

        return DB::transaction(function () use ($request, $next, $region) {
            $routeId = $request->route('id');
            $outletId = is_string($routeId) && $routeId !== '' ? $routeId : null;
            $message = app(HrRegionService::class)->validateOutletAssignment($region, $outletId);
            if ($message !== null) {
                return ApiResponse::error('Data wilayah tidak valid.', 'VALIDATION_ERROR', 422, ['region_id' => [$message]]);
            }
            return $next($request);
        }, 3);
    }
}
