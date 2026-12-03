<?php

namespace App\Console\Commands;

use App\Services\Finance\Fz06LifecycleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Bounded operator audit and optional incremental draft builder. Never GL POST. */
final class ErpFz06LifecycleCommand extends Command
{
    protected $signature = 'erp:fz06-lifecycle
        {--stock= : Canonical Stock Request ULID}
        {--shopping= : Outlet Shopping PO ULID}
        {--scan : Process a bounded new-document inbox after cutover}
        {--limit=20 : Max source documents (1-50)}
        {--apply : Stage GP DRAFT ONLY; requires a configured cutover}';

    protected $description = 'FZ06 dispatch/GR/invoice/payment source audit and DRAFT-only staging';

    public function handle(Fz06LifecycleService $pipeline): int
    {
        $apply=(bool)$this->option('apply');
        $scan=(bool)$this->option('scan');
        $stock=strtoupper(trim((string)$this->option('stock')));
        $shopping=strtoupper(trim((string)$this->option('shopping')));
        if (($scan && ($stock!=='' || $shopping!=='')) || (!$scan && ($stock==='')===($shopping===''))) {
            $this->error('Pilih satu: --stock=ULID, --shopping=ULID, atau --scan.');
            return self::FAILURE;
        }
        if (!$scan && !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D',$stock?:$shopping)) {
            $this->error('Source wajib ULID 26 karakter.');
            return self::FAILURE;
        }
        try {
            $pipeline->assertReady();
            if ($apply) $pipeline->cutoff();
            if ($scan) {
                // This option is owned by the scheduler. Enabled + cutoff are BOTH mandatory.
                if (!$apply || config('finance_fz06.enabled',false)!==true) {
                    throw new \InvalidArgumentException('--scan hanya berjalan setelah ERP_FZ06_AUTOMATION_ENABLED=true dan --apply.');
                }
                $cutoff=$pipeline->cutoff();
                $limit=min(50,max(1,(int)$this->option('limit')));
                $ids=DB::table('wh_v3_delivery_orders')->where('source_type','stock_request')
                    ->where('created_at','>=',$cutoff)->orderByDesc('created_at')
                    ->limit($limit)->pluck('source_id')->unique();
                $shop=DB::table('fnb_os_goods_receipts as g')
                    ->join('fnb_os_purchase_orders as p','p.id','=','g.po_id')
                    ->where('g.status','completed')->where('g.created_at','>=',$cutoff)
                    ->orderByDesc('g.created_at')->limit($limit)->pluck('p.id')->unique();
                $results=[];
                foreach ($ids as $id) {
                    try {$results[]=$pipeline->stock((string)$id,true);}
                    catch (Throwable $e) {$results[]=['source'=>'STOCK_REQUEST','id'=>(string)$id,'status'=>'SAFE_STOP','reason_code'=>class_basename($e)];}
                }
                foreach ($shop as $id) {
                    try {$results[]=$pipeline->shopping((string)$id,true);}
                    catch (Throwable $e) {$results[]=['source'=>'OUTLET_SHOPPING','id'=>(string)$id,'status'=>'SAFE_STOP','reason_code'=>class_basename($e)];}
                }
                $this->line(json_encode(['contract'=>'ERP-FZ06','mode'=>'DRAFT_ONLY_SCAN','status'=>'SCANNED',
                    'cutover_at'=>$cutoff,'documents'=>count($results),'results'=>$results,
                    'gl_posted'=>false],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
                return self::SUCCESS;
            }
            $result=$stock!==''?$pipeline->stock($stock,$apply):$pipeline->shopping($shopping,$apply);
            $this->line(json_encode(['contract'=>'ERP-FZ06','status'=>'INSPECTED',
                'mode'=>$apply?'DRAFT_ONLY':'READ_ONLY','result'=>$result,'gl_posted'=>false],
                JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('FZ06 SAFE_STOP: '.$e->getMessage());
            return self::FAILURE;
        }
    }
}
