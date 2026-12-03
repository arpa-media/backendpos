<?php

declare(strict_types=1);
namespace App\Services\Cogs\V10;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Explicit, audited period gate. Missing month is CLOSED, not implicitly OPEN. */
final class I15PeriodService
{
    public function month(string $date): string
    {
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if (!$d || $d->format('Y-m-d')!==$date) throw new DomainException('INVALID_BUSINESS_DATE');
        return substr($date,0,7);
    }
    public function status(string $company,string $date): array
    {
        $month=$this->month($date);
        $row=DB::table('cogs_v10_i15_period_controls')->where('company_code',$company)->where('period_month',$month)->first();
        return ['company_code'=>$company,'month'=>$month,'status'=>$row?(string)$row->status:'LOCKED',
            'registered'=>(bool)$row,'updated_at'=>$row?(string)$row->updated_at:null];
    }
    public function assertOpen(string $company,string $date,bool $lock=true): object
    {
        $month=$this->month($date);
        $q=DB::table('cogs_v10_i15_period_controls')->where('company_code',$company)->where('period_month',$month);
        $row=($lock ? $q->lockForUpdate() : $q)->first();
        if (!$row || (string)$row->status!=='OPEN') throw new DomainException('ACCOUNTING_PERIOD_LOCKED_OR_NOT_OPEN:'.$company.':'.$month);
        return $row;
    }
    /** Console-only explicit open/lock; must run outside a transaction owned by another process. */
    public function change(string $company,string $month,string $action,string $reason,?string $actor=null): array
    {
        $company=strtoupper(trim($company));
        if (!in_array($company,['BKJB','MDMF','APB'],true)) throw new DomainException('UNSUPPORTED_COMPANY');
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$month)) throw new DomainException('INVALID_MONTH');
        $status=match(strtolower($action)) {'open'=>'OPEN','lock'=>'LOCKED',default=>throw new DomainException('INVALID_PERIOD_ACTION')};
        if (mb_strlen(trim($reason))<8) throw new DomainException('PERIOD_CHANGE_REASON_MIN_8_CHARS');
        return DB::transaction(function () use($company,$month,$status,$reason,$actor): array {
            // Lock company scope and period to serialize open/lock with HPP posting per outlet.
            $query=DB::table('cogs_v10_i15_period_controls')->where('company_code',$company)->where('period_month',$month);
            $row=(clone $query)->lockForUpdate()->first();
            $before=$row?(string)$row->status:'LOCKED';
            if ($row && $before===$status) return ['company_code'=>$company,'month'=>$month,'status'=>$status,'idempotent'=>true];
            $now=now();
            if ($row) (clone $query)->update(['status'=>$status,'revision'=>(int)$row->revision+1,'updated_at'=>$now]);
            else DB::table('cogs_v10_i15_period_controls')->insert([
                'id'=>(string)Str::ulid(),'company_code'=>$company,'period_month'=>$month,'status'=>$status,
                'revision'=>1,'created_at'=>$now,'updated_at'=>$now,
            ]);
            DB::table('cogs_v10_i15_period_events')->insert([
                'id'=>(string)Str::ulid(),'company_code'=>$company,'period_month'=>$month,
                'before_status'=>$before,'after_status'=>$status,'reason'=>trim($reason),
                'actor_label'=>$actor?:'SERVER_CLI','created_at'=>$now,
            ]);
            return ['company_code'=>$company,'month'=>$month,'status'=>$status,'idempotent'=>false];
        },3);
    }
}
