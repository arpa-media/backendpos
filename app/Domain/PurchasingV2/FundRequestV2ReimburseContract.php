<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use DomainException;

/** Reimburse is NOT the purchase-order workflow: no PO, GR or AP provisional. */
final class FundRequestV2ReimburseContract
{
    public const CATEGORIES = ['PURCHASE','ASSET','SERVICE','TRANSPORT_ACCOMMODATION','RESEARCH_TRAINING'];
    public const STAGES = [
        'DRAFT' => ['SUBMIT'=>'SUBMITTED'],
        'SUBMITTED' => ['EXECUTIVE_APPROVE'=>'EXECUTIVE_APPROVED','EXECUTIVE_REJECT'=>'REJECTED_BY_EXECUTIVE'],
        'EXECUTIVE_APPROVED' => ['ROUTE_TO_GA'=>'GA_REVIEW','ROUTE_TO_FINANCE'=>'FINANCE_REVIEW'],
        'GA_REVIEW' => ['GA_SUBMIT'=>'FINANCE_REVIEW','GA_RETURN'=>'REJECTED_BY_GA'],
        'FINANCE_REVIEW' => ['REVIEWER_APPROVE'=>'FINANCE_APPROVAL','REVIEWER_REJECT'=>'REJECTED_BY_REVIEWER'],
        'FINANCE_APPROVAL' => ['APPROVER_APPROVE'=>'APPROVED_FOR_PAYMENT','APPROVER_REJECT'=>'FINANCE_REVIEW'],
        'APPROVED_FOR_PAYMENT' => ['RECORD_RELEASE'=>'PAID'],
        'REJECTED_BY_EXECUTIVE' => ['REVISE_REQUEST'=>'DRAFT'],
        'REJECTED_BY_GA' => ['REVISE_REQUEST'=>'DRAFT'],
        'REJECTED_BY_REVIEWER' => ['REVISE_REQUEST'=>'DRAFT'],
        'PAID' => [],
    ];
    /** Only P09-tagged claims use these stages. Historical I16 records are unchanged. */
    public const P09_STAGES = [
        'DRAFT' => ['SUBMIT'=>'REIMBURSE_AWAITING_TRANSFER'],
        'REIMBURSE_AWAITING_TRANSFER' => ['TRANSFER'=>'REIMBURSE_AWAITING_CONFIRMATION', 'REJECT'=>'REJECTED_BY_APPROVER'],
        'REJECTED_BY_APPROVER' => ['REVISE_REQUEST'=>'DRAFT'],
        'REIMBURSE_AWAITING_CONFIRMATION' => ['CONFIRM'=>'REIMBURSE_FINAL_REVIEW'],
        'REIMBURSE_CORRECTION' => ['RESUBMIT'=>'REIMBURSE_FINAL_REVIEW'],
        'REIMBURSE_FINAL_REVIEW' => ['APPROVE'=>'REIMBURSE_FINAL_APPROVAL','REJECT'=>'REIMBURSE_CORRECTION'],
        'REIMBURSE_FINAL_APPROVAL' => ['APPROVE'=>'COMPLETE','REJECT'=>'REIMBURSE_FINAL_REVIEW'],
        'COMPLETE' => [],
    ];
    public static function nextP09(string $status,string $action):string
    {
        $next=self::P09_STAGES[strtoupper($status)][strtoupper($action)]??null;
        if(!$next) throw new DomainException('Tahap Reimburse berubah. Muat ulang halaman.');
        return $next;
    }
    public static function next(string $status,string $action,string $category):string
    {
        $status=strtoupper(trim($status));$action=strtoupper(trim($action));$category=strtoupper(trim($category));
        if(!in_array($category,self::CATEGORIES,true)) throw new DomainException('Kategori reimburse tidak dikenal.');
        if(!isset(self::STAGES[$status][$action])) throw new DomainException('Transisi reimburse tidak valid.');
        $ga=in_array($category,['ASSET','SERVICE'],true);
        if($action==='ROUTE_TO_GA'&&!$ga) throw new DomainException('GA hanya untuk Aset/Service.');
        if($action==='ROUTE_TO_FINANCE'&&$ga) throw new DomainException('Aset/Service harus melalui GA.');
        if(in_array($action,['GA_SUBMIT','GA_RETURN'],true)&&!$ga) throw new DomainException('Kategori bukan aset/service.');
        return self::STAGES[$status][$action];
    }
    /** Avoid floats, preserve 24,500 and all cents. */
    public static function cents(string $value):int
    {
        if(!preg_match('/^(0|[1-9][0-9]{0,11})(?:\.([0-9]{1,2}))?$/D',$value,$m)) throw new DomainException('Nominal harus berupa desimal positif maksimal dua digit sen.');
        $n=(int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
        if($n<=0||$n>99999999999999) throw new DomainException('Nominal harus lebih besar dari nol.');
        return $n;
    }
    public static function money(int $cents):string
    {
        if($cents<0) throw new DomainException('Nominal negatif tidak valid.');
        return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT);
    }
    /** @return array{lines:array,total:string} */
    public static function lines(array $lines):array
    {
        if(count($lines)<1||count($lines)>100) throw new DomainException('Isi 1–100 item reimburse.');
        $normalized=[];$sum=0;
        foreach($lines as $i=>$row){
            $name=trim((string)($row['item_name']??''));$uom=trim((string)($row['uom']??''));
            $qty=(string)($row['qty']??'');$unit=(string)($row['paid_unit_price']??'');
            if(strlen($name)<2||strlen($name)>255||$uom===''||strlen($uom)>64) throw new DomainException('Nama item/UoM tidak valid.');
            if(!preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,4})?$/D',$qty)) throw new DomainException('Qty tidak valid.');
            [$integer,$fraction]=array_pad(explode('.',$qty,2),2,'');
            $qty4=(int)$integer*10000+(int)str_pad($fraction,4,'0');
            if($qty4<=0) throw new DomainException('Qty harus positif.');
            $price=self::cents($unit);
            $multiply=$qty4*$price;
            if(!is_int($multiply)||$multiply>PHP_INT_MAX-5000) throw new DomainException('Nominal terlalu besar.');
            // Round HALF_UP to cents, explicitly, not whole rupiah.
            $lineCents=intdiv($multiply+5000,10000);
            if($lineCents<=0||$lineCents>99999999999999) throw new DomainException('Total item tidak valid.');
            $sum+=$lineCents;
            if($sum>99999999999999) throw new DomainException('Total melebihi batas.');
            $normalized[]=['line_no'=>$i+1,'item_name'=>$name,'uom'=>$uom,'qty'=> $integer.'.'.str_pad($fraction,4,'0'),
                'paid_unit_price'=>self::money($price),'paid_total'=>self::money($lineCents),
                'notes'=>substr(trim((string)($row['notes']??'')),0,1000)];
        }
        return ['lines'=>$normalized,'total'=>self::money($sum)];
    }
}
