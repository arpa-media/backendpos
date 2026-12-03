<?php

declare(strict_types=1);
namespace App\Services\Cogs\V10;

use DomainException;

/** Pure accounting policy. All money is non-negative string cents; do not trust JS floats. */
final class I15PostingPolicy
{
    public static function toCents(mixed $value): int
    {
        if (!is_string($value) && !is_int($value)) throw new DomainException('INVALID_AMOUNT_TYPE');
        $text=(string)$value;
        if (!preg_match('/^(0|[1-9][0-9]{0,9})\.[0-9]{2}$/D',$text)) throw new DomainException('INVALID_MONEY_PRECISION_OR_LIMIT');
        [$whole,$fraction]=explode('.',$text);
        return (int)$whole*100+(int)$fraction;
    }
    public static function money(int $cents): string
    {
        if ($cents<0 || $cents>999999999999) throw new DomainException('AMOUNT_RANGE_ERROR');
        return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT);
    }
    public static function lines(array $snapshot): array
    {
        $preview=$snapshot['journal_preview']??null;
        if (!is_array($preview) || !($preview['balanced']??false)) throw new DomainException('PREPARATION_JOURNAL_UNBALANCED');
        $expected=self::toCents($snapshot['summary']['actual_recipe_hpp_value']??null);
        if ($expected===0) throw new DomainException('ZERO_HPP_BLOCKED');
        if (self::toCents($preview['debit']??null)!==$expected || self::toCents($preview['credit']??null)!==$expected)
            throw new DomainException('HPP_PREVIEW_TOTAL_MISMATCH');
        $lines=[];$debit=0;$credit=0;$debitAccounts=[];$creditAccounts=[];
        foreach (($preview['lines']??[]) as $line) {
            if (!is_array($line) || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/Di',(string)($line['account_id']??'')))
                throw new DomainException('INVALID_JOURNAL_COA_ID');
            $d=self::toCents($line['debit']??null);$c=self::toCents($line['credit']??null);
            if ($d>0 && $c>0) throw new DomainException('BOTH_SIDES_ON_ONE_LINE');
            if ($d===0 && $c===0) continue; // I14 may preview a zero variance line.
            $account=(string)$line['account_id'];
            if ($d>0) $debitAccounts[$account]=true;
            if ($c>0) $creditAccounts[$account]=true;
            $lines[]=['account_id'=>$account,'debit'=>self::money($d),'credit'=>self::money($c),
                'description'=>'ERP V10 HPP '.strtoupper((string)($line['purpose']??'line'))];
            $debit+=$d;$credit+=$c;
        }
        if (count($lines)<2 || $debit!==$credit || $debit!==$expected) throw new DomainException('POSTING_LINES_NOT_BALANCED');
        if (array_intersect_key($debitAccounts,$creditAccounts)!==[]) throw new DomainException('COA_DEBIT_CREDIT_COLLISION');
        $accounts=$snapshot['accounts']??null;
        if (!is_array($accounts) || !isset($accounts['cogs']['id'],$accounts['variance']['id'],$accounts['inventory']['id']))
            throw new DomainException('MISSING_COA_SNAPSHOT');
        if ((string)$accounts['inventory']['id'] === (string)$accounts['cogs']['id'] ||
            (string)$accounts['inventory']['id'] === (string)$accounts['variance']['id'])
            throw new DomainException('INVALID_INVENTORY_COA');
        return ['lines'=>$lines,'total'=>self::money($expected)];
    }
    public static function sourceKey(string $outlet,string $date,string $preparationId): string
    {
        if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/Di',$outlet) ||
            !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/Di',$preparationId) ||
            !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)) throw new DomainException('INVALID_SOURCE_IDENTITY');
        return 'HPPV10:'.$outlet.':'.$date.':'.substr(hash('sha256',$preparationId),0,20);
    }
    public static function fingerprintSnapshot(object $preparation): array
    {
        $json=(string)$preparation->snapshot_json;
        if (!hash_equals((string)$preparation->snapshot_sha256,hash('sha256',$json))) throw new DomainException('PREPARATION_SNAPSHOT_TAMPERED');
        $data=json_decode($json,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($data) || (string)($data['source_fingerprint']??'')!==(string)$preparation->source_fingerprint ||
            (string)($data['company_code']??'')!==(string)$preparation->company_code ||
            (string)($data['outlet_id']??'')!==(string)$preparation->outlet_id ||
            (string)($data['business_date']??'')!==(string)$preparation->business_date)
            throw new DomainException('PREPARATION_SNAPSHOT_SCOPE_MISMATCH');
        return $data;
    }
}
