<?php

namespace App\Http\Controllers\Api\V1\Backoffice;

use App\Http\Controllers\Controller;
use App\Services\Backoffice\V17TkjDataScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class V17TkjScopeController extends Controller
{
    public function index(Request $request, V17TkjDataScopeService $scope): JsonResponse
    {
        $input = $request->validate([
            'company_code' => ['required', 'string', 'in:BKJB,MDMF'],
            'chamber_code' => ['required', 'string', 'in:OPERASIONAL,HUMAN_RESOURCE,FINANCE,GENERAL_AFFAIR,PURCHASING,BRAND,EXECUTIVE'],
        ]);
        $user = $request->user();
        $result = $scope->resolve($user, $input['company_code'], $input['chamber_code']);
        return response()->json(['success' => true, 'message' => 'OK', 'data' => [
            'contract' => 'v17.i08',
            'companies' => [
                ['code' => $result['company_code'], 'label' => 'PT '.$result['company_code']],
            ],
            'company_code' => $result['company_code'],
            'chamber_code' => $result['chamber_code'],
            'outlets' => $result['outlets'],
            'all_label' => $result['all_label'],
            'cache_max_age_seconds' => 0,
        ]])->header('Cache-Control', 'no-store, private');
    }
}
