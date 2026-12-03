<?php

namespace App\Http\Controllers\Api\V1\Backoffice;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\Backoffice\V17ChamberAccessService;
use Illuminate\Http\Request;

final class V17ChamberAccessController extends Controller
{
    public function __construct(private readonly V17ChamberAccessService $service) {}

    public function catalog(Request $request)
    {
        return ApiResponse::ok($this->service->catalog($request->user()), 'V17 chamber access catalog');
    }

    public function users(Request $request)
    {
        $query = $request->validate(['q'=>['required','string','min:2','max:100']]);
        return ApiResponse::ok($this->service->searchUsers($request->user(),$query['q']),'OK');
    }

    public function show(Request $request,string $userId)
    {
        return ApiResponse::ok($this->service->userCompanies($request->user(), User::query()->findOrFail($userId)),'OK');
    }

    public function save(Request $request,string $userId,string $companyCode)
    {
        $validated = $request->validate([
            'is_active'=>['required','boolean'],
            'effective_from'=>['nullable','date_format:Y-m-d'],
            'effective_to'=>['nullable','date_format:Y-m-d','after_or_equal:effective_from'],
            'chambers'=>['present','array','max:7'],
            'chambers.*.code'=>['required','string','distinct','max:32'],
            'chambers.*.access_level_code'=>['nullable','string','max:40'],
        ]);
        return ApiResponse::ok($this->service->saveCompany(
            $request->user(), User::query()->findOrFail($userId),
            strtoupper($companyCode), $validated,
        ),'Company/chamber assignment saved');
    }
}
