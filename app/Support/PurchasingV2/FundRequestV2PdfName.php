<?php

declare(strict_types=1);

namespace App\Support\PurchasingV2;

/** Consistent download names for authenticated PR/PO PDFs. */
final class FundRequestV2PdfName
{
    public static function forType(string $type, object $document): string
    {
        $number = (string) ($type === 'po'
            ? ($document->order_number ?? '')
            : ($document->request_number ?? ''));
        $company = (string) ($document->company_code ?? '');
        $safeNumber = preg_replace('/[^A-Za-z0-9_-]/', '', $number) ?: strtoupper($type);
        $safeCompany = preg_replace('/[^A-Za-z0-9_-]/', '', $company) ?: 'PT';

        return substr($safeNumber, 0, 90) . '_' . substr($safeCompany, 0, 24) . '.pdf';
    }
}
