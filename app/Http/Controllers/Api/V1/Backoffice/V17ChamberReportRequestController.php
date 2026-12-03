<?php

namespace App\Http\Controllers\Api\V1\Backoffice;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Backoffice\V17ChamberReportRequestService;
use Illuminate\Http\Request;

final class V17ChamberReportRequestController extends Controller
{
    public function index(Request $request, V17ChamberReportRequestService $service)
    {
        $data = $request->validate([
            'company_code' => ['required', 'string', 'max:16'],
            'chamber_code' => ['required', 'string', 'max:40'],
        ]);
        return ApiResponse::ok($service->list(
            $request->user(), $data['company_code'], $data['chamber_code']
        ), 'Report & Request Chamber');
    }

    public function open(Request $request, V17ChamberReportRequestService $service)
    {
        $data = $request->validate([
            'company_code' => ['required', 'string', 'max:16'],
            'chamber_code' => ['required', 'string', 'max:40'],
            'menu_code' => ['required', 'string', 'max:160'],
        ]);
        return ApiResponse::ok($service->open(
            $request->user(), $data['company_code'], $data['chamber_code'], $data['menu_code']
        ), 'Menu Report & Request authorized for navigation');
    }
}
