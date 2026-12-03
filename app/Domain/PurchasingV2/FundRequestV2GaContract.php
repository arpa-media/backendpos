<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use App\Support\PurchasingV2\FundRequestV2Estimate;
use DomainException;
use InvalidArgumentException;

/** Pure contract: GA never changes the original requester or request quantities. */
final class FundRequestV2GaContract
{
    public static function eligible(string $mode, string $category): bool
    {
        return $mode === 'PENGAJUAN' && in_array($category, ['ASSET','SERVICE'], true);
    }

    public static function assertEligible(string $mode, string $category): void
    {
        if (!self::eligible($mode,$category)) throw new DomainException('Delegasi GA hanya untuk Pengajuan Aset/Service.');
    }

    /** @param array<int,array<string,mixed>> $input @param iterable<object> $items */
    public static function pricedItems(array $input, iterable $items): array
    {
        $catalog = [];
        foreach ($items as $item) {
            if (isset($catalog[(string)$item->id])) throw new DomainException('Item PR duplikat.');
            $catalog[(string)$item->id] = $item;
        }
        if (!$catalog || count($input) !== count($catalog) || count($input) > 200) {
            throw new DomainException('Seluruh item PR harus diberi harga oleh GA.');
        }
        $seen=[];$rows=[];$amounts=[];
        foreach ($input as $entry) {
            if (!is_array($entry)) throw new DomainException('Harga item GA harus berupa array.');
            $id = (string)($entry['request_item_id']??'');
            if (!isset($catalog[$id]) || isset($seen[$id])) throw new DomainException('Item GA tidak sesuai PR atau duplikat.');
            $seen[$id]=true;$item=$catalog[$id];
            try { $amount=FundRequestV2Estimate::item((string)$item->qty,(string)($entry['estimated_unit_price']??'')); }
            catch (InvalidArgumentException $e) { throw new DomainException('Harga GA/Qty tidak valid.',0,$e); }
            $rows[]=['request_item_id'=>$id,'line_no'=>(int)$item->line_no,'qty'=>$amount['qty'],
                'estimated_unit_price'=>$amount['price'],'estimated_total'=>$amount['total']];
            $amounts[]=$amount['total'];
        }
        usort($rows,static fn($a,$b)=>$a['line_no']<=>$b['line_no']);
        $total=FundRequestV2Estimate::sum($amounts);
        if ($total==='0.00') throw new DomainException('Estimasi GA tidak boleh nol.');
        return ['items'=>$rows,'total'=>$total];
    }

    public static function vendor(string $name, string $warrantyNote, int $warrantyMonths, string $notes): array
    {
        $name=trim($name);$warrantyNote=trim($warrantyNote);$notes=trim($notes);
        if (strlen($name)<2 || strlen($name)>180) throw new DomainException('Nama vendor harus 2–180 karakter.');
        if ($warrantyMonths<0 || $warrantyMonths>240) throw new DomainException('Masa garansi di luar batas 0–240 bulan.');
        if (strlen($warrantyNote)>1000 || strlen($notes)>2000) throw new DomainException('Catatan GA terlalu panjang.');
        return ['vendor_name'=>$name,'warranty_months'=>$warrantyMonths,
            'warranty_note'=>$warrantyNote,'ga_notes'=>$notes];
    }
}
