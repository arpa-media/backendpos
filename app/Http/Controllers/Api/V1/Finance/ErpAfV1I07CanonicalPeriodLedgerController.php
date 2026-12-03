<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpV11\ErpAfV1I07CanonicalPeriodLedgerService;
use Illuminate\Http\Request;

/** Existing finance.general_ledger.view authorization is enforced by the route. */
final class ErpAfV1I07CanonicalPeriodLedgerController extends Controller
{
    public function __construct(private readonly ErpAfV1I07CanonicalPeriodLedgerService $ledger) {}

    public function index(Request $request)
    {
        return ApiResponse::ok($this->ledger->report($request));
    }
}
