<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use DomainException;

/** I12 pure rule set: integer decimal cents, no float, no rounded thousands. */
final class FundRequestV2SurplusContract
{
    public static function surplus(string $released, string $actual, string $difference, string $classification): string
    {
        if ($classification !== 'LEBIH') throw new DomainException('Hanya realisasi LEBIH dapat mengajukan pengembalian.');
        $release = self::clean(FundRequestV2ShortfallContract::cents($released));
        $spent = self::clean(FundRequestV2ShortfallContract::cents($actual));
        $delta = self::clean(FundRequestV2ShortfallContract::cents($difference));
        if (self::compare($release, $spent) <= 0 || $delta === '0') {
            throw new DomainException('Dana release tidak memiliki sisa positif.');
        }
        if (self::subtract($release, $spent) !== $delta) {
            throw new DomainException('Selisih kelebihan harus sama dengan release dikurangi realisasi.');
        }
        return FundRequestV2ShortfallContract::amount($difference);
    }

    public static function matchingAmount(string $expected, string $claimed): string
    {
        if (!FundRequestV2ShortfallContract::equal($expected, $claimed)
            || FundRequestV2ShortfallContract::equal($expected, '0.00')) {
            throw new DomainException('Jumlah pengembalian tidak sama dengan sisa dana yang disetujui.');
        }
        return FundRequestV2ShortfallContract::amount($claimed);
    }

    public static function stage(string $operation, string $status, string $classification, string $mode, string $category): void
    {
        $allowed = [
            'PROPOSE' => ['REALIZATION_SUBMITTED'],
            'DECIDE' => ['SURPLUS_RETURN_PENDING'],
            'UPLOAD' => ['SURPLUS_RETURN_VERIFICATION'],
            'VERIFY' => ['SURPLUS_RETURN_VERIFICATION'],
            'CORRECT' => ['SURPLUS_RETURN_VERIFICATION'],
        ];
        if (!isset($allowed[$operation]) || !in_array($status, $allowed[$operation], true)
            || $classification !== 'LEBIH' || $mode !== 'PENGAJUAN'
            || !in_array($category, ['PURCHASE','TRANSPORT_ACCOMMODATION','RESEARCH_TRAINING'], true)) {
            throw new DomainException('Tahapan pengembalian tidak sesuai jenis, status atau kategori pengajuan.');
        }
    }

    public static function permission(string $operation): string
    {
        return match ($operation) {
            'PROPOSE' => 'CLASSIFY_SURPLUS',
            'DECIDE' => 'APPROVE_RETURN',
            'UPLOAD' => 'REALIZATION_CONFIRM',
            'VERIFY' => 'VERIFY_RETURN',
            'CORRECT' => 'RETURN_CORRECTION',
            default => throw new DomainException('Aksi pengembalian tidak dikenal.'),
        };
    }

    public static function statementRef(string $value): string
    {
        return FundRequestV2ShortfallContract::transferRef($value);
    }

    public static function note(string $value, bool $required = false, int $max = 2000): string
    {
        $v=trim($value);
        if (($required && strlen($v) < 5) || strlen($v) > $max) {
            throw new DomainException('Alasan koreksi/penolakan wajib minimal 5 karakter dan tidak melebihi batas.');
        }
        return $v;
    }

    private static function clean(string $value): string { $v=ltrim($value,'0');return $v===''?'0':$v; }
    private static function compare(string $a,string $b): int {
        return strlen($a)<=>strlen($b) ?: strcmp($a,$b);
    }
    private static function subtract(string $a, string $b): string
    {
        if (self::compare($a,$b)<0) throw new DomainException('Pengurangan dana tidak boleh negatif.');
        $i=strlen($a)-1; $j=strlen($b)-1; $carry=0; $out='';
        while ($i>=0 || $j>=0) {
            $d=(int)($i>=0?$a[$i--]:0)-(int)($j>=0?$b[$j--]:0)-$carry;
            $carry=$d<0?1:0;
            $out=($d<0?$d+10:$d).$out;
        }
        return self::clean($out);
    }
}
