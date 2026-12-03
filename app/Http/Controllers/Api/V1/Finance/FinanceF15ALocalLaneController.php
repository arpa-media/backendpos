<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF15ALocalGpWriterService;

/** Existing finance.general_posting.view is the only permission needed for status. */
final class FinanceF15ALocalLaneController extends Controller
{
    public function __invoke(FinanceF15ALocalGpWriterService $service): mixed
    {
        return ApiResponse::ok($service->laneStatus());
    }
}
