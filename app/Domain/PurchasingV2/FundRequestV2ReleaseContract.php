<?php

declare(strict_types=1);

namespace App\Domain\PurchasingV2;

use DomainException;

/** Pure rules. Treasury ledger/GL are not mutated by I09. */
final class FundRequestV2ReleaseContract
{
    public static function amount(string $expected, string $submitted): string
    {
        $po = FundRequestV2OrderContract::money($expected);
        $value = FundRequestV2OrderContract::money($submitted);
        if ($po === '0.00' || $po !== $value) {
            throw new DomainException('Nominal transfer harus sama persis dengan nominal PO yang disetujui.');
        }
        return $value;
    }

    public static function date(string $value, string $today): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value || $value > $today || $value < '2020-01-01') {
            throw new DomainException('Tanggal transfer harus valid, tidak boleh di masa depan, dan minimal 2020-01-01.');
        }
        return $value;
    }

    public static function transferReference(string $reference): string
    {
        $ref = trim($reference);
        if (strlen($ref) < 4 || strlen($ref) > 120 || preg_match('/[\x00-\x1F\x7F]/u', $ref)) {
            throw new DomainException('Nomor referensi transfer wajib 4–120 karakter tanpa karakter kontrol.');
        }
        return $ref;
    }

    /** Verify transfer source bound to the PO's approved finance review. */
    public static function funding(array $poSnapshot, string $company, object $review): string
    {
        $account = $poSnapshot['funding_account'] ?? null;
        if (!is_array($account) || ($account['company_code'] ?? null) !== $company
            || empty($account['id']) || empty($account['finance_coa_id'])
            || ($poSnapshot['review_id'] ?? null) !== (string) $review->id
            || (string) $review->decision !== 'APPROVE'
            || (string) $review->funding_treasury_account_id !== (string) $account['id']) {
            throw new DomainException('Sumber rekening PO tidak sesuai hasil Finance Review.');
        }
        return (string) $account['id'];
    }

    public static function fingerprint(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
