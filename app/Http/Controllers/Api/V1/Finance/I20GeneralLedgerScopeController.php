<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpV11\I20GeneralLedgerScopeService;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class I20GeneralLedgerScopeController extends Controller
{
    public function __construct(private readonly I20GeneralLedgerScopeService $service) {}

    public function summary(Request $request)
    {
        try { return ApiResponse::ok($this->service->summary($request)); }
        catch (InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(), 'ERP_V11_I20_INVALID_SCOPE', 422); }
    }

    public function detail(Request $request)
    {
        try { return ApiResponse::ok($this->service->detail($request)); }
        catch (InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(), 'ERP_V11_I20_INVALID_SCOPE', 422); }
    }
}
