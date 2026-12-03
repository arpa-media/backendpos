<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF14TrialBalanceService;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class FinanceF14TrialBalanceController extends Controller
{
    public function __construct(private readonly FinanceF14TrialBalanceService $service) {}

    public function index(Request $request): mixed
    {
        $filters=$request->validate([
            'scope'=>['nullable','string','max:80'],
            'marking'=>['nullable','in:ALL,MARKING,UNMARKING'],
            'date_from'=>['required','date_format:Y-m-d'],
            'date_to'=>['required','date_format:Y-m-d','after_or_equal:date_from'],
        ]);
        try { return ApiResponse::ok($this->service->report($filters)); }
        catch(InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(),'F14_TRIAL_BALANCE_GUARD',422);
        }
    }
}
