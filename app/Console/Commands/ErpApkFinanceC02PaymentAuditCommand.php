<?php

namespace App\Console\Commands;

use App\Support\CanonicalPaymentC02 as Payment;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ErpApkFinanceC02PaymentAuditCommand extends Command
{
    protected $signature = 'erp:apk-finance:c02-audit {--from= : UTC inclusive YYYY-MM-DD} {--to= : UTC exclusive YYYY-MM-DD} {--outlet= : Exact outlet ID (optional)}';
    protected $description = 'Read-only raw POS payment evidence audit (UTC; not a business-date report or posting).';

    public function handle(): int
    {
        $from = (string) $this->option('from'); $to = (string) $this->option('to');
        foreach ([$from,$to] as $d) {
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d, new \DateTimeZone('UTC'));
            if (!$dt || $dt->format('Y-m-d') !== $d) { $this->error('Use --from and --to YYYY-MM-DD UTC.'); return self::INVALID; }
        }
        $days = (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days;
        if ($from >= $to || $days > 31) { $this->error('Require 1–31 UTC days, exclusive --to.'); return self::INVALID; }
        $type = Payment::rowTypeSql();
        $amount = Payment::amountSql();
        $q = DB::table('sales as s')->leftJoin('sale_payments as sp','sp.sale_id','=','s.id')
            ->leftJoin('payment_methods as pm','pm.id','=','sp.payment_method_id')
            ->whereNull('s.deleted_at')->where('s.status','PAID')
            ->where('s.created_at','>=',$from.' 00:00:00')->where('s.created_at','<',$to.' 00:00:00')
            ->when(trim((string)$this->option('outlet')) !== '',fn($q)=>$q->where('s.outlet_id',(string)$this->option('outlet')))
            ->select('s.id','s.outlet_id','s.grand_total','s.change_total','s.payment_method_type')
            ->selectRaw('COUNT(sp.id) as rows_count')
            ->selectRaw("SUM($amount) as net_payment")
            ->selectRaw("SUM(CASE WHEN $type = 'CASH' THEN GREATEST(COALESCE(sp.amount,0),0) ELSE 0 END) as cash_tender")
            ->selectRaw("SUM(CASE WHEN $type NOT IN ('CASH','CARD','QRIS','BANK_TRANSFER','OTHER') THEN 1 ELSE 0 END) as unknown_type")
            ->selectRaw("SUM(CASE WHEN COALESCE(TRIM(s.payment_method_type),'') <> '' AND COALESCE(TRIM(pm.type),'') <> '' AND ".Payment::typeSql('s.payment_method_type',"''","''")." <> ".Payment::typeSql('pm.type',"''","''")." THEN 1 ELSE 0 END) as type_conflict")
            ->groupBy('s.id','s.outlet_id','s.grand_total','s.change_total','s.payment_method_type');
        $result = ['contract'=>'ERP-APK-FINANCE-COMPAT-V1-C02','mode'=>'READ_ONLY','utc_from'=>$from,'utc_to_exclusive'=>$to,'outlet'=>$this->option('outlet'),'database_writes'=>0,'sales_count'=>0,'grand_total'=>0,'net_payment'=>0,'issue_counts'=>[],'samples'=>[]];
        foreach ($q->cursor() as $r) {
            $result['sales_count']++; $result['grand_total']+=(int)$r->grand_total; $result['net_payment']+=(int)$r->net_payment;
            $issues=[];
            if ((int)$r->rows_count===0) $issues[]='MISSING_PAYMENT_ROWS_GRAND_FALLBACK';
            if ((int)$r->rows_count>1) $issues[]='LEGACY_SPLIT_REVIEW';
            if ((int)$r->unknown_type>0) $issues[]='UNKNOWN_TYPE';
            if ((int)$r->rows_count===1 && (int)$r->type_conflict>0) $issues[]='MASTER_TYPE_DIFFERS_FROM_SNAPSHOT';
            if ((int)$r->net_payment!==(int)$r->grand_total) $issues[]='PAYMENT_GRAND_MISMATCH';
            if ((int)$r->rows_count>0 && (int)$r->change_total>(int)$r->cash_tender) $issues[]='CHANGE_EXCEEDS_CASH_TENDER';
            foreach($issues as $issue) $result['issue_counts'][$issue]=($result['issue_counts'][$issue]??0)+1;
            if ($issues && count($result['samples'])<30) $result['samples'][]=['sale_id'=>$r->id,'outlet_id'=>$r->outlet_id,'grand_total'=>(int)$r->grand_total,'net_payment'=>(int)$r->net_payment,'issues'=>$issues];
        }
        $result['status']=$result['sales_count']===0?'NO_DATA':($result['issue_counts']?'REVIEW_REQUIRED':'PASS_RAW_PAYMENT_EVIDENCE');
        $this->line(json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        return $result['status']==='PASS_RAW_PAYMENT_EVIDENCE'?self::SUCCESS:self::FAILURE;
    }
}
