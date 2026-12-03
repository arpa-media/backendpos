<?php
namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\V10I19OutletLedgerService;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class V10I19GeneralLedgerOutletController extends Controller
{
    public function __construct(private readonly V10I19OutletLedgerService $ledger) {}

    public function summary(Request $request)
    {
        try { return ApiResponse::ok($this->ledger->summary($request)); }
        catch (InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(), 'GL_I19_INVALID_SCOPE', 422); }
    }

    public function detail(Request $request)
    {
        try { return ApiResponse::ok($this->ledger->detail($request)); }
        catch (InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(), 'GL_I19_INVALID_SCOPE', 422); }
    }
}
