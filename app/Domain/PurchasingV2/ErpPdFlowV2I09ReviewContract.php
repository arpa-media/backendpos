<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use App\Support\PurchasingV2\FundRequestV2Estimate;
use DomainException;
use InvalidArgumentException;

/** Exact-cent reviewer proposal; no mutation of I10 realisation/settlement/GL. */
final class ErpPdFlowV2I09ReviewContract
{
    public static function normalize(array $input, iterable $items, string $requesterActual, iterable $requesterLines): array
    {
        $baseline=[];
        foreach ($requesterLines as $original) {
            $baseline[(string)$original->request_item_id]=$original;
        }
        $master=[];
        foreach ($items as $item) {
            $id=(string)$item->id;
            if ($id==='' || isset($master[$id])) throw new DomainException('Master item tidak konsisten.');
            $master[$id]=$item;
        }
        $entries=$input['lines']??null;
        if (!is_array($entries) || !array_is_list($entries) || !$entries || count($entries)>200
            || count($entries)!==count($master)) throw new DomainException('Semua item pengajuan (1–200) harus direview tepat satu kali.');
        $normalized=[];$amounts=[];$seen=[];$itemsChanged=false;
        foreach ($entries as $entry) {
            if (!is_array($entry)) throw new DomainException('Struktur baris tidak valid.');
            $id=(string)($entry['request_item_id']??'');
            if (!isset($master[$id]) || isset($seen[$id])) throw new DomainException('Item tidak termasuk pengajuan atau duplikat.');
            $seen[$id]=true;
            $qty=trim((string)($entry['actual_qty']??''));
            if (preg_match('/^\d{1,6}(?:\.\d{1,4})?$/D',$qty)!==1) throw new DomainException('Qty review tidak valid (maksimal 4 desimal).');
            $amount=self::money((string)($entry['adjusted_amount']??''));
            if (preg_match('/^0+(?:\.0+)?$/D',$qty)===1 && $amount!=='0.00') {
                throw new DomainException('Nominal wajib nol jika Qty review nol.');
            }
            $note=trim((string)($entry['note']??''));
            if (mb_strlen($note)>500) throw new DomainException('Catatan item maksimal 500 karakter.');
            $previous=$baseline[$id]??null;
            if (!$previous) throw new DomainException('Baris realisasi requester belum lengkap.');
            if (self::quantityUnits($qty)!==self::quantityUnits((string)$previous->actual_qty)
                || $amount!==self::money((string)$previous->actual_amount)) $itemsChanged=true;
            $normalized[]=['request_item_id'=>$id,'actual_qty'=>$qty,
                'adjusted_amount'=>$amount,'note'=>$note,
                'item_name'=>(string)$master[$id]->item_name,
                'line_no'=>(int)$master[$id]->line_no];
            $amounts[]=$amount;
        }
        usort($normalized,static fn($a,$b)=>$a['line_no']<=>$b['line_no']);
        try {$total=FundRequestV2Estimate::sum($amounts);}
        catch (InvalidArgumentException $e) {throw new DomainException('Total reviewer melebihi kapasitas DB.',0,$e);}
        $dpp=self::money((string)($input['dpp']??''));
        $vat=(int)($input['ppn_rate_bps']??-1);
        $pph=(int)($input['pph_rate_bps']??-1);
        // Reuse canonical I13 half-up basis-point tax, not PHP float.
        $tax=FundRequestV2TaxContract::numbers($dpp,$vat,$pph,$total);
        $discount=self::money((string)($input['discount_amount']??'0.00'));
        $deduction=self::money((string)($input['deduction_amount']??'0.00'));
        $documents=FundRequestV2TaxContract::documents($input['required_documents']??[]);
        $note=trim((string)($input['reviewer_note']??''));
        if (mb_strlen($note)>2000) throw new DomainException('Catatan reviewer maksimal 2000 karakter.');
        $source=self::money($requesterActual);
        $status=$source===$total && !$itemsChanged?'ALIGNED':'CORRECTION_REQUIRED';
        if ($status==='CORRECTION_REQUIRED' && mb_strlen($note)<10) {
            throw new DomainException('Jika total diubah, reviewer wajib menjelaskan koreksi (minimal 10 karakter).');
        }
        return ['lines'=>$normalized,'requester_actual_total'=>$source,
            'reviewed_actual_total'=>$total,'discount_amount'=>$discount,
            'deduction_amount'=>$deduction,'dpp'=>$dpp,'ppn_rate_bps'=>$vat,
            'pph_rate_bps'=>$pph,'ppn_amount'=>$tax['ppn_amount'],
            'pph_amount'=>$tax['pph_amount'],'net_after_withholding'=>$tax['net_after_withholding'],
            'required_documents'=>$documents,'reviewer_note'=>$note,
            'items_changed'=>$itemsChanged,'status'=>$status];
    }

    private static function quantityUnits(string $value):string
    {
        if (preg_match('/^\d{1,6}(?:\.\d{1,4})?$/D',$value)!==1) {
            throw new DomainException('Qty baseline tidak valid.');
        }
        [$whole,$fraction]=array_pad(explode('.',$value,2),2,'');
        return ltrim($whole.str_pad($fraction,4,'0'),'0')?:'0';
    }

    public static function money(string $value): string
    {
        return FundRequestV2TaxContract::money(FundRequestV2TaxContract::cents($value));
    }
}
