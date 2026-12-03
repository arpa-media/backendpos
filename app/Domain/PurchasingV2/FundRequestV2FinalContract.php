<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use DomainException;

/** Pure finalisation rules: all comparisons use integer cents, never JS/PHP float. */
final class FundRequestV2FinalContract
{
    public static function amount(string $raw): string
    {
        return FundRequestV2TaxContract::money(FundRequestV2TaxContract::cents($raw));
    }

    public static function equal(string $a, string $b): bool
    {
        return FundRequestV2TaxContract::cents($a) === FundRequestV2TaxContract::cents($b);
    }

    /** @return array{classification:string,released:string,actual:string,difference:string} */
    public static function reconcile(string $released, string $actual, string $difference, string $classification, ?string $additional, ?string $refund): array
    {
        $r = self::asCents($released);
        $a = self::asCents($actual);
        $d = self::asCents($difference);
        $extra = self::asCents($additional ?? '0.00');
        $returned = self::asCents($refund ?? '0.00');
        $cmp = self::compare($a, $r);
        $expected = $cmp >= 0 ? self::subtract($a, $r) : self::subtract($r, $a);
        $expectedClass = $cmp > 0 ? 'KURANG' : ($cmp < 0 ? 'LEBIH' : 'SESUAI');
        if ($classification !== $expectedClass || $d !== $expected) {
            throw new DomainException('Klasifikasi dan nilai selisih tidak cocok dengan dana yang dirilis dan realisasi.');
        }
        if ($classification === 'KURANG' && ($extra !== $d || $returned !== '0')) {
            throw new DomainException('Tambahan dana belum sama dengan nominal kekurangan yang dikonfirmasi.');
        }
        if ($classification === 'LEBIH' && ($returned !== $d || $extra !== '0')) {
            throw new DomainException('Pengembalian belum sama dengan nominal kelebihan yang diverifikasi.');
        }
        if ($classification === 'SESUAI' && ($extra !== '0' || $returned !== '0')) {
            throw new DomainException('Realisasi sesuai tidak boleh memiliki tambahan/pengembalian dana.');
        }
        $net = self::subtract(self::plus($r, $extra), $returned);
        if ($net !== $a) throw new DomainException('Total transfer bersih tidak sama dengan realisasi aktual.');
        return ['classification'=>$classification,'released'=>self::money($r),
            'actual'=>self::money($a),'difference'=>self::money($d)];
    }

    /** Ensure signed invoice total is the sum of immutable realised line amounts. */
    public static function assertLineTotal(array $amounts,string $expected): void
    {
        if(!$amounts) throw new DomainException('Baris realisasi tidak boleh kosong.');
        $sum='0';
        foreach($amounts as $amount) {
            $sum=self::plus($sum,self::asCents((string)$amount));
        }
        if($sum!==self::asCents($expected)) {
            throw new DomainException('Total per item tidak cocok dengan nominal realisasi.');
        }
    }

    public static function assertTaxSnapshot(string $dpp,int $vatBps,int $withholdingBps,string $gross,string $ppn,string $pph): void
    {
        $amounts=FundRequestV2TaxContract::numbers($dpp,$vatBps,$withholdingBps,$gross);
        if (!self::equal($amounts['ppn_amount'],$ppn) || !self::equal($amounts['pph_amount'],$pph)) {
            throw new DomainException('Snapshot pajak sudah berubah; proses final dihentikan.');
        }
    }

    /** GL bridge I14 does not infer tax withholding transfer; stop until bank reconciliation supports it. */
    public static function assertPostingTax(string $pph): void
    {
        if (!self::equal($pph,'0.00')) {
            throw new DomainException('PPh bukan nol: wajib rekonsiliasi potongan/net transfer bank sebelum posting GL. Tidak boleh membuat jurnal yang tidak balance ekonomi.');
        }
    }

    private static function asCents(string $amount): string
    {
        return ltrim(FundRequestV2TaxContract::cents($amount),'0') ?: '0';
    }
    private static function money(string $cents): string
    {
        return FundRequestV2TaxContract::money($cents);
    }
    private static function compare(string $a,string $b): int
    {
        return strlen($a)<=>strlen($b) ?: strcmp($a,$b);
    }
    private static function plus(string $a,string $b): string
    {
        $i=strlen($a)-1;$j=strlen($b)-1;$carry=0;$out='';
        while($i>=0||$j>=0||$carry){$n=($i>=0?(int)$a[$i--]:0)+($j>=0?(int)$b[$j--]:0)+$carry;$out=(string)($n%10).$out;$carry=intdiv($n,10);}
        return ltrim($out,'0') ?: '0';
    }
    private static function subtract(string $a,string $b): string
    {
        if(self::compare($a,$b)<0) throw new DomainException('Saldo transfer tidak boleh negatif.');
        $i=strlen($a)-1;$j=strlen($b)-1;$borrow=0;$out='';
        while($i>=0){$n=(int)$a[$i--]-($j>=0?(int)$b[$j--]:0)-$borrow;$borrow=$n<0?1:0;$out=(string)($n<0?$n+10:$n).$out;}
        return ltrim($out,'0') ?: '0';
    }
}
