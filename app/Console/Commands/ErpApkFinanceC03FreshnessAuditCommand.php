<?php

namespace App\Console\Commands;

use App\Services\Finance\FinancePosFreshnessC03;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ErpApkFinanceC03FreshnessAuditCommand extends Command
{
    protected $signature = 'erp:apk-finance:c03-audit {--outlet= : Exact outlet ID} {--from= : Inclusive outlet business date} {--to= : Inclusive outlet business date}';
    protected $description = 'Read-only POS freshness audit of DRAFT and POSTED reconciliation (no automatic correction).';

    public function handle(FinancePosFreshnessC03 $guard): int
    {
        $from=(string)$this->option('from'); $to=(string)$this->option('to'); $outlet=trim((string)$this->option('outlet'));
        foreach([$from,$to] as $d) {
            $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$d);
            if (!$parsed || $parsed->format('Y-m-d')!==$d) { $this->error('Require YYYY-MM-DD business date.'); return self::INVALID; }
        }
        if ($outlet==='' || $from>$to || (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days>30) {
            $this->error('Require exact outlet ID and 1–31 inclusive business dates.'); return self::INVALID;
        }
        if (!DB::table('outlets')->where('id',$outlet)->exists()) { $this->error('Outlet not found.'); return self::INVALID; }
        $rows=DB::table('finance_reconciliations')->where('outlet_id',$outlet)->whereBetween('business_date',[$from,$to])
            ->whereIn('status',['DRAFT','POSTED'])->orderBy('business_date')->orderBy('id')->get();
        $result=['contract'=>'ERP-APK-FINANCE-COMPAT-V1-C03','mode'=>'READ_ONLY','outlet_id'=>$outlet,'from'=>$from,'to'=>$to,
            'database_writes'=>0,'device_completeness'=>'NOT_VERIFIED','rows'=>[],'current_count'=>0,'review_count'=>0];
        foreach($rows as $r) {
            try {
                $e=$guard->inspect($r);
                $links=Schema::hasTable('finance_v11_i11_sales_recon_links') ? DB::table('finance_v11_i11_sales_recon_links as l')
                    ->leftJoin('finance_general_postings as g','g.id','=','l.general_posting_id')->where('l.reconciliation_id',$r->id)
                    ->get(['l.general_posting_id','l.marking','g.status'])->all() : [];
                $posted=$r->status==='POSTED';
                foreach($links as $link) if($link->status==='POSTED') $posted=true;
                $locked=Schema::hasTable('finance_v1_i06_period_controls') ? DB::table('finance_v1_i06_period_controls')
                    ->where('company_code',$r->company_code)->where('period_ym',substr((string)$r->business_date,0,7))->value('is_locked') : null;
                $e['stored_pos_total']=$r->pos_total; $e['reconciliation_status']=$r->status; $e['gp_links']=$links;
                $e['period_locked']=$locked===null?null:(bool)$locked;
                $e['pos_delta']=$e['current_pos_total']===null?null:round((float)$e['current_pos_total']-(float)$r->pos_total,2);
                $e['action']=$e['status']==='CURRENT'?'VERIFY_DEVICE_CLOSING':($posted?'FINANCE_REVIEW_POSTED_ADJUSTMENT_OR_REVERSAL':($locked?'FINANCE_REVIEW_LOCKED_PERIOD':'DELETE_UNPOSTED_DRAFTS_REFRESH_SOURCE_REVIEW_ACTUAL'));
            } catch(\Throwable $ex) {
                $e=['reconciliation_id'=>(string)$r->id,'business_date'=>(string)$r->business_date,'status'=>'SOURCE_READ_FAILED','action'=>'STOP_AND_REVIEW','error_class'=>get_class($ex)];
            }
            $result['rows'][]=$e;
            if ($e['status']==='CURRENT') $result['current_count']++; else $result['review_count']++;
        }
        $result['status']=$rows->isEmpty()?'NO_DATA':($result['review_count']?'REVIEW_REQUIRED':'PASS_SERVER_SOURCE_CURRENT');
        $this->line(json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        return $result['status']==='PASS_SERVER_SOURCE_CURRENT'?self::SUCCESS:self::FAILURE;
    }
}
