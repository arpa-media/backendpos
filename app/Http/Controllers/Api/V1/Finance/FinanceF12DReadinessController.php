<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF12DReadinessService;

final class FinanceF12DReadinessController extends Controller
{
    public function __construct(private readonly FinanceF12DReadinessService $readiness) {}

    public function index()
    {
        // Route already uses Sanctum + existing GP.view permission. No scope
        // mutation and no company restriction for Finance VIEW.
        return ApiResponse::ok($this->readiness->snapshot());
    }
}
