<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use DomainException;

/** I13 pure integer-cent tax calculation. A rate in basis points is deliberately supplied by Finance. */
final class FundRequestV2TaxContract
{
    public const DOCUMENT_TYPES = ['NPWP', 'KTP', 'FAKTUR', 'FAKTUR_PAJAK', 'NOTA_KWITANSI', 'LAINNYA']; // ERP_PD_FLOW_V2_I09_DOC_TYPES
    public const REVIEW_STATUSES = ['AWAITING_DOCUMENTS','READY_APPROVAL','APPROVED','REJECTED'];
    // Tax approval is a sidecar. Keep pending tax tasks visible while the independent
    // surplus/shortfall money workflow is awaiting its own approvals and evidence.
    public const ACTIVE_REALIZATION_STATUSES = [
        'REALIZATION_SUBMITTED', 'SHORTFALL_APPROVAL', 'SHORTFALL_RELEASED',
        'SURPLUS_RETURN_PENDING', 'SURPLUS_RETURN_VERIFICATION', 'FINAL_REVIEW',
    ];

    public static function assertStage(string $status,string $mode,string $category): void
    {
        if (!in_array($status,self::ACTIVE_REALIZATION_STATUSES,true)
            || $mode!=='PENGAJUAN'
            || !in_array($category,['PURCHASE','TRANSPORT_ACCOMMODATION','RESEARCH_TRAINING'],true)) {
            throw new DomainException('Review pajak I13 hanya untuk realisasi aktif non-GA. Aset/Service menunggu I15.');
        }
    }

    public static function documents(array $types): array
    {
        if (count($types)>6) throw new DomainException('Jenis dokumen pajak tidak dikenal.'); // ERP_PD_FLOW_V2_I09_MAX_DOCS
        $clean=[];
        foreach ($types as $type) {
            if (!is_string($type) || !in_array($type,self::DOCUMENT_TYPES,true)) {
                throw new DomainException('Jenis dokumen pajak harus NPWP/KTP/FAKTUR/FAKTUR_PAJAK/NOTA_KWITANSI/LAINNYA.');
            }
            $clean[$type]=true;
        }
        return array_keys($clean);
    }

    public static function numbers(string $dpp, int $ppnBps,int $pphBps,string $actual): array
    {
        if ($ppnBps<0||$ppnBps>10000||$pphBps<0||$pphBps>10000) {
            throw new DomainException('Tarif pajak harus 0–10000 basis points.');
        }
        $base=self::cents($dpp);
        $vat=self::percent($base,$ppnBps);
        $withholding=self::percent($base,$pphBps);
        $gross=self::plus($base,$vat);
        $actualCents=self::cents($actual);
        if (self::cmp($gross,$actualCents)!==0) {
            throw new DomainException('DPP + PPN harus sama persis dengan nilai invoice/realisasi aktual I10. Jangan menghitung PPN dua kali.');
        }
        if (self::cmp($gross,$withholding)<0) throw new DomainException('PPh tidak boleh melebihi total invoice.');
        return ['dpp'=>self::money($base),'ppn_rate_bps'=>$ppnBps,'ppn_amount'=>self::money($vat),
            'pph_rate_bps'=>$pphBps,'pph_amount'=>self::money($withholding),
            'invoice_total'=>self::money($gross),'net_after_withholding'=>self::money(self::minus($gross,$withholding))];
    }

    public static function cents(string $value): string
    {
        $value=trim($value);
        if (preg_match('/^\d{1,18}(?:\.\d{1,2})?$/D',$value)!==1) {
            throw new DomainException('Nominal harus angka IDR nonnegatif dengan maksimal dua desimal.');
        }
        [$whole,$dec]=array_pad(explode('.',$value,2),2,'');
        return self::strip(ltrim($whole,'0').str_pad($dec,2,'0'));
    }

    public static function money(string $cents): string
    {
        $cents=self::strip($cents);
        return (strlen($cents)>2?substr($cents,0,-2):'0').'.'.str_pad(substr($cents,-2),2,'0',STR_PAD_LEFT);
    }

    private static function percent(string $value,int $bps): string
    {
        if ($bps===0 || $value==='0') return '0';
        $carry=0;$product='';
        for ($i=strlen($value)-1;$i>=0;$i--) {
            $n=((int)$value[$i])*$bps+$carry;
            $product=(string)($n%10).$product;
            $carry=intdiv($n,10);
        }
        if ($carry) $product=(string)$carry.$product;
        $remain=0;$quotient='';
        foreach (str_split($product) as $digit) {
            $n=$remain*10+(int)$digit;
            $quotient.=(string)intdiv($n,10000);
            $remain=$n%10000;
        }
        $quotient=self::strip($quotient);
        return $remain>=5000?self::plus($quotient,'1'):$quotient;
    }

    private static function plus(string $a,string $b): string
    {
        $i=strlen($a)-1;$j=strlen($b)-1;$carry=0;$result='';
        while($i>=0||$j>=0||$carry) {
            $v=($i>=0?(int)$a[$i--]:0)+($j>=0?(int)$b[$j--]:0)+$carry;
            $result=(string)($v%10).$result;$carry=intdiv($v,10);
        }
        $result=self::strip($result);
        if (strlen($result)>20) throw new DomainException('Nilai pajak melampaui presisi database.');
        return $result;
    }

    private static function minus(string $a,string $b): string
    {
        if(self::cmp($a,$b)<0) throw new DomainException('Nominal netto tidak boleh negatif.');
        $i=strlen($a)-1;$j=strlen($b)-1;$borrow=0;$result='';
        while($i>=0){$v=(int)$a[$i--]-($j>=0?(int)$b[$j--]:0)-$borrow;$borrow=$v<0?1:0;$result=(string)($v<0?$v+10:$v).$result;}
        return self::strip($result);
    }
    private static function strip(string $v): string {return ltrim($v,'0')?:'0';}
    private static function cmp(string $a,string $b): int
    {
        $a=self::strip($a);$b=self::strip($b);
        return strlen($a)<=>strlen($b) ?: strcmp($a,$b);
    }
}
