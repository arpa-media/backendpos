<?php

namespace App\Http\Controllers\Api\V1\Backoffice;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Backoffice\V17NavigationSessionService;
use Illuminate\Http\Request;

final class V17NavigationSessionController extends Controller
{
    public function show(Request $request, V17NavigationSessionService $service)
    {
        return ApiResponse::ok($service->context($request->user()), 'V17 navigation session context');
    }

    public function validateSelection(Request $request, V17NavigationSessionService $service)
    {
        $input = $request->validate([
            'unit_code' => ['required', 'string', 'max:24'],
            'company_code' => ['required', 'string', 'max:16'],
            'chamber_code' => ['nullable', 'string', 'max:32'],
        ]);
        return ApiResponse::ok($service->validateSelection($request->user(), $input), 'Selection authorized');
    }
}
