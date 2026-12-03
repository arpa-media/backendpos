<?php

namespace App\Services\ErpPdFixV1;

use App\Services\ErpV11\I14FundExpensePostingService;
use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\Finance\FinanceScopeResolver;
use App\Support\OutletScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/** I26 reuses the existing I09 bank-transfer transaction and I14 GP DRAFT. */
final class I26AdvanceHandoffService
{
    public const CONTRACT = 'ERP-PD-FIX-V1-I26';

    public function __construct(private readonly I14FundExpensePostingService $i14,
        private readonly FinanceScopeResolver $financeScope) {}

    private function schema(): void
    {
        foreach (['pur_v2_requests','pur_v2_purchase_orders','pur_v2_disbursements',
            'pur_v2_request_events','pur_v2_ap_liabilities','pur_v2_finance_reviews','finance_v11_i14_events',
            'finance_treasury_accounts','finance_chart_of_accounts','finance_treasury_transactions',
            'finance_outlet_company_mappings'] as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException("I26 membutuhkan tabel {$table}; instal migrasi existing terlebih dahulu.");
        }
    }

    private function scope(Request $request): array
    {
        if (!$request->user()?->is_active) throw new AuthorizationException('Akun tidak aktif.');
        $token = strtolower((string)($request->user()->currentAccessToken()?->name ?? ''));
        if ($token === 'pos' || str_starts_with($token, 'pos:')) throw new AuthorizationException('Hanya sesi Backoffice.');
        $found = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $outlets = array_values(array_unique(array_filter(array_map('strval', $found['outlet_ids'] ?? []))));
        $corporate = (bool)$request->attributes->get('outlet_scope_can_adjust', false)
            && !OutletScope::isLocked($request);
        if (!$corporate && trim((string)($request->user()?->outlet_id ?? '')) === ''
            && !OutletScope::id($request)) $outlets = [];
        return [$outlets, $corporate];
    }

    private function scoped(Request $request, string $company, string $outletId = ''): void
    {
        $this->financeScope->resolve($company, null);
        [$ids, $corporate] = $this->scope($request);
        if ($outletId === '') {
            if (!$corporate) throw new AuthorizationException('Dokumen corporate di luar scope.');
            return;
        }
        if (!in_array($outletId, $ids, true)
            || !$this->activeMapping($company, $outletId)) {
            throw new AuthorizationException('PT/outlet di luar scope Access Matrix.');
        }
    }

    private function activeMapping(string $company, string $outlet): bool
    {
        $today = now('Asia/Jakarta')->toDateString();
        return DB::table('finance_outlet_company_mappings')
            ->where('company_code', $company)->where('outlet_id', $outlet)
            ->where('is_active', true)
            ->where(fn($q) => $q->whereNull('effective_from')->orWhereDate('effective_from','<=',$today))
            ->where(fn($q) => $q->whereNull('effective_to')->orWhereDate('effective_to','>=',$today))
            ->exists();
    }

    private function doc(Request $request, string $id): object
    {
        $this->schema();
        $doc = DB::table('pur_v2_requests as r')
            ->join('pur_v2_purchase_orders as p', 'p.request_id','=','r.id')
            ->where('r.id', $id)->where('r.mode','PENGAJUAN')
            ->whereColumn('r.company_code','p.company_code')
            ->first(['r.id','r.company_code','r.outlet_id','r.request_number','r.source_chamber',
                'r.status as request_status','p.id as po_id','p.status as po_status',
                'p.order_number','p.estimated_total','p.issued_at','p.review_snapshot']);
        if (!$doc) abort(404, 'PO PRv2 tidak tersedia.');
        $this->scoped($request, (string)$doc->company_code, (string)($doc->outlet_id ?? ''));
        return $doc;
    }

    public function queue(Request $request, string $company, int $limit): array
    {
        $this->schema();
        $this->financeScope->resolve($company, null);
        [$ids, $corporate] = $this->scope($request);
        $today = now('Asia/Jakarta')->toDateString();
        $q = DB::table('pur_v2_requests as r')
            ->join('pur_v2_purchase_orders as p','p.request_id','=','r.id')
            ->leftJoin('pur_v2_disbursements as d','d.request_id','=','r.id')
            ->leftJoin('finance_v11_i14_events as e',function ($j):void {
                $j->on('e.request_id','=','r.id')->where('e.stage','=','ADVANCE');
            })
            ->where('r.company_code',$company)->where('p.company_code',$company)
            ->where('r.mode','PENGAJUAN')
            ->whereIn('r.status',['PO_ISSUED','FUNDS_RELEASED'])
            ->whereIn('p.status',['ISSUED','RELEASED'])
            ->where(function($q) use ($ids,$corporate,$company,$today):void {
                $q->where(function($inner) use ($ids,$company,$today):void {
                    $inner->whereIn('r.outlet_id',$ids)
                        ->whereExists(function($m)use($company,$today):void {
                            $m->selectRaw('1')->from('finance_outlet_company_mappings as m')
                                ->whereColumn('m.outlet_id','r.outlet_id')
                                ->where('m.company_code',$company)->where('m.is_active',true)
                                ->where(fn($x)=>$x->whereNull('m.effective_from')->orWhereDate('m.effective_from','<=',$today))
                                ->where(fn($x)=>$x->whereNull('m.effective_to')->orWhereDate('m.effective_to','>=',$today));
                        });
                });
                if ($corporate) $q->orWhereNull('r.outlet_id');
            })
            ->orderByDesc('p.issued_at')->orderByDesc('p.id');
        $data = $q->limit($limit+1)->get(['r.id','r.request_number','r.company_code',
            'r.source_chamber','r.outlet_id','r.status as request_status',
            'p.order_number','p.status as po_status','p.estimated_total',
            'd.id as disbursement_id','d.status as disbursement_status','e.status as advance_status','e.general_posting_id']);
        return ['contract'=>self::CONTRACT,'mode'=>'READ_ONLY_QUEUE','items'=>$data->take($limit)->map(fn($r)=>[
            'id'=>(string)$r->id,'request_number'=>(string)$r->request_number,
            'order_number'=>(string)$r->order_number,'company_code'=>(string)$r->company_code,
            'source_chamber'=>(string)$r->source_chamber,'outlet_id'=>$r->outlet_id,
            'request_status'=>(string)$r->request_status,'po_status'=>(string)$r->po_status,
            'amount'=>(string)$r->estimated_total,
            // ERP_RA_V1_I10_QUEUE_RELEASE: only a RELEASED disbursement is a confirmed transfer.
            'transferred'=>(string)($r->disbursement_status??'')==='RELEASED'
                && (string)$r->po_status==='RELEASED',
            'transfer_status'=>(string)($r->disbursement_status??'NOT_RECORDED'),
            'advance_status'=>$r->advance_status ?: 'NOT_STAGED',
            'general_posting_id'=>$r->general_posting_id,
        ])->values()->all(),'has_more'=>$data->count()>$limit];
    }

    public function detail(Request $request, string $id): array
    {
        $doc = $this->doc($request, $id);
        $company = (string)$doc->company_code;
        $review = json_decode((string)$doc->review_snapshot, true);
        $approved = is_array($review) ? ($review['funding_account'] ?? []) : [];
        if (!is_array($approved)) $approved = [];
        $selectedAccount = (string)($approved['id'] ?? '');
        $accounts = DB::table('finance_treasury_accounts as t')
            ->join('finance_chart_of_accounts as c','c.id','=','t.finance_coa_id')
            ->where('t.company_code',$company)->where('t.account_type','BANK')
            ->where('t.is_active',true)->where('c.is_active',true)
            ->where('c.is_postable',true)->where('c.is_header',false)
            ->where('c.account_type','ASSET')
            ->orderBy('t.name')->get(['t.id','t.name','t.code','t.bank_name',
                't.account_number','c.code as coa_code','c.name as coa_name'])
            ->map(static fn($a)=>[
                'id'=>(string)$a->id,'name'=>(string)$a->name,
                'code'=>(string)$a->code,'bank_name'=>(string)$a->bank_name,
                'last_four'=>substr((string)$a->account_number,-4),
                'coa_code'=>(string)$a->coa_code,'coa_name'=>(string)$a->coa_name,
                'approved_for_po'=>(string)$a->id===$selectedAccount,
            ])->all();
        $disb = DB::table('pur_v2_disbursements')->where('request_id',$id)->first();
        $event = DB::table('finance_v11_i14_events')->where('request_id',$id)->where('stage','ADVANCE')->first();
        // ERP_RA_V1_I10_PROOF_VISIBILITY: hide persisted evidence metadata until release.
        $released = $disb && (string)$disb->status==='RELEASED'
            && (string)$doc->po_status==='RELEASED';
        $check = $this->readiness($request, $id, $disb, $doc);
        return ['contract'=>self::CONTRACT,'mode'=>'READ_ONLY_DETAIL',
            'request_id'=>$id,'company_code'=>$company,'outlet_id'=>$doc->outlet_id,
            'order_number'=>(string)$doc->order_number,'request_number'=>(string)$doc->request_number,
            'request_status'=>(string)$doc->request_status,'po_status'=>(string)$doc->po_status,
            'po_amount'=>(string)$doc->estimated_total,
            'approved_treasury_id'=>$selectedAccount,
            'funding_account_active'=>collect($accounts)->contains('id',$selectedAccount),
            'bank_accounts'=>$accounts,
            'release_confirmed'=>(bool)$released,
            'disbursement'=>$released?[
                'status'=>(string)$disb->status,'amount'=>(string)$disb->amount,
                'transferred_on'=>(string)$disb->transferred_on,
                'reference'=>(string)$disb->bank_transfer_reference,
                'proof_name'=>(string)$disb->proof_original_name,
            ]:null,
            'advance'=>['status'=>$event?->status ?? 'NOT_STAGED',
                'general_posting_id'=>$event?->general_posting_id],
            'readiness'=>$check];
    }

    public function readiness(Request $request, string $id, ?object $disb=null, ?object $doc=null): array
    {
        $doc ??= $this->doc($request, $id);
        $disb ??= DB::table('pur_v2_disbursements')->where('request_id',$id)->first();
        if (!$disb || (string)$doc->request_status!=='FUNDS_RELEASED'
            || (string)$doc->po_status!=='RELEASED') {
            return ['ready'=>false,'reason'=>'Menunggu release + bukti bank tervalidasi melalui Finance Reviewer/Approver berizin.'];
        }
        try {
            $this->assertProofIntegrity($disb,$id);
            $this->assertNoTreasuryDuplicate($disb);
            $preview=$this->i14->preview($id,'ADVANCE');
            return ['ready'=>true,'reason'=>null,
                'existing'=>$preview['existing']??null,
                'lines'=>$preview['lines']??[],
                'amount'=>$preview['source']['amount']??null,
                'bank_reference'=>$preview['source']['bank_reference']??null];
        } catch (InvalidArgumentException $e) {
            return ['ready'=>false,'reason'=>$e->getMessage()];
        }
    }

    public function draft(Request $request, string $id, string $reason): array
    {
        $doc=$this->doc($request,$id);
        $result=$this->readiness($request,$id,null,$doc);
        if (!$result['ready']) throw new InvalidArgumentException((string)$result['reason']);
        // Existing I14 owns idempotency, source fingerprint and GP I10 DRAFT.
        // I26 NEVER calls GP post or manually inserts a journal.
        return $this->i14->stage($id,'ADVANCE',(string)$request->user()->getKey(),$reason);
    }

    public function proof(Request $request, string $id): object
    {
        $this->doc($request,$id);
        $disb=DB::table('pur_v2_disbursements')->where('request_id',$id)->first();
        if (!$disb) abort(404,'Bukti transfer belum ada.');
        $this->assertProofIntegrity($disb,$id);
        return $disb;
    }

    public function assertProofIntegrity(object $disb, string $id): void
    {
        // Revalidate the I09 approval lineage every time I14 previews, stages,
        // or authorizes GP posting. Approved bank stays immutable; a Finance transfer override
        // must match the separately signed RECORD_RELEASE event; I26 never overrides directly.
        $po=DB::table('pur_v2_purchase_orders')->where('request_id',$id)->first([
            'id','company_code','currency','estimated_total','review_snapshot','finance_review_id','status',
        ]);
        $snapshot=$po ? json_decode((string)$po->review_snapshot,true) : null;
        $approved=is_array($snapshot) ? ($snapshot['funding_account']??null) : null;
        $review=$po ? DB::table('pur_v2_finance_reviews')->where('id',(string)$po->finance_review_id)->first([
            'id','decision','funding_treasury_account_id',
        ]) : null;
        if (!$po || (string)$po->status!=='RELEASED' || (string)$po->currency!=='IDR'
            || (string)$po->id!==(string)$disb->purchase_order_id
            || (string)$po->company_code!==(string)$disb->company_code
            || (string)$po->estimated_total!==(string)$disb->amount
            || !is_array($approved)
            || (string)($approved['company_code']??'')!==(string)$po->company_code
            || !$review || (string)$review->decision!=='APPROVE'
            || (string)($snapshot['review_id']??'')!==(string)$review->id
            || !$this->validReleasedSource($po,$disb,$approved,$review)) {
            throw new InvalidArgumentException('PO, Finance Review, bank terpilih, dan nominal transfer berubah/tidak konsisten.');
        }
        $bankActive=DB::table('finance_treasury_accounts as t')
            ->join('finance_chart_of_accounts as c','c.id','=','t.finance_coa_id')
            ->where('t.id',(string)$disb->funding_treasury_account_id)
            ->where('t.company_code',(string)$disb->company_code)
            ->where('t.account_type','BANK')->where('t.is_active',true)
            ->where('c.account_type','ASSET')->where('c.is_active',true)
            ->where('c.is_postable',true)->where('c.is_header',false)->exists();
        if (!$bankActive) throw new InvalidArgumentException('Rekening Bank/COA sumber transfer sudah tidak aktif atau salah PT.');
        // ERP_RA_V1_I18C_HF04_ADVANCE_BANK_CHOICE: double-check live V11 CoA BANK at Finance GP draft stage.
        if (in_array((string)$disb->company_code,['BKJB','MDMF'],true)) {
            try {
                app(\App\Services\ErpRaV1\I18CTreasuryBankService::class)
                    ->assertReady((string)$disb->company_code,(string)$disb->funding_treasury_account_id);
            } catch (\Illuminate\Validation\ValidationException $e) {
                throw new InvalidArgumentException('Rekening bank sumber transfer perlu diperiksa di Finance Treasury Bank.');
            }
        }
        // ERP_RA_V1_I10_COA_RECHECK: do not stage/post a stale BANK CoA bridge.
        // I14 calls this method again in preview, stage, and GP before-post guard.
        if (in_array((string)$disb->company_code,['BKJB','MDMF'],true)) {
            $bankGate=app(\App\Services\PurchasingV2\FundRequestV2I12BankGateService::class)
                ->inspect((string)$disb->company_code,(string)$disb->funding_treasury_account_id);
            if (!$bankGate['ready']) {
                throw new InvalidArgumentException('Mapping Treasury/CoA BANK berubah sejak release: '.(string)$bankGate['reason']);
            }
        }
        $path=(string)($disb->proof_storage_path??'');
        $prefix='purchasing-v2/release/'.$id.'/';
        if (!str_starts_with($path,$prefix)
            || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}\.(?:pdf|jpg|png|webp)$/D',substr($path,strlen($prefix)))) {
            throw new InvalidArgumentException('Path bukti transfer I09 tidak valid; audit file privat.');
        }
        $mimes=['application/pdf','image/jpeg','image/png','image/webp'];
        if (!in_array((string)$disb->proof_mime_type,$mimes,true))
            throw new InvalidArgumentException('MIME bukti transfer tidak diizinkan.');
        if ((string)($disb->status??'')!=='RELEASED'
            || !preg_match('/^[a-f0-9]{64}$/D',(string)$disb->proof_sha256)
            || !($disb->release_event_id??null))
            throw new InvalidArgumentException('Bukti transfer belum dikonfirmasi sebagai RELEASED.');
        $file=Storage::disk('local')->path($path);
        if (!is_file($file) || is_link($file) || !Storage::disk('local')->exists($path)
            || filesize($file)!==(int)$disb->proof_size_bytes
            || (int)$disb->proof_size_bytes<1 || (int)$disb->proof_size_bytes>10485760
            || !hash_equals((string)$disb->proof_sha256,(string)hash_file('sha256',$file))) {
            throw new InvalidArgumentException('Bukti transfer hilang/berubah sejak disahkan; jangan staging/post GL.');
        }
        if (!DB::table('pur_v2_request_events')->where('id',(string)$disb->release_event_id)
            ->where('request_id',$id)->where('action_code','RECORD_RELEASE')->exists()) {
            throw new InvalidArgumentException('Release event sumber tidak cocok dengan bukti bank.');
        }
    }

    /** ERP_RA_V1_I18C_HF04_ADVANCE_BANK_CHOICE: original Reviewer bank is immutable; release may choose another verified BANK via separate audited event. */
    private function validReleasedSource(object $po,object $disb,array $approved,object $review):bool
    {
        $original=(string)($approved['id']??'');
        $selected=(string)$disb->funding_treasury_account_id;
        if ($original==='' || (string)$review->funding_treasury_account_id!==$original) return false;
        if ($selected===$original) return true; // Legacy release remains unchanged.
        if (!in_array((string)$po->company_code,['BKJB','MDMF'],true)) return false;
        $event=DB::table('pur_v2_request_events')
            ->where('id',(string)$disb->release_event_id)
            ->where('request_id',(string)$disb->request_id)
            ->where('action_code','RECORD_RELEASE')->first([
                'actor_user_id','metadata','from_status','to_status'
            ]);
        $meta=$event ? json_decode((string)$event->metadata,true) : null;
        if (!is_array($meta) || (string)$event->from_status!=='PO_ISSUED'
            || (string)$event->to_status!=='FUNDS_RELEASED'
            || ($meta['funding_override']??false)!==true
            || (string)($meta['po_id']??'')!==(string)$po->id
            || (string)($meta['approved_account_id']??'')!==$original
            || (string)($meta['account_id']??'')!==$selected
            || (string)($meta['proof_sha256']??'')!==(string)$disb->proof_sha256
            || (string)($meta['transfer_reference']??'')!==(string)$disb->bank_transfer_reference
            || (string)$event->actor_user_id!==(string)$disb->released_by_user_id) return false;
        $signature=hash('sha256',implode('|',[
            (string)$po->id,(string)$po->company_code,$original,$selected,
            (string)$disb->proof_sha256,(string)$disb->bank_transfer_reference,
        ]));
        return hash_equals($signature,(string)($meta['source_binding_sha256']??''));
    }

    public function assertNoTreasuryDuplicate(object $disb): void
    {
        if (!Schema::hasTable('finance_treasury_transactions'))
            throw new InvalidArgumentException('Master transaksi Treasury Finance belum tersedia.');
        $same=DB::table('finance_treasury_transactions')
            ->where('company_code',(string)$disb->company_code)
            ->where('reference_number',(string)$disb->bank_transfer_reference)
            ->whereIn('transaction_type',['bank_out','book_transfer'])
            ->whereNotIn('status',['CANCELLED','REJECTED'])->exists();
        if ($same) throw new InvalidArgumentException('Referensi bank sudah tercatat pada Treasury Bank Out. Reconcile terlebih dahulu; jangan buat jurnal bank kedua.');
    }
}
