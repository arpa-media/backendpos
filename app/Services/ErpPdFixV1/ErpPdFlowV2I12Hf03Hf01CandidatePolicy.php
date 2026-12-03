<?php

declare(strict_types=1);

namespace App\Services\ErpPdFixV1;

/**
 * Deterministic account-purpose eligibility for READ-ONLY semantic candidates.
 * Nothing returned here authorizes an I10 bridge, a Policy B map, or GP/GL.
 */
final class ErpPdFlowV2I12Hf03Hf01CandidatePolicy
{
    private const BANK_BRANDS = [
        'BCA' => '/\b(bca|central asia)\b/u',
        'BRI' => '/\b(bri|rakyat indonesia)\b/u',
        'BNI' => '/\b(bni|negara indonesia)\b/u',
        'MANDIRI' => '/\bmandiri\b/u',
        'CIMB' => '/\b(cimb|niaga)\b/u',
        'PERMATA' => '/\bpermata\b/u',
        'DANAMON' => '/\bdanamon\b/u',
        'OCBC' => '/\b(ocbc|nisp)\b/u',
        'MAYBANK' => '/\bmaybank\b/u',
        'BTN' => '/\bbtn\b/u',
    ];

    private static function normalized(string $name): string
    {
        $name = mb_strtolower($name);
        $name = preg_replace('/\d{7,}/u',' ', $name) ?? $name;
        return trim(preg_replace('/[^\p{L}\p{N}]+/u',' ', $name) ?? $name);
    }

    private static function has(string $name, string $regex): bool
    {
        return preg_match($regex, $name) === 1;
    }

    private static function brand(string $name): ?string
    {
        foreach (self::BANK_BRANDS as $brand => $regex) {
            if (self::has($name, $regex)) return $brand;
        }
        return null;
    }

    private static function payable(string $name): string
    {
        if (self::has($name,'/\b(pajak|ppn|pph|tax|bpjs|fiskal)\b/u')) return 'EXCLUDE_TAX_PAYABLE';
        if (self::has($name,'/\b(gaji|upah|payroll|salary|bonus|thr)\b/u')) return 'EXCLUDE_PAYROLL_PAYABLE';
        if (self::has($name,'/\b(bank|pinjaman|leasing|kredit|obligasi|pembiayaan)\b/u')) return 'EXCLUDE_FINANCING_LIABILITY';
        if (self::has($name,'/\b(non usaha|non dagang|lainnya|lain lain)\b/u')) return 'EXCLUDE_NONTRADE_LIABILITY';
        if (!self::has($name,'/\b(hutang|utang|payable|payables)\b/u')) return 'EXCLUDE_NON_AP';
        if (self::has($name,'/\b(belum ditagih|belum ditagihkan|unbilled|accrued)\b/u')) return 'AP_UNBILLED';
        if (self::has($name,'/\b(usaha|dagang|supplier|vendor|ditagih|ditagihkan|trade)\b/u')) return 'AP_TRADE';
        return 'EXCLUDE_UNSPECIFIED_AP';
    }

    private static function cost(string $name, string $type): string
    {
        if (self::has($name,'/\b(ppn|pph|pajak|tax|vat|fiskal|coretax)\b/u')) return 'EXCLUDE_TAX_ASSET_OR_EXPENSE';
        if (self::has($name,'/\b(uang muka|dibayar dimuka|dibayar di muka|deposit|down payment|prepaid)\b/u')) return 'EXCLUDE_PREPAYMENT_OR_ADVANCE';
        if (self::has($name,'/\b(akumulasi|penyusutan|amortisasi|depresiasi|cadangan kerugian)\b/u')) return 'EXCLUDE_CONTRA_ASSET';
        if ($type === 'ASSET') {
            if (self::has($name,'/\b(kas|bank|bca|bri|bni|mandiri|gopay|shopeepay|grabpay|qris|ewallet)\b/u')) return 'EXCLUDE_CASH_OR_SETTLEMENT';
            if (self::has($name,'/\b(persediaan|inventory|inventori|stok|stock|barang dagang)\b/u')) return 'INVENTORY_ASSET';
            if (self::has($name,'/\b(aset tetap|mesin|peralatan|kendaraan|bangunan|inventaris|furniture|furnitur)\b/u')) return 'FIXED_ASSET';
            return 'EXCLUDE_UNCLASSIFIED_ASSET';
        }
        if (in_array($type,['EXPENSE','OTHER_EXPENSE'],true)) {
            if (self::has($name,'/\b(gaji|upah|payroll|salary)\b/u')) return 'EXCLUDE_PAYROLL_EXPENSE';
            return 'PURCHASE_EXPENSE';
        }
        return 'EXCLUDE_OTHER_ACCOUNT_TYPE';
    }

    private static function bank(string $name): string
    {
        if (self::has($name,'/\b(gopay|shopeepay|grabpay|qris|ewallet|e wallet|kas kecil|petty cash)\b/u')) return 'EXCLUDE_NONBANK_SETTLEMENT';
        if (self::has($name,'/\b(bank|bca|bri|bni|mandiri|cimb|permata|danamon|ocbc|maybank|btn)\b/u')) return 'BANK_ACCOUNT_CANDIDATE';
        return 'EXCLUDE_NONBANK_ASSET';
    }

    /**
     * @return array{eligible:bool,purpose:string,flags:array<string>,source_purpose:string,legacy_purpose:string}
     */
    public static function assess(string $role, string $sourceName, string $legacyName,
        string $accountType, string $category): array
    {
        $source = self::normalized($sourceName);
        $legacy = self::normalized($legacyName);
        $flags = ['CANDIDATE_NOT_AN_APPROVED_CROSSWALK'];
        if ($role === 'AP_PO' && $accountType === 'LIABILITY') {
            $s = self::payable($source);
            $l = self::payable($legacy);
            $allowed = in_array($s,['AP_TRADE','AP_UNBILLED'],true)
                && in_array($l,['AP_TRADE','AP_UNBILLED'],true);
            if ($allowed && $s !== $l) $flags[] = 'BILLED_VS_UNBILLED_CUTOFF_REVIEW_REQUIRED';
            return ['eligible'=>$allowed,'purpose'=>'TRADE_AP','flags'=>$flags,
                'source_purpose'=>$s,'legacy_purpose'=>$l];
        }
        if ($role === 'PO_COST_OR_ASSET' && in_array($accountType,['ASSET','EXPENSE','OTHER_EXPENSE'],true)) {
            $s = self::cost($source,$accountType);
            $l = self::cost($legacy,$accountType);
            $allowed = $s === $l && in_array($s,['INVENTORY_ASSET','FIXED_ASSET','PURCHASE_EXPENSE'],true);
            if ($allowed && $s === 'FIXED_ASSET' && $category !== 'ASSET') {
                $flags[] = 'FIXED_ASSET_ON_NONASSET_CATEGORY_REQUIRES_FINANCE_REVIEW';
            }
            if ($allowed && $s === 'PURCHASE_EXPENSE') {
                $flags[] = 'EXACT_EXPENSE_SUBACCOUNT_REVIEW_REQUIRED';
            }
            return ['eligible'=>$allowed,'purpose'=>$s,'flags'=>$flags,
                'source_purpose'=>$s,'legacy_purpose'=>$l];
        }
        if ($role === 'BANK_CASH' && $accountType === 'ASSET') {
            $s = self::bank($source);
            // Legacy GL is already bounded to the exact source treasury account.
            // Legacy account naming can be generic; this MUST NOT filter it away.
            $l = 'TREASURY_LEGACY_GL';
            $sourceBrand = self::brand($source);
            $legacyBrand = self::brand($legacy);
            $sameBrand = !$sourceBrand || !$legacyBrand || $sourceBrand === $legacyBrand;
            if ($sourceBrand && $legacyBrand && $sourceBrand === $legacyBrand) {
                $flags[] = 'BANK_BRAND_MATCHED_NAME_ONLY';
            } else {
                $flags[] = 'BANK_IDENTITY_AND_ACCOUNT_NUMBER_MANUAL_REVIEW_REQUIRED';
            }
            return ['eligible'=>$s === 'BANK_ACCOUNT_CANDIDATE' && $sameBrand,
                'purpose'=>'BANK_TREASURY_CANDIDATE','flags'=>$flags,
                'source_purpose'=>$s,'legacy_purpose'=>$l];
        }
        return ['eligible'=>false,'purpose'=>'UNSUPPORTED_ROLE_TYPE','flags'=>$flags,
            'source_purpose'=>'UNSUPPORTED','legacy_purpose'=>'UNSUPPORTED'];
    }
}
