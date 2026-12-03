<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF13WorksheetService;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class FinanceF13WorksheetController extends Controller
{
    public function __construct(private readonly FinanceF13WorksheetService $worksheets) {}

    public function options(): mixed
    {
        return ApiResponse::ok($this->worksheets->options());
    }

    public function profitLoss(Request $request): mixed
    {
        $filters=$request->validate([
            'scope'=>['nullable','string','max:80'], 'marking'=>['nullable','in:ALL,MARKING,UNMARKING'],
            'date_basis'=>['nullable','in:JOURNAL,BUSINESS'],
            'date_from'=>['required','date_format:Y-m-d'],
            'date_to'=>['required','date_format:Y-m-d','after_or_equal:date_from'],
            'compare_from'=>['required','date_format:Y-m-d'],
            'compare_to'=>['required','date_format:Y-m-d','after_or_equal:compare_from'],
        ]);
        return $this->report('profit-loss',$filters);
    }

    public function balanceSheet(Request $request): mixed
    {
        $filters=$request->validate([
            'scope'=>['nullable','string','max:80'], 'marking'=>['nullable','in:ALL,MARKING,UNMARKING'],
            'as_of'=>['required','date_format:Y-m-d'],
            'compare_as_of'=>['required','date_format:Y-m-d'],
        ]);
        return $this->report('balance-sheet',$filters);
    }

    public function cashFlow(Request $request): mixed
    {
        $filters=$request->validate([
            'scope'=>['nullable','string','max:80'], 'marking'=>['nullable','in:ALL,MARKING,UNMARKING'],
            'date_from'=>['required','date_format:Y-m-d'],
            'date_to'=>['required','date_format:Y-m-d','after_or_equal:date_from'],
            'compare_from'=>['required','date_format:Y-m-d'],
            'compare_to'=>['required','date_format:Y-m-d','after_or_equal:compare_from'],
        ]);
        return $this->report('cash-flow',$filters);
    }

    private function report(string $kind,array $filters): mixed
    {
        try {
            return ApiResponse::ok($this->worksheets->report($kind,$filters));
        } catch (InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(),'F13_WORKSHEET_GUARD',422);
        }
    }
}
