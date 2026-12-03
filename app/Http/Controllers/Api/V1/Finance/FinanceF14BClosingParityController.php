<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF14BClosingParityService;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class FinanceF14BClosingParityController extends Controller
{
    public function __construct(private readonly FinanceF14BClosingParityService $service) {}

    public function index(Request $request): mixed
    {
        $filters=$request->validate([
            'company'=>['required','in:ALL,BKJB,MDMF,APB'],
            'date_from'=>['required','date_format:Y-m-d'],
            'date_to'=>['required','date_format:Y-m-d','after_or_equal:date_from'],
            'marking'=>['nullable','in:ALL,MARKING,UNMARKING'],
        ]);
        try { return ApiResponse::ok($this->service->report($filters)); }
        catch(InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(),'F14B_ACCOUNTING_PARITY_GUARD',422);
        }
    }
}
