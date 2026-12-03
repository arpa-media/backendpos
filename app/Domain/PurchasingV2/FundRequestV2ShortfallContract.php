<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use App\Support\PurchasingV2\FundRequestV2PermissionCatalog as Catalog;
use DomainException;

/** Pure, deterministic I11 contract. Values use integer cents (never floats). */
final class FundRequestV2ShortfallContract
{
    private const MAX_CENTS = '99999999999999999999'; // decimal(20,2) => 18 integer places

    /** Confirm I10's immutable deficit from primary release and actual invoice. */
    public static function required(string $release, string $actual, string $classification, string $confirmedDifference): string
    {
        return self::shortfall($release,$actual,$confirmedDifference,$classification);
    }

    public static function transfer(string $required, string $actual): string
    {
        if (self::amount($required)==='0.00' || !self::equal($required,$actual)) {
            throw new DomainException('Nominal transfer tambahan harus sama persis dengan kekurangan yang disetujui.');
        }
        return self::amount($actual);
    }

    public static function totalFunded(string $initial, string $additional, string $actual): void
    {
        self::shortfall($initial,$actual,$additional,'KURANG');
    }

    public static function note(string $note, int $min=0, int $max=2000): string
    {
        $note=trim($note);
        if (strlen($note)<$min || strlen($note)>$max) throw new DomainException('Catatan atau alasan tidak memenuhi panjang yang ditentukan.');
        return $note;
    }

    public static function cents(string $input): string
    {
        $value = trim($input);
        if (preg_match('/^\d{1,18}(?:\.\d{1,2})?$/D', $value) !== 1) {
            throw new DomainException('Nominal harus angka IDR nonnegatif hingga 2 desimal.');
        }
        [$whole,$decimal] = array_pad(explode('.',$value,2),2,'');
        $whole = ltrim($whole,'0');
        $whole = $whole === '' ? '0' : $whole;
        return $whole . str_pad($decimal,2,'0');
    }

    public static function amount(string $value): string
    {
        $cents = self::cents($value);
        $cents = ltrim($cents,'0');
        $cents = $cents === '' ? '0' : $cents;
        $whole = strlen($cents) <= 2 ? '0' : substr($cents,0,-2);
        return $whole . '.' . str_pad(substr($cents,-2),2,'0',STR_PAD_LEFT);
    }

    public static function shortfall(string $released, string $actual, string $difference, string $classification): string
    {
        if ($classification !== 'KURANG') throw new DomainException('Hanya realisasi KURANG dapat meminta tambahan dana.');
        $initial = self::cents($released);
        $spent = self::cents($actual);
        $delta = self::cents($difference);
        if (self::compare($spent,$initial) <= 0 || self::compare($delta,'0') <= 0) {
            throw new DomainException('Realisasi tidak menunjukkan kekurangan dana.');
        }
        if (self::subtract($spent,$initial) !== self::strip($delta)) {
            throw new DomainException('Selisih tidak sesuai nominal realisasi awal dan release.');
        }
        return self::amount($difference);
    }

    public static function equal(string $a,string $b): bool
    {
        return self::strip(self::cents($a)) === self::strip(self::cents($b));
    }

    public static function transferRef(string $reference): string
    {
        $reference = trim($reference);
        if (strlen($reference) < 4 || strlen($reference) > 120
            || preg_match('/^[a-zA-Z0-9._:\/\- ]+$/D', $reference) !== 1) {
            throw new DomainException('Referensi transfer harus 4–120 karakter yang aman.');
        }
        return strtoupper($reference);
    }

    public static function eventFingerprint(array $payload): string
    {
        return hash('sha256',json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }

    public static function bankPermission(string $operation): string
    {
        return match ($operation) {
            'PROPOSE' => 'CLASSIFY_SHORTFALL',
            // I02 reserves SHORTFALL_REJECT as the approver-class permission for this stage.
            'DECIDE' => 'SHORTFALL_REJECT',
            'RELEASE' => 'SHORTFALL_RELEASE',
            'CONFIRM' => 'REALIZATION_CONFIRM',
            default => throw new DomainException('Aksi shortfall tidak dikenal.'),
        };
    }

    public static function assertStage(string $operation,string $status,string $classification,string $mode,string $category): void
    {
        $allowed = [
            'PROPOSE' => ['REALIZATION_SUBMITTED'],
            'DECIDE' => ['SHORTFALL_APPROVAL'],
            'RELEASE' => ['SHORTFALL_APPROVAL'],
            'CONFIRM' => ['SHORTFALL_RELEASED'],
        ];
        if (!isset($allowed[$operation]) || !in_array($status,$allowed[$operation],true)
            || $mode !== 'PENGAJUAN' || $classification !== 'KURANG'
            || in_array($category,['ASSET','SERVICE'],true)
            || !in_array($category,['PURCHASE','TRANSPORT_ACCOMMODATION','RESEARCH_TRAINING'],true)) {
            throw new DomainException('Status, kategori, atau jenis realisasi tidak memenuhi alur I11.');
        }
    }

    private static function strip(string $n): string
    {
        $n=ltrim($n,'0');return $n===''?'0':$n;
    }
    private static function compare(string $a,string $b): int
    {
        $a=self::strip($a);$b=self::strip($b);
        return strlen($a)<=>strlen($b) ?: strcmp($a,$b);
    }
    private static function subtract(string $a,string $b): string
    {
        $a=self::strip($a);$b=self::strip($b);
        if (self::compare($a,$b)<0) throw new DomainException('Nominal pengurangan negatif.');
        $i=strlen($a)-1;$j=strlen($b)-1;$borrow=0;$result='';
        while ($i>=0 || $j>=0) {
            $x=$i>=0?(int)$a[$i--]:0;
            $y=$j>=0?(int)$b[$j--]:0;
            $d=$x-$y-$borrow;$borrow=$d<0?1:0;
            $result=(string)($d<0?$d+10:$d).$result;
        }
        return self::strip($result);
    }
}
