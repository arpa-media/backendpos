<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceF15AHf05PtLedgerReaderService;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/** Local read-only candidate. Existing production routes and ACL are unchanged. */
final class FinanceF15AHf05PtReaderController extends Controller
{
    public function __construct(private readonly FinanceF15AHf05PtLedgerReaderService $reader) {}

    public function status(): mixed
    {
        return ApiResponse::ok(['contract'=>'ERP-FIX-FINANCE-F15-A-HF05',
            'mode'=>'READ_ONLY','lane'=>$this->reader->laneStatus()]);
    }

    public function ledger(Request $request): mixed
    {
        $filters=$request->validate([
            'company_code'=>['required','in:BKJB,MDMF,APB,ALL'],
            'outlet_id'=>['nullable','string','size:26'],
            'marking'=>['nullable','in:ALL,MARKING,UNMARKING'],
            'date_basis'=>['nullable','in:BUSINESS,JOURNAL'],
            'date_from'=>['required','date_format:Y-m-d'],
            'date_to'=>['required','date_format:Y-m-d','after_or_equal:date_from'],
            'account_query'=>['nullable','string','max:120'],
        ]);
        return $this->respond(fn()=> $this->reader->ledgerOverview($filters));
    }

    public function gpJournal(Request $request,string $id): mixed
    {
        $data=$request->validate(['company_code'=>['required','in:BKJB,MDMF,APB']]);
        return $this->respond(fn()=> $this->reader->gpJournal($data['company_code'],$id));
    }

    public function statement(Request $request,string $kind): mixed
    {
        if(!in_array($kind,['profit-loss','balance-sheet','cash-flow'],true))abort(404);
        $data=$request->validate([
            'company_code'=>['required','in:BKJB,MDMF,APB'],
            'marking'=>['nullable','in:ALL,MARKING,UNMARKING'],
            'date_basis'=>['nullable','in:BUSINESS,JOURNAL'],
            'date_from'=>['nullable','date_format:Y-m-d'],
            'date_to'=>['nullable','date_format:Y-m-d','after_or_equal:date_from'],
            'compare_from'=>['nullable','date_format:Y-m-d'],
            'compare_to'=>['nullable','date_format:Y-m-d','after_or_equal:compare_from'],
            'as_of'=>['nullable','date_format:Y-m-d'],
            'compare_as_of'=>['nullable','date_format:Y-m-d'],
        ]);
        // Route kind is not a request field. Require both periods explicitly
        // so no missing date can be treated as an accounting zero.
        $needed=$kind==='balance-sheet'?['as_of','compare_as_of']:
            ['date_from','date_to','compare_from','compare_to'];
        foreach($needed as $field){if(!isset($data[$field]))
            return ApiResponse::error('Tanggal pembanding '.$field.' wajib.','HF05_DATE_REQUIRED',422);}
        return $this->respond(fn()=> $this->reader->statement($kind,$data));
    }

    public function profitLoss(Request $request): mixed { return $this->statement($request,'profit-loss'); }
    public function balanceSheet(Request $request): mixed { return $this->statement($request,'balance-sheet'); }
    public function cashFlow(Request $request): mixed { return $this->statement($request,'cash-flow'); }

    public function parity(Request $request): mixed
    {
        $data=$request->validate(['company_code'=>['required','in:BKJB,MDMF,APB'],
            'date_from'=>['required','date_format:Y-m-d'],
            'date_to'=>['required','date_format:Y-m-d','after_or_equal:date_from']]);
        return $this->respond(fn()=> $this->reader->accountingParity(
            $data['company_code'],$data['date_from'],$data['date_to']));
    }

    public function i12Sources(Request $request): mixed
    {
        $data=$request->validate([
            'company_code'=>['required','in:BKJB,MDMF,APB'],
            'outlet_id'=>['nullable','string','size:26'],
            'marking'=>['nullable','in:MARKING,UNMARKING'],
            'date_from'=>['nullable','date_format:Y-m-d'],
            'date_to'=>['nullable','date_format:Y-m-d','after_or_equal:date_from'],
        ]);
        $company=$data['company_code'];unset($data['company_code']);
        return $this->respond(fn()=> $this->reader->settlementCandidates($company,$data));
    }

    public function i17Revenue(Request $request,string $id): mixed
    {
        $data=$request->validate(['company_code'=>['required','in:BKJB,MDMF,APB']]);
        return $this->respond(fn()=> $this->reader->revenueForReclass($data['company_code'],$id));
    }

    private function respond(callable $callback): mixed
    {
        try{return ApiResponse::ok($callback());}
        catch(InvalidArgumentException|LogicException|RuntimeException $error){
            return ApiResponse::error($error->getMessage(),'HF05_PT_READER_NOT_READY',422);
        }
    }
}
