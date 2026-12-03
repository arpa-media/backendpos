<?php
namespace App\Services\Purchasing;

use App\Models\GeneralAffair\Asset;
use App\Models\GeneralAffair\CostingCategory;
use App\Models\GeneralAffair\InventoryItem;
use App\Models\Purchasing\FundRequest;
use App\Models\Purchasing\FundRequestDecision;
use App\Models\User;
use App\Services\Security\ErpFixV1I10MatrixAuthority;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** V18-I07 — additive CEO and GA review; no orders or GL side effects. */
class V18FundRequestGaReviewService
{
    public function __construct(
        private readonly FundRequestService $requests,
        private readonly FundRequestApprovalPolicy $approvalPolicy,
        private readonly PurchasingDocumentScopeService $scope,
    ) {}

    public function visibleRequest(User $actor, string $id): FundRequest
    {
        return $this->requests->visibleQuery($actor)->findOrFail($id);
    }

    /** Authorized CEO/GA reviewers can access only manual approved Asset/Service requests.
     *  This capability is company-wide: assign permissions only to trusted company reviewers.
     */
    public function reviewableRequest(User $actor, string $id): FundRequest
    {
        $request = FundRequest::query()->findOrFail($id);
        if (!$this->applicable($request) || $request->status !== FundRequest::STATUS_APPROVED) abort(404);
        if (!$this->requests->visibleQuery($actor)->whereKey($id)->exists()
            && !(($this->ceo($actor) || $this->ga($actor)) && $this->actorScopeAllows($actor,$request))) abort(404);
        return $request;
    }

    public function queue(User $actor): array
    {
        if (!$this->ceo($actor) && !$this->ga($actor)) return [];
        $results = FundRequest::query()->whereIn('request_type',[FundRequest::TYPE_ASSET,FundRequest::TYPE_SERVICE])
            ->where('status',FundRequest::STATUS_APPROVED)->whereNull('source_key')
            ->whereNotNull('source_payload')->latest('approved_at')->limit(100)->get();
        $ids = $results->pluck('id')->all();
        $rows = DB::table('pur_v18_ga_request_reviews')->whereIn('fund_request_id',$ids)->get()->keyBy('fund_request_id');
        return $results->filter(fn($r)=>$this->applicable($r) && $this->actorScopeAllows($actor,$r))->map(function($r) use($actor,$rows){
            $row=$rows[$r->id] ?? null;
            $state=$row->stage ?? ($r->request_type===FundRequest::TYPE_ASSET?'CEO_PENDING':'GA_PENDING');
            $eligible=$this->canReviewStage($actor,$r,$state,$row);
            return $eligible ? [
                'id'=>(string)$r->id,'request_number'=>$r->request_number,'request_type'=>$r->request_type,
                'company_code'=>$r->company_code,'chamber_code'=>$r->chamber_code,
                'stage'=>$state,'request_date'=>$r->request_date?->format('Y-m-d'),
            ] : null;
        })->filter()->values()->all();
    }

    /** Scope reviewer to their assigned outlet's company when outlet assignment exists. */
    private function actorScopeAllows(User $actor, FundRequest $request): bool
    {
        if ($this->admin($actor) && ($this->ceo($actor) || $this->ga($actor))) return true;
        $actor->loadMissing('employee.assignment');
        $outletId=(string)($actor->employee?->assignment?->outlet_id ?: $actor->outlet_id ?: '');
        if ($outletId==='') return false; // No PT assignment: cannot infer cross-PT approval scope.
        $date=$request->request_date?->toDateString() ?: now()->toDateString();
        $actorCompany=strtoupper((string)$this->scope->companyForOutletOrNull($outletId,$date));
        if ($actorCompany==='') return false;
        if ($request->company_code) return $actorCompany===strtoupper((string)$request->company_code);
        return $request->outlet_id ? $actorCompany===strtoupper((string)$this->scope->companyForOutletOrNull((string)$request->outlet_id,$date)) : false;
    }

    private function applicable(FundRequest $r): bool
    {
        return $r->source_key === null
            && (bool) data_get($r->source_payload,'v18_i05_request_only',false)
            && in_array($r->request_type,[FundRequest::TYPE_ASSET,FundRequest::TYPE_SERVICE],true);
    }

    private function admin(User $u): bool { return app(ErpFixV1I10MatrixAuthority::class)->isAdministrator($u); }
    private function ceo(User $u): bool { return app(ErpFixV1I10MatrixAuthority::class)->hasMatrixPermission($u, 'purchasing.fund_request.approve_ceo'); }
    private function ga(User $u): bool
    {
        return app(ErpFixV1I10MatrixAuthority::class)->hasMatrixPermission($u, 'purchasing.fund_request.review_ga');
    }

    private function canReviewStage(User $actor, FundRequest $request, string $stage, ?object $row): bool
    {
        if (!$this->actorScopeAllows($actor,$request)) return false;
        if (in_array((string)$actor->id,array_filter([
            (string)$request->created_by_user_id,(string)$request->submitted_by_user_id,
        ]),true)) return false;
        if ($stage==='CEO_PENDING') return $request->request_type===FundRequest::TYPE_ASSET && $this->ceo($actor);
        if ($stage==='GA_PENDING') return $this->ga($actor)
            && (string)($row?->ceo_approved_by_user_id ?? '') !== (string)$actor->id;
        return false;
    }

    private function allowedOutlets(FundRequest $r): array
    {
        if ($r->outlet_id) return [(string)$r->outlet_id];
        if (!$r->company_code) return [];
        $date=$r->request_date?->toDateString() ?: now()->toDateString();
        return DB::table('outlets')->pluck('id')->filter(fn($id)=>
            strtoupper((string)$this->scope->companyForOutletOrNull((string)$id,$date)) === strtoupper((string)$r->company_code)
        )->map(fn($id)=>(string)$id)->values()->all();
    }

    public function view(User $u,FundRequest $r): array
    {
        if (!$this->applicable($r)) return ['required'=>false];
        $row=DB::table('pur_v18_ga_request_reviews')->where('fund_request_id',$r->id)->first();
        $stage=$row?->stage ?: ($r->request_type === FundRequest::TYPE_ASSET ? 'CEO_PENDING' : 'GA_PENDING');
        $outlets=$this->allowedOutlets($r);
        $assets=$outlets ? Asset::query()->whereIn('outlet_id',$outlets)->orderBy('item_name')->limit(200)->get(['id','asset_code','item_name'])->map(fn($x)=>['id'=>$x->id,'code'=>$x->asset_code,'name'=>$x->item_name])->all() : [];
        $inventory=$outlets ? InventoryItem::query()->whereIn('outlet_id',$outlets)->orderBy('item_name')->limit(200)->get(['id','inventory_code','item_name'])->map(fn($x)=>['id'=>$x->id,'code'=>$x->inventory_code,'name'=>$x->item_name])->all() : [];
        $categories=CostingCategory::query()->where('is_active',true)->orderBy('sort_order')->get(['id','code','name'])->map(fn($x)=>['id'=>$x->id,'code'=>$x->code,'name'=>$x->name])->all();
        return [
            'required'=>true,'request_type'=>$r->request_type,'stage'=>$stage,
            'ceo_approved_at'=>$row?->ceo_approved_at,'ga_reviewed_at'=>$row?->ga_reviewed_at,
            'category_name_snapshot'=>$row?->category_name_snapshot,'costing_category_id'=>$row?->costing_category_id,
            'vendor_name'=>$row?->vendor_name,'unit_price_quote'=>$row?->unit_price_quote,
            'linked_kind'=>$row?->linked_kind,'linked_id'=>$row?->linked_id,'linked_name_snapshot'=>$row?->linked_name_snapshot,
            'review_notes'=>$row?->review_notes,
            'can_approve_ceo'=>$r->status === FundRequest::STATUS_APPROVED && $stage==='CEO_PENDING' && $this->canReviewStage($u,$r,$stage,$row),
            'can_review_ga'=>$r->status === FundRequest::STATUS_APPROVED && $stage==='GA_PENDING' && $this->canReviewStage($u,$r,$stage,$row),
            'options'=>['categories'=>$categories,'assets'=>$assets,'inventory'=>$inventory],
        ];
    }

    /** @param array<string,mixed> $payload */
    public function decide(User $actor,string $id,string $step,array $payload): array
    {
        $step=strtoupper($step);
        $action=strtoupper((string)$payload['action']);
        $key=(string)$payload['idempotency_key'];
        if (!in_array($step,['CEO','GA'],true) || !in_array($action,['APPROVE','REJECT'],true)) abort(422,'Aksi tidak valid.');
        return DB::transaction(function()use($actor,$id,$step,$action,$key,$payload):array{
            $this->reviewableRequest($actor,$id);
            $request=FundRequest::query()->lockForUpdate()->findOrFail($id);
            if (!$this->applicable($request) || $request->status!==FundRequest::STATUS_APPROVED) throw new ConflictHttpException('Review hanya untuk request V18 Aktiva/Service setelah Approval Chamber.');
            if ($request->purchaseOrder()->exists() || $request->serviceOrder()->exists()) throw new ConflictHttpException('Order telah dibuat, review tidak boleh diubah.');
            // Check actor BEFORE idempotent retries to avoid leaking another actor's outcome.
            if ($step==='CEO' && ($request->request_type!==FundRequest::TYPE_ASSET || !$this->ceo($actor))) throw new HttpException(403,'Hanya CEO berizin yang dapat menyetujui Aktiva.');
            if ($step==='GA' && !$this->ga($actor)) throw new HttpException(403,'Review ini hanya untuk General Affair berizin.');
            if (!$this->actorScopeAllows($actor, $request)) throw new HttpException(403,'Scope PT reviewer tidak sesuai pengajuan.');
            if (in_array((string)$actor->id, array_filter([(string)$request->created_by_user_id,(string)$request->submitted_by_user_id]), true)) {
                throw new HttpException(403,'Pembuat/pengaju tidak dapat mereview pengajuan sendiri.');
            }
            $previous=FundRequestDecision::query()->where('fund_request_id',$id)->where('idempotency_key',$key)->first();
            if ($previous) {
                if ($previous->step_code!== 'V18_I07_'.$step || $previous->action!==$action || (string)$previous->actor_user_id!==(string)$actor->id) throw new ConflictHttpException('Idempotency key sudah dipakai oleh proses berbeda.');
                return $this->view($actor,$request);
            }
            $row=DB::table('pur_v18_ga_request_reviews')->where('fund_request_id',$id)->lockForUpdate()->first();
            if ($step==='GA' && $row && (string)$row->ceo_approved_by_user_id === (string)$actor->id) {
                throw new HttpException(403,'Approver CEO dan reviewer GA harus berbeda.');
            }
            $stage=$row?->stage ?: ($request->request_type===FundRequest::TYPE_ASSET?'CEO_PENDING':'GA_PENDING');
            $expected=$step==='CEO'?'CEO_PENDING':'GA_PENDING';
            if ($stage!==$expected) throw new ConflictHttpException('Tahapan sekarang '.$stage.', bukan '.$expected.'.');
            $notes=trim((string)($payload['notes']??''));
            if ($action==='REJECT' && $notes==='') throw ValidationException::withMessages(['notes'=>'Alasan penolakan wajib diisi.']);
            $details=$step==='GA' && $action==='APPROVE'?$this->validateGa($request,$payload):[];
            $next=$action==='REJECT'?'REJECTED':($step==='CEO'?'GA_PENDING':'REVIEWER_READY');
            $now=now();
            $changes=array_merge(['stage'=>$next,'updated_at'=>$now,'review_notes'=>$notes ?: null],$details);
            if ($step==='CEO' && $action==='APPROVE') $changes+=['ceo_approved_by_user_id'=>$actor->id,'ceo_approved_at'=>$now];
            if ($step==='GA') $changes+=['ga_reviewed_by_user_id'=>$actor->id,'ga_reviewed_at'=>$now];
            if ($row) DB::table('pur_v18_ga_request_reviews')->where('id',$row->id)->update($changes);
            else DB::table('pur_v18_ga_request_reviews')->insert(array_merge(['id'=>(string)Str::ulid(),'fund_request_id'=>$id,'created_at'=>$now],$changes));
            FundRequestDecision::query()->create([
                'fund_request_id'=>$id,'step_code'=>'V18_I07_'.$step,'action'=>$action,
                'previous_status'=>$stage,'new_status'=>$next,'notes'=>$notes?:null,'idempotency_key'=>$key,
                'actor_user_id'=>$actor->id,'actor_snapshot'=>['name'=>$actor->name,'step'=>$step],
                'metadata'=>$details?:null,'occurred_at'=>$now,
            ]);
            $this->requests->appendDocumentEvent($request,'FUND_REQUEST',(string)$request->id,
                'V18_I07_'.$step.'_'.$action,$step.' '.$action,(string)$request->status,$actor,
                $notes ?: 'Review selesai.', ['review_stage'=>$next,'linked_kind'=>$details['linked_kind']??null]);
            return $this->view($actor,$request);
        },3);
    }

    /** @param array<string,mixed> $data */
    private function validateGa(FundRequest $request,array $data): array
    {
        $category=CostingCategory::query()->where('is_active',true)->find($data['costing_category_id']??null);
        if (!$category) throw ValidationException::withMessages(['costing_category_id'=>'Kategori aktif Master GA wajib dipilih.']);
        $kind=strtoupper((string)($data['linked_kind']??''));
        if (!in_array($kind,['ASSET','INVENTORY','NEW_ASSET'],true) || ($request->request_type===FundRequest::TYPE_SERVICE && $kind==='NEW_ASSET')) throw ValidationException::withMessages(['linked_kind'=>'Pilih kartu existing (Service) atau kartu/new asset (Aktiva).']);
        $linkedId=$kind==='NEW_ASSET'?null:trim((string)($data['linked_id']??''));
        $code=null;$name='Aset baru — registrasi saat penerimaan';
        if ($kind!=='NEW_ASSET') {
            $model= $kind==='ASSET'? Asset::query()->find($linkedId):InventoryItem::query()->find($linkedId);
            if (!$model || !in_array((string)$model->outlet_id,$this->allowedOutlets($request),true)) throw ValidationException::withMessages(['linked_id'=>'Kartu tidak ditemukan pada scope outlet/PT pengajuan.']);
            $code=$kind==='ASSET'?$model->asset_code:$model->inventory_code;
            $name=$model->item_name;
        }
        $vendor=trim((string)($data['vendor_name']??'')); $price=$data['unit_price_quote']??null;
        if (mb_strlen($vendor)>200) throw ValidationException::withMessages(['vendor_name'=>'Maksimum 200 karakter.']);
        if ($request->request_type===FundRequest::TYPE_SERVICE && ($vendor==='' || !is_numeric($price) || (float)$price<=0)) throw ValidationException::withMessages(['vendor_name'=>'Service wajib vendor dan harga penawaran positif.']);
        if ($price!==null && (!is_numeric($price) || (float)$price<0 || (float)$price>999999999999999)) throw ValidationException::withMessages(['unit_price_quote'=>'Harga tidak valid.']);
        return [
            'costing_category_id'=>$category->id,'category_code_snapshot'=>$category->code,'category_name_snapshot'=>$category->name,
            'vendor_name'=>$vendor?:null,'unit_price_quote'=>$price===null?null:round((float)$price,2),
            'linked_kind'=>$kind,'linked_id'=>$linkedId,'linked_code_snapshot'=>$code,'linked_name_snapshot'=>$name,
        ];
    }
}
