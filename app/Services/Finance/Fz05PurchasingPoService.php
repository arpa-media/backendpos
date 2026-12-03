<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Services\ErpV11\I10GeneralPostingBridgeService;
use App\Services\OutletShopping\OutletShoppingPoExecutionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * FZ05: Source-owned PR/PO links. No user authorization is granted here.
 * Outlet PO approval is a deterministic system consequence of an already-authorized SPV decision.
 * Stock PO accrual is an estimated GP DRAFT with an immutable POST hold until FZ06 certification.
 */
final class Fz05PurchasingPoService
{
    private const LINKS = 'finance_fz05_purchasing_po_links';
    public const STOCK = 'STOCK_REQUEST';
    public const SHOPPING = 'OUTLET_SHOPPING';

    public function __construct(private readonly I10GeneralPostingBridgeService $bridge) {}

    private function assertSchema(): void
    {
        if (!Schema::hasTable(self::LINKS)) {
            throw new InvalidArgumentException('FZ05 migration belum diterapkan; approval sistem tidak dapat dijalankan.');
        }
    }

    /** Call only INSIDE the existing approved Outlet Shopping decision transaction. */
    public function approveShoppingInsideDecision(string $requestId, string $outletId, string $decisionId): void
    {
        $this->assertSchema();
        $orders = DB::table('fnb_os_purchase_orders')->where('request_id', $requestId)
            ->where('outlet_id', $outletId)->where('decision_id', $decisionId)
            ->orderBy('id')->lockForUpdate()->get();
        if ($orders->isEmpty()) {
            throw ValidationException::withMessages(['po' => ['Approval tidak menghasilkan Purchase Order yang dapat disetujui sistem.']]);
        }

        foreach ($orders as $po) {
            $key = hash('sha256', 'FZ05:OUTLET_SHOPPING:'.$decisionId.':'.$po->id);
            if ((string)$po->status === 'draft') {
                // Reuse the canonical PO state transition and its audit event; actor=NULL means SYSTEM.
                app(OutletShoppingPoExecutionService::class)->approve((string)$po->id, $outletId,
                    ['approval_key' => $key, 'lock_version' => (int)$po->lock_version], null);
            } elseif ((string)$po->status !== 'approved' || !hash_equals($key, (string)($po->approval_key ?? ''))) {
                throw ValidationException::withMessages(['po' => ['PO sudah memiliki keputusan berbeda; tidak dapat auto-approve ulang.']]);
            }

            $lines = DB::table('fnb_os_purchase_order_items')->where('po_id', $po->id)
                ->orderBy('id')->get(['id','sku_id','approved_qty_uom','conversion_factor_snapshot'])
                ->map(fn($line) => [(string)$line->id,(string)$line->sku_id,
                    (string)$line->approved_qty_uom,(string)$line->conversion_factor_snapshot])->all();
            if ($lines === []) throw new InvalidArgumentException('PO Outlet Shopping tidak memiliki item approval.');
            $fingerprint = hash('sha256', json_encode([$requestId,$decisionId,$po->id,$lines], JSON_THROW_ON_ERROR));
            $existing = DB::table(self::LINKS)->where('source_type', self::SHOPPING)
                ->where('po_id',$po->id)->lockForUpdate()->first();
            if ($existing && !hash_equals((string)$existing->source_fingerprint, $fingerprint)) {
                throw new InvalidArgumentException('FZ05 Outlet Shopping PO berbeda dari snapshot approval; perlu audit.');
            }
            if (!$existing) {
                DB::table(self::LINKS)->insert([
                    'id' => (string)Str::ulid(), 'source_type' => self::SHOPPING,
                    'request_id' => $requestId, 'po_id' => (string)$po->id,
                    'outlet_id' => $outletId, 'company_code' => null,
                    'business_date' => $po->request_date, 'amount' => null,
                    'status' => 'PO_APPROVED_NO_VALUATION', 'reason_code' => 'AWAIT_GR_INVOICE',
                    'source_fingerprint' => $fingerprint, 'mapping_fingerprint' => null,
                    'general_posting_id' => null, 'trigger_actor_id' => null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        // Explicit SYSTEM audit without impersonating the SPV or claiming Finance approval.
        DB::table('fnb_os_request_events')->insert([
            'id' => (string)Str::ulid(), 'request_id' => $requestId, 'actor_user_id' => null,
            'event_code' => 'fz05_system_po_approved',
            'metadata' => json_encode(['decision_id'=>$decisionId,'po_count'=>$orders->count(),
                'finance_drafts_created'=>0,'posting_hold'=>'AWAIT_GR_INVOICE'], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Attempt after the canonical Stock Request/SPV decision. Never roll back its approved PR/PO. */
    public function inspectStock(string $requestId): array
    {
        $r = DB::table('stk_requests')->where('id',$requestId)
            ->first(['id','request_number','status','outlet_id','request_channel','request_approval_status']);
        if (!$r || (string)$r->request_channel !== 'warehouse_operations') {
            throw new InvalidArgumentException('Bukan Stock Request Housemade yang dapat diaudit FZ05.');
        }
        $po = DB::table('pur_purchase_orders')->where('stock_request_id',$requestId)
            ->where('source_type','STOCK_INVENTORY_REQUEST')->first(['id','po_number','status','total_amount']);
        $link = Schema::hasTable(self::LINKS)
            ? DB::table(self::LINKS)->where('source_type',self::STOCK)->where('request_id',$requestId)
                ->first(['status','reason_code','general_posting_id','company_code','amount']) : null;
        $gpStatus = $link?->general_posting_id
            ? DB::table('finance_general_postings')->where('id',$link->general_posting_id)->value('status') : null;
        return ['request_id'=>$requestId,'request_number'=>$r->request_number,
            'request_status'=>$r->status,'approval_status'=>$r->request_approval_status,
            'po_id'=>$po?->id,'po_number'=>$po?->po_number,'po_status'=>$po?->status,
            'po_amount'=>$po?->total_amount,'accrual_status'=>$link?->status ?? 'NOT_STAGED',
            'reason_code'=>$link?->reason_code,'gp_id'=>$link?->general_posting_id,
            'gp_status'=>$gpStatus,'company_code'=>$link?->company_code,
            'database_writes'=>0,'gl_posted'=>false];
    }

    public function afterStockApproval(string $requestId, ?string $triggerActorId = null): array
    {
        try {
            return $this->stageStock($requestId, $triggerActorId);
        } catch (Throwable $error) {
            Log::warning('ERP_FZ05_STOCK_PO_GP_PENDING', [
                'request_id' => $requestId, 'cause' => class_basename($error),
            ]);
            return ['status'=>'PENDING_FINANCE_REVIEW','gp_drafts_created'=>0,'gl_posted'=>false];
        }
    }

    /** Explicitly retry-safe; call from operator audit after mapping is completed. */
    public function stageStock(string $requestId, ?string $triggerActorId = null): array
    {
        $this->assertSchema();
        return DB::transaction(function () use ($requestId, $triggerActorId): array {
            $r = DB::table('stk_requests')->where('id',$requestId)->lockForUpdate()->first();
            if (!$r || (string)$r->request_channel !== 'warehouse_operations'
                || (string)$r->request_approval_status !== 'approved1'
                || (string)$r->purchasing_handoff_status !== 'approved') {
                throw new InvalidArgumentException('Belum ada approval SPV Stock Request Housemade yang final.');
            }
            $po = DB::table('pur_purchase_orders')->where('stock_request_id',$requestId)
                ->where('source_type','STOCK_INVENTORY_REQUEST')->lockForUpdate()->first();
            $otherCount = DB::table('pur_purchase_orders')->where('stock_request_id',$requestId)
                ->where('source_type','STOCK_INVENTORY_REQUEST')->count();
            if (!$po || $otherCount !== 1 || strtoupper((string)$po->status) !== 'APPROVED'
                || (string)$po->fund_request_id !== (string)$r->canonical_fund_request_id
                || !DB::table('pur_fund_requests')->where('id',$po->fund_request_id)
                    ->where('status','REQUEST_APPROVED')->exists()) {
                throw new InvalidArgumentException('Canonical PR/PO Stock tidak tunggal atau belum approved.');
            }
            $items = DB::table('pur_purchase_order_items')->where('purchase_order_id',$po->id)
                ->orderBy('id')->get(['id','sku_id','approved_qty','unit_price','line_total'])
                ->map(fn($item) => [(string)$item->id,(string)$item->sku_id,
                    (string)$item->approved_qty,(string)$item->unit_price,(string)$item->line_total])->all();
            if ($items === []) throw new InvalidArgumentException('Canonical PO Stock tidak memiliki item.');

            $company = $this->companyAtDate((string)$r->outlet_id,(string)$r->request_date);
            $amount = trim((string)$po->total_amount);
            $snapshot = hash('sha256',json_encode([
                $requestId,(string)$po->id,(string)$po->po_number,
                (string)$r->outlet_id,(string)$r->request_date,$amount,$items,
            ], JSON_THROW_ON_ERROR));
            $existing = DB::table(self::LINKS)->where('source_type',self::STOCK)
                ->where('po_id',$po->id)->lockForUpdate()->first();
            if ($existing && !hash_equals((string)$existing->source_fingerprint,$snapshot)) {
                throw new InvalidArgumentException('Snapshot Stock PO berubah; tidak boleh menimpa accrual existing.');
            }
            if ($existing && $existing->general_posting_id) {
                $gp = DB::table('finance_general_postings')->where('id',$existing->general_posting_id)->first(['id','status']);
                if (!$gp || (string)$gp->status !== 'DRAFT') {
                    throw new InvalidArgumentException('GP PO sudah berubah/POSTED; audit khusus diperlukan sebelum retry.');
                }
                return ['status'=>'SKIP_IDENTICAL','general_posting_id'=>(string)$gp->id,
                    'gp_drafts_created'=>0,'gl_posted'=>false];
            }
            $id = $existing?->id ?: (string)Str::ulid();
            if ($existing && (string)($existing->company_code??'') !== (string)($company??'')) {
                DB::table(self::LINKS)->where('id',$id)->update([
                    'company_code'=>$company,'updated_at'=>now(),
                ]);
            }
            if (!$existing) {
                DB::table(self::LINKS)->insert([
                    'id'=>$id,'source_type'=>self::STOCK,'request_id'=>$requestId,
                    'po_id'=>(string)$po->id,'company_code'=>$company,'outlet_id'=>(string)$r->outlet_id,
                    'business_date'=>$r->request_date,'amount'=>$amount ?: null,
                    'status'=>'PENDING_MAPPING','reason_code'=>'AWAIT_V11_COA',
                    'source_fingerprint'=>$snapshot,'mapping_fingerprint'=>null,
                    'general_posting_id'=>null,'trigger_actor_id'=>$triggerActorId,
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
            }
            if (!in_array($company,['BKJB','MDMF'],true)
                || !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D',$amount)
                || (float)$amount <= 0) {
                DB::table(self::LINKS)->where('id',$id)->update([
                    'status'=>'PENDING_VALUATION','reason_code'=>'COMPANY_OR_PO_AMOUNT_NOT_CERTIFIED','updated_at'=>now(),
                ]);
                return ['status'=>'PENDING_VALUATION','gp_drafts_created'=>0,'gl_posted'=>false];
            }

            try {
                // These are the BUYER PT's V11 roles, not a hardcoded or legacy CoA code.
                $transit = $this->mappedCoa($company,(string)$r->outlet_id,'TRANSIT');
                $ap = $this->mappedCoa($company,(string)$r->outlet_id,'INTERCOMPANY_AP');
                if ($transit === $ap) throw new InvalidArgumentException('CoA transit dan hutang tidak boleh sama.');
                $lines = [
                    ['v11_coa_id'=>$transit,'debit'=>$amount,'credit'=>'0.00','description'=>'Persediaan dalam pengadaan · '.$po->po_number],
                    ['v11_coa_id'=>$ap,'debit'=>'0.00','credit'=>$amount,'description'=>'Accrual kewajiban barang belum diterima · '.$po->po_number],
                ];
                $mappingFingerprint = hash('sha256',json_encode($lines,JSON_THROW_ON_ERROR));
                $gp = $this->bridge->stage([
                    'company_code'=>$company,'outlet_id'=>(string)$r->outlet_id,
                    'source_module'=>'PERSEDIAAN',
                    'source_identity'=>'ERP_FZ05:STOCK_REQUEST_PO_ACCRUAL:'.(string)$po->id,
                    'business_date'=>(string)$r->request_date,
                    'journal_date'=>(string)$r->request_date,
                    'marking'=>'UNMARKING','reference_no'=>(string)$po->po_number,
                    'description'=>'Draft accrual PO Stock '.$po->po_number.' (HOLD sampai penerimaan & sertifikasi FZ06)',
                    'lines'=>$lines,
                ], null); // Created BY SYSTEM after an authorized SPV approval.
                if (($gp['status']??'') !== 'DRAFT' || empty($gp['general_posting_id'])) {
                    throw new InvalidArgumentException('Bridge gagal membentuk GP DRAFT yang valid.');
                }
                DB::table(self::LINKS)->where('id',$id)->update([
                    'status'=>'DRAFT','reason_code'=>'POST_HOLD_AWAIT_FZ06',
                    'mapping_fingerprint'=>$mappingFingerprint,
                    'general_posting_id'=>(string)$gp['general_posting_id'],'updated_at'=>now(),
                ]);
                return ['status'=>'DRAFT_CREATED','general_posting_id'=>(string)$gp['general_posting_id'],
                    'gp_drafts_created'=>1,'gl_posted'=>false,'posting_hold'=>'AWAIT_FZ06'];
            } catch (InvalidArgumentException $error) {
                // Missing/incompatible V11 map is not permission to invent CoA or unapprove PR/PO.
                Log::warning('ERP_FZ05_PO_MAPPING_PENDING', ['request_id'=>$requestId,
                    'error_code'=>class_basename($error)]);
                DB::table(self::LINKS)->where('id',$id)->update([
                    'status'=>'PENDING_MAPPING','reason_code'=>'AWAIT_V11_COA_OR_GL_BRIDGE','updated_at'=>now(),
                ]);
                return ['status'=>'PENDING_MAPPING','gp_drafts_created'=>0,'gl_posted'=>false];
            }
        }, 3);
    }

    private function companyAtDate(string $outletId, string $date): ?string
    {
        $companies = DB::table('finance_outlet_company_mappings')->where('outlet_id',$outletId)
            ->where('is_active',true)
            ->where(fn($q)=>$q->whereNull('effective_from')->orWhere('effective_from','<=',$date))
            ->where(fn($q)=>$q->whereNull('effective_to')->orWhere('effective_to','>=',$date))
            ->distinct()->pluck('company_code')->map(fn($value)=>strtoupper((string)$value))->unique()->values();
        return $companies->count() === 1 && in_array($companies->first(),['BKJB','MDMF'],true)
            ? (string)$companies->first() : null;
    }

    private function mappedCoa(string $company, string $outlet, string $role): string
    {
        $options = DB::table('finance_v11_i15_account_maps')->where('company_code',$company)
            ->where('role',$role)->where('treasury_key','')->where('is_active',true)
            ->where(fn($q)=>$q->where('outlet_id',$outlet)->orWhereNull('outlet_id'))
            ->get(['v11_coa_id','outlet_id']);
        $specific = $options->filter(fn($m)=>(string)$m->outlet_id===$outlet)->values();
        $effective = $specific->isNotEmpty() ? $specific : $options->filter(fn($m)=>$m->outlet_id===null)->values();
        if ($effective->count() !== 1 || !$effective->first()->v11_coa_id) {
            throw new InvalidArgumentException('Mapping CoA '.$role.' untuk PT/outlet tidak tunggal atau belum tersedia.');
        }
        return (string)$effective->first()->v11_coa_id;
    }
}
