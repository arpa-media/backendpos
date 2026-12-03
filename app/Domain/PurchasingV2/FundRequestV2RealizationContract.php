<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use App\Support\PurchasingV2\FundRequestV2Estimate;
use DomainException;
use InvalidArgumentException;

/** Pure decimal and classification policy. The server never trusts browser totals. */
final class FundRequestV2RealizationContract
{
    public static function money(string $value): string
    {
        try {
            return FundRequestV2OrderContract::money(trim($value));
        } catch (DomainException $e) {
            throw new DomainException('Nominal realisasi tidak valid (maksimum 18 digit dan 2 desimal).', 0, $e);
        }
    }

    /** @param array<int, array<string,mixed>> $incoming @param iterable<object> $requestItems */
    public static function lines(array $incoming, iterable $requestItems): array
    {
        if (!$incoming || count($incoming) > 200) throw new DomainException('Realisasi harus terdiri atas 1–200 item.');
        $master=[];
        foreach ($requestItems as $item) {
            $id=(string)$item->id;
            if ($id==='' || isset($master[$id])) throw new DomainException('Master baris pengajuan tidak konsisten.');
            $master[$id]=$item;
        }
        if (count($master) !== count($incoming)) {
            throw new DomainException('Seluruh item pengajuan harus dikonfirmasi tepat satu kali.');
        }
        $seen=[]; $lines=[]; $amounts=[];
        foreach ($incoming as $entry) {
            if (!is_array($entry)) throw new DomainException('Struktur item realisasi tidak valid.');
            $itemId=(string)($entry['request_item_id']??'');
            if (!isset($master[$itemId]) || isset($seen[$itemId])) {
                throw new DomainException('Item realisasi duplikat atau tidak terkait dengan pengajuan.');
            }
            $seen[$itemId]=true;
            $qtyRaw=trim((string)($entry['actual_qty']??''));
            if (!preg_match('/^\d{1,6}(?:\.\d{1,4})?$/D',$qtyRaw)) {
                throw new DomainException('Qty realisasi harus 0–999999.9999 dengan maksimal 4 desimal.');
            }
            $qty=self::normalizeQty($qtyRaw);
            $amount=self::money((string)($entry['actual_amount']??''));
            if ($qty==='0.0000' && $amount!=='0.00') {
                throw new DomainException('Nominal realisasi wajib 0 jika Qty realisasi 0.');
            }
            $note=trim((string)($entry['note']??''));
            if (strlen($note)>500) throw new DomainException('Catatan item maksimal 500 karakter.');
            $masterLine=$master[$itemId];
            $lines[]=['request_item_id'=>$itemId,'line_no'=>(int)$masterLine->line_no,
                'name'=>(string)$masterLine->item_name,'uom'=>(string)$masterLine->uom,
                'requested_qty'=>(string)$masterLine->qty,'actual_qty'=>$qty,
                'actual_amount'=>$amount,'note'=>$note];
            $amounts[]=$amount;
        }
        usort($lines,fn($a,$b)=>$a['line_no']<=>$b['line_no']);
        try { $total=FundRequestV2Estimate::sum($amounts); }
        catch (InvalidArgumentException $e) { throw new DomainException('Total realisasi terlalu besar.',0,$e); }
        return ['lines'=>$lines,'actual_total'=>$total];
    }

    /** @return array{classification:string,difference:string,released_amount:string,actual_total:string} */
    public static function difference(string $released, string $actual): array
    {
        $released=self::money($released);$actual=self::money($actual);
        $a=self::cents($actual);$b=self::cents($released);
        $compare=self::compareDigits($a,$b);
        $classification=$compare===0?'SESUAI':($compare>0?'KURANG':'LEBIH');
        $difference=$compare>=0?self::subtractDigits($a,$b):self::subtractDigits($b,$a);
        return ['classification'=>$classification,'difference'=>self::fromCents($difference),
            'released_amount'=>$released,'actual_total'=>$actual];
    }

    public static function assertConfirmation(array $delta,string $confirmed,string $difference): void
    {
        $confirmed=strtoupper(trim($confirmed));
        if ($confirmed!==$delta['classification']) {
            throw new DomainException('Pilihan sesuai/kurang/lebih tidak cocok dengan perhitungan dana.');
        }
        if (self::money($difference)!==$delta['difference']) {
            throw new DomainException('Nominal selisih harus sama persis dengan perhitungan backend.');
        }
    }

    private static function normalizeQty(string $qty): string
    {
        [$w,$f]=array_pad(explode('.',$qty,2),2,'');
        return (ltrim($w,'0')?:'0').'.'.str_pad($f,4,'0');
    }
    private static function cents(string $amount): string
    {
        [$w,$f]=explode('.',$amount,2);
        return ltrim($w.$f,'0')?:'0';
    }
    private static function compareDigits(string $a,string $b): int
    {
        return strlen($a)<=>strlen($b) ?: strcmp($a,$b);
    }
    private static function subtractDigits(string $larger,string $smaller): string
    {
        if (self::compareDigits($larger,$smaller)<0) throw new DomainException('Pengurangan dana tidak valid.');
        $borrow=0;$result='';
        for ($i=strlen($larger)-1,$j=strlen($smaller)-1;$i>=0;$i--,$j--) {
            $digit=(int)$larger[$i]-$borrow-($j>=0?(int)$smaller[$j]:0);
            $borrow=$digit<0?1:0;
            if ($borrow) $digit+=10;
            $result=(string)$digit.$result;
        }
        return ltrim($result,'0')?:'0';
    }
    private static function fromCents(string $cents): string
    {
        $cents=str_pad($cents,3,'0',STR_PAD_LEFT);
        return substr($cents,0,-2).'.'.substr($cents,-2);
    }
}
