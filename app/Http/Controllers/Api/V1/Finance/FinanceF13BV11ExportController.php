<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF13BV11WorksheetExportService;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class FinanceF13BV11ExportController extends Controller
{
    public function __construct(private readonly FinanceF13BV11WorksheetExportService $exports) {}

    public function download(Request $request,string $kind): mixed
    {
        if(!in_array($kind,['profit-loss','balance-sheet','cash-flow'],true)) abort(404);
        $common=['scope'=>['nullable','string','max:80'],
            'marking'=>['nullable','in:ALL,MARKING,UNMARKING']];
        $range=['date_from'=>['required','date_format:Y-m-d'],
            'date_to'=>['required','date_format:Y-m-d','after_or_equal:date_from'],
            'compare_from'=>['required','date_format:Y-m-d'],
            'compare_to'=>['required','date_format:Y-m-d','after_or_equal:compare_from']];
        $dates=$kind==='balance-sheet'?[
            'as_of'=>['required','date_format:Y-m-d'],
            'compare_as_of'=>['required','date_format:Y-m-d']]:$range;
        $extra=$kind==='profit-loss'?['date_basis'=>['nullable','in:JOURNAL,BUSINESS']]:[];
        $filters=$request->validate($common+$dates+$extra);
        try { $result=$this->exports->export($kind,$filters); }
        catch(InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(),'F13B_EXPORT_GUARD',422); }
        return response()->download($result['path'],$result['filename'],[
            'Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control'=>'private, no-store, max-age=0',
            'X-ERP-Finance-Source'=>'PT_V11_POSTED_ONLY',
            'X-ERP-Finance-Certified'=>'false',
        ])->deleteFileAfterSend(true);
    }
}
