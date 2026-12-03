<?php

namespace App\Http\Controllers\Api\V1\Backoffice;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\Backoffice\V17ExecutiveHierarchyService;
use Illuminate\Http\Request;

final class V17ExecutiveHierarchyController extends Controller
{
    public function __construct(private readonly V17ExecutiveHierarchyService $service) {}

    public function index(Request $request)
    {
        return ApiResponse::ok($this->service->overview($request->user()));
    }

    public function eligible(Request $request)
    {
        $params=$request->validate([
            'company_code'=>['required','in:BKJB,MDMF'],
            'chamber_code'=>['required','in:OPERASIONAL,HUMAN_RESOURCE,FINANCE,GENERAL_AFFAIR,PURCHASING,BRAND,EXECUTIVE'],
            'q'=>['required','string','min:2','max:100'],
        ]);
        return ApiResponse::ok($this->service->eligibleUsers(
            $request->user(), $params['company_code'],$params['chamber_code'],$params['q']
        ));
    }

    public function ceo(Request $request,string $companyCode)
    {
        $payload=$request->validate(['user_id'=>['present','nullable','ulid','exists:users,id']]);
        return ApiResponse::ok($this->service->assign($request->user(),strtoupper($companyCode),null,$payload['user_id']));
    }

    public function chamber(Request $request,string $companyCode,string $chamberCode)
    {
        $payload=$request->validate(['user_id'=>['present','nullable','ulid','exists:users,id']]);
        return ApiResponse::ok($this->service->assign($request->user(),strtoupper($companyCode),strtoupper($chamberCode),$payload['user_id']));
    }
}
