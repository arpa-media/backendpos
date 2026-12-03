<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF15AHf06I15ReaderCutoverGateService;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;
use Throwable;

/** Additional GET only, strictly local/opt-in, never an active finance reader override. */
final class FinanceF15AHf06I15ReaderGateController extends Controller
{
    public function __construct(private readonly FinanceF15AHf06I15ReaderCutoverGateService $audit) {}

    public function status(): mixed
    {
        return ApiResponse::ok(['contract'=>'ERP-FIX-FINANCE-F15-A-HF06',
            'mode'=>'READ_ONLY','lane'=>$this->audit->httpLane()]);
    }

    public function readiness(Request $request): mixed
    {
        $params=$request->validate([
            'company'=>['required','in:ALL,BKJB,MDMF,APB'],
            'request'=>['nullable','string','size:26'],
            'from'=>['required','date_format:Y-m-d'],
            'to'=>['required','date_format:Y-m-d','after_or_equal:from'],
            'include_parity'=>['nullable','boolean'],
        ]);
        try{
            $this->audit->assertHttpReadAllowed();
            return ApiResponse::ok($this->audit->audit($params));
        }catch(InvalidArgumentException|LogicException $e){
            return ApiResponse::error($e->getMessage(),'HF06_READINESS_NOT_READY',422);
        }catch(Throwable $e){
            report($e);
            return ApiResponse::error('HF06 readiness gagal; lihat log backend.','HF06_READINESS_FAILED',503);
        }
    }
}
