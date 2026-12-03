<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\ErpV11\I12SettlementService;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class I12BankSettlementController extends Controller
{
    public function __construct(private readonly I12SettlementService $service) {}

    private function outlets(Request $request): array
    {
        $resolved = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        return array_values(array_filter(array_map('strval',$resolved['outlet_ids']??[])));
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'company_code'=>['nullable','in:BKJB,MDMF,APB'],
            'outlet_id'=>['nullable','string','size:26'],
            'marking'=>['nullable','in:MARKING,UNMARKING'],
            'date_from'=>['nullable','date_format:Y-m-d'],
            'date_to'=>['nullable','date_format:Y-m-d','after_or_equal:date_from'],
        ]);
    }

    private function input(Request $request, bool $withProof): array
    {
        $rules = [
            'items'=>['required','array','min:1','max:40'],
            'items.*.allocation_id'=>['required','string','size:26','distinct'],
            'items.*.amount'=>['required','numeric','gt:0','decimal:0,2'],
            'settlement_date'=>['required','date_format:Y-m-d'],
            'bank_amount'=>['nullable','numeric','min:0','decimal:0,2'],
            'mdr_amount'=>['nullable','numeric','min:0','decimal:0,2'],
            'admin_amount'=>['nullable','numeric','min:0','decimal:0,2'],
            'bank_reference'=>['nullable','string','max:140'],
            'note'=>['nullable','string','max:2000'],
        ];
        if ($withProof) $rules['attachment']=['nullable','file','mimes:pdf,jpg,jpeg,png','max:5120'];
        return $request->validate($rules);
    }

    private function handle(callable $callback)
    {
        try { return ApiResponse::ok($callback()); }
        catch (InvalidArgumentException $e) { return ApiResponse::error($e->getMessage(),'ERP_V11_I12_VALIDATION',422); }
    }

    public function sources(Request $request)
    {
        $filters=$this->filters($request);
        return $this->handle(fn()=>['items'=>$this->service->sources($this->outlets($request),$filters)]);
    }

    public function batches(Request $request)
    {
        $filters=$this->filters($request);
        return $this->handle(fn()=>['items'=>$this->service->batches($this->outlets($request),$filters)]);
    }

    public function show(Request $request,string $id)
    {
        return $this->handle(fn()=> $this->service->details($id,$this->outlets($request)));
    }

    public function preview(Request $request)
    {
        $data=$this->input($request,false);
        return $this->handle(fn()=> $this->service->preview($data,$this->outlets($request)));
    }

    public function stage(Request $request)
    {
        $data=$this->input($request,true);
        return $this->handle(function()use($request,$data){
            $outlets=$this->outlets($request);
            // Preflight scope/mapping BEFORE storing a private bank attachment.
            $this->service->preview($data,$outlets);
            $path=null;
            try {
                if($request->hasFile('attachment')) {
                    $path=$request->file('attachment')->store('finance/erp-v11/i12','local');
                    if(!$path) throw new InvalidArgumentException('Gagal menyimpan bukti bank secara privat.');
                }
                return $this->service->stage($data,$outlets,$request->user()?->id,$path);
            } catch (\Throwable $e) {
                if($path) Storage::disk('local')->delete($path);
                throw $e;
            }
        });
    }

    public function download(Request $request,string $id)
    {
        $record=$this->service->details($id,$this->outlets($request));
        $path=(string)($record['batch']['attachment_path']??'');
        if($path===''||!Storage::disk('local')->exists($path)) {
            throw ValidationException::withMessages(['attachment'=>['Bukti transfer tidak tersedia.']]);
        }
        // Never expose a public URL: authorization is checked for every download.
        return Storage::disk('local')->download($path, 'settlement-'.$id.'.'.pathinfo($path, PATHINFO_EXTENSION));
    }
}
