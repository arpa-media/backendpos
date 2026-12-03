<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\Finance\FinanceGeneralPostingService;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\OutletScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

final class FinanceGeneralPostingController extends Controller
{
    public function __construct(private readonly FinanceGeneralPostingService $service) {}
    // F04-HF02: Finance VIEW is global across PT. Do not reuse the
    // outlet-scope mutation gate for authorized read-only endpoints.
    // The existing route middleware enforces finance.general_posting.view.
    public function options(Request $r)
    {
        [, $canMutateCorporate] = $this->scope($r);
        $options = $this->service->options($this->financeReadOutletIds(), $canMutateCorporate);
        $options['can_view_all_companies'] = true;
        return ApiResponse::ok($options);
    }

    public function index(Request $r)
    {
        $f=$r->validate(['q'=>['nullable','string','max:120'],'company_code'=>['nullable','string','max:16'],'outlet_id'=>['nullable','string','size:26'],'status'=>['nullable','string','max:20'],'source_code'=>['nullable','string','max:40'],'date_from'=>['nullable','date_format:Y-m-d'],'date_to'=>['nullable','date_format:Y-m-d','after_or_equal:date_from'],'page'=>['nullable','integer','min:1'],'per_page'=>['nullable','integer','min:10','max:100']]);
        return ApiResponse::ok($this->service->paginate($f, $this->financeReadOutletIds(), true));
    }

    public function controlSummary(Request $r)
    {
        return ApiResponse::ok($this->service->controlSummary($this->financeReadOutletIds(), true));
    }
    public function reconcileHistorical(Request $r)
    {
        $d=$r->validate(['limit'=>['nullable','integer','min:1','max:2000']]);
        try{
            $limit=(int)($d['limit']??500);
            $exit=Artisan::call('erp-v5:finance-unified-posting-f04-reconcile',['--limit'=>$limit]);
            $output=trim(Artisan::output());
            [$ids,$corp]=$this->scope($r);
            $control=$this->service->controlSummary($ids,$corp);
            $data=['exit_code'=>$exit,'output'=>mb_substr($output,0,12000),'control'=>$control];
            if($exit!==0){
                return ApiResponse::error(
                    $output!==''?$output:'Reconcile Historical GL belum selesai.',
                    'GENERAL_POSTING_RECONCILE_FAILED',
                    422,
                    [],
                    $data
                );
            }
            $remaining=(int)($control['orphan_gl_journals']??0);
            $message=$remaining===0
                ?'Reconcile Historical GL selesai. Seluruh journal effective dalam scope sudah memiliki lineage General Posting.'
                :"Reconcile batch selesai. Masih ada {$remaining} journal GL yang perlu direconcile. Jalankan kembali bila batch limit tercapai.";
            return ApiResponse::ok($data,$message);
        }catch(Throwable $e){
            return ApiResponse::error($e->getMessage(),'GENERAL_POSTING_RECONCILE_FAILED',422);
        }
    }
    public function show(Request $r,string $id){return $this->guard(function()use($id){return ApiResponse::ok($this->service->show($id));});}
    public function store(Request $r){return $this->persist($r);}
    public function update(Request $r,string $id){return $this->persist($r,$id);}
    public function refresh(Request $r,string $id){return $this->guard(function()use($r,$id){$this->assertRecordScope($r,$id);$this->service->refresh($id,$r->user()?->id);return ApiResponse::ok(['id'=>$id],'General Posting direfresh.');});}
    public function preview(Request $r,string $id){return $this->guard(function()use($id){return ApiResponse::ok($this->service->previewOne($id),'Preview General Posting berhasil.');});}
    // S02-HF03: route auth:sanctum + permission_or_snapshot controls who can
    // POST/UNPOST. GP is a Finance PT-level journal (outlet_id can be NULL),
    // so the unrelated outlet_scope_can_adjust flag must not veto the action.
    // Writer preflight, period, source, fingerprint and atomic GL checks remain.
    public function post(Request $r,string $id){$d=$r->validate(['expected_fingerprint'=>['nullable','string','size:64']]);return $this->guard(function()use($r,$id,$d){return ApiResponse::ok($this->service->postOne($id,$r->user()?->id,$d['expected_fingerprint']??null),'General Posting berhasil diposting.');});}
    public function reopen(Request $r,string $id){$d=$r->validate(['reason'=>['required','string','max:2000'],'journal_date'=>['nullable','date_format:Y-m-d']]);return $this->guard(function()use($r,$id,$d){$this->service->reopen($id,$d['reason'],$r->user()?->id,$d['journal_date']??null);return ApiResponse::ok(['id'=>$id],'General Posting direopen melalui reversal journal.');});}
    public function correct(Request $r,string $id){$d=$r->validate(['reason'=>['required','string','min:10','max:2000'],'expected_fingerprint'=>['nullable','string','size:64'],'business_date'=>['nullable','date_format:Y-m-d'],'journal_date'=>['nullable','date_format:Y-m-d'],'reference_no'=>['nullable','string','max:120'],'description'=>['nullable','string','max:5000'],'lines'=>['required','array','min:2'],'lines.*.account_id'=>['required','string','size:26','exists:finance_chart_of_accounts,id'],'lines.*.description'=>['nullable','string','max:2000'],'lines.*.debit'=>['nullable','numeric','min:0'],'lines.*.credit'=>['nullable','numeric','min:0']]);return $this->guard(function()use($r,$id,$d){$this->assertRecordScope($r,$id);$this->service->correctDraft($id,$d,$r->user()?->id);return ApiResponse::ok($this->service->show($id),'Koreksi General Posting tersimpan. Repost untuk membentuk journal version baru.');});}
    public function destroy(Request $r,string $id){return $this->guard(function()use($r,$id){$this->assertRecordScope($r,$id);$this->service->destroyDraft($id);return ApiResponse::ok(['id'=>$id],'General Posting dihentikan.');});}
    private function persist(Request $r,?string $id=null){$d=$r->validate(['source_key'=>['nullable','string','max:150'],'source_code'=>['required','string','max:40'],'reference_no'=>['nullable','string','max:120'],'company_code'=>['required_without:outlet_id','nullable','string','max:16'],'outlet_id'=>['nullable','string','size:26','exists:outlets,id'],'marking'=>['required','in:MARKING,UNMARKING'],'template_id'=>['required','string','size:26','exists:finance_posting_templates,id'],'business_date'=>['required','date_format:Y-m-d'],'journal_date'=>['nullable','date_format:Y-m-d'],'description'=>['required','string','max:5000'],'amount'=>['required','numeric','min:0.01'],'subtotal'=>['nullable','numeric'],'tax'=>['nullable','numeric'],'discount'=>['nullable','numeric'],'rounding'=>['nullable','numeric'],'mdr'=>['nullable','numeric'],'admin_fee'=>['nullable','numeric'],'payable'=>['nullable','numeric'],'metadata'=>['nullable','array']]);return $this->guard(function()use($r,$d,$id){$this->assertPayloadScope($r,$d['outlet_id']??null);$rowId=$this->service->save($d,$r->user()?->id,$id);return ApiResponse::ok(['id'=>$rowId],$id?'General Posting diperbarui.':'General Posting dibuat.',$id?200:201);});}
    private function assertRecordScope(Request $r,string $id):void{$row=$this->service->show($id);$this->assertRowScope($r,$row);}
    private function assertRowScope(Request $r,array $row):void{$this->assertPayloadScope($r,$row['outlet_id']??null);}
    private function assertPayloadScope(Request $r,?string $outletId):void{[$ids,$corporate]=$this->scope($r);if($outletId!==null&&$outletId!==''&&!in_array($outletId,$ids,true))throw new InvalidArgumentException('Outlet di luar scope akses Finance user.');if(($outletId===null||$outletId==='')&&!$corporate)throw new InvalidArgumentException('User tidak memiliki akses posting scope PT/corporate.');}
    private function financeReadOutletIds(): array
    {
        // Include active and historical outlets, including APB warehouse IDs.
        // A NULL outlet (PT-level draft) is added by the existing service when
        // its read-only $canCorporate argument is true.
        return DB::table('outlets')->pluck('id')->map(static fn ($id) => (string) $id)
            ->filter(static fn (string $id) => $id !== '')->values()->all();
    }
    private function guard(callable $cb){try{return $cb();}catch(InvalidArgumentException|\LogicException $e){return ApiResponse::error($e->getMessage(),'GENERAL_POSTING_FAILED',422);}}
    private function scope(Request $r):array{$s=BackofficeOutletScope::resolve($r,FinanceOutletFilter::FILTER_ALL,false);$ids=array_values(array_filter(array_map('strval',$s['outlet_ids']??[])));$can=(bool)$r->attributes->get('outlet_scope_can_adjust',false);return[$ids,$can&&!OutletScope::isLocked($r)];}
}
