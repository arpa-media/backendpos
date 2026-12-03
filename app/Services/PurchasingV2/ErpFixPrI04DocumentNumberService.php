<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * I04 immutable Purchasing V2 document identifiers.
 * Call exclusively inside the SAME transaction that inserts the PR/PO/GR-SA.
 * A single atomic UPSERT serializes every counter bucket across all companies.
 */
final class ErpFixPrI04DocumentNumberService
{
    private const PREFIXES = ['PR' => '157', 'PO' => '110', 'GR' => '410', 'SA' => '410', 'GR_SA' => '410'];
    private const KINDS = [
        'PURCHASE' => '01', 'ASSET' => '02', 'SERVICE' => '04',
        'TRANSPORT_ACCOMMODATION' => '05', 'RESEARCH_TRAINING' => '06',
    ];
    private const CHAMBERS = [
        'EXECUTIVE' => '1', 'FINANCE' => '2', 'OPERASIONAL' => '3',
        'HUMAN_RESOURCE' => '4', 'GENERAL_AFFAIR' => '5',
        'PURCHASING' => '6', 'BRAND' => '7', 'WAREHOUSE' => '8',
    ];

    public function next(string $document, string $mode, string $category, string $chamber): string
    {
        $document = strtoupper(trim($document));
        $mode = strtoupper(trim($mode));
        $category = strtoupper(trim($category));
        $chamber = strtoupper(trim($chamber));
        $prefix = self::PREFIXES[$document] ?? null;
        $kind = $mode === 'REIMBURSE' ? '07' : (self::KINDS[$category] ?? null);
        $digit = self::CHAMBERS[$chamber] ?? null;
        if ($prefix === null || $digit === null || !in_array($mode, ['PENGAJUAN', 'REIMBURSE'], true)
            || ($mode === 'REIMBURSE' && $category !== 'REIMBURSE' && !isset(self::KINDS[$category]))
            || $kind === null || ($mode === 'REIMBURSE' && !in_array($document, ['PR', 'GR'], true))) {
            throw new DomainException('I04: jenis dokumen, kategori, mode, atau chamber tidak valid.');
        }
        if (DB::connection()->transactionLevel() < 1) {
            throw new DomainException('I04: penomoran harus dijalankan di dalam transaksi dokumen.');
        }
        if (!Schema::hasTable('pur_v2_document_sequences')) {
            throw new DomainException('I04: migrasi pur_v2_document_sequences belum dijalankan.');
        }

        $date = now('Asia/Makassar')->format('ymd');
        // InnoDB locks this PRIMARY KEY and increments it atomically. The next
        // SELECT sees our own uncommitted write on the SAME connection.
        DB::statement('INSERT INTO pur_v2_document_sequences
            (document_prefix, business_date, kind_code, chamber_digit, last_counter, created_at, updated_at)
            VALUES (?, ?, ?, ?, 1, NOW(), NOW())
            ON DUPLICATE KEY UPDATE last_counter = last_counter + 1, updated_at = NOW()',
            [$prefix, $date, $kind, $digit]);
        $counter = (int) DB::table('pur_v2_document_sequences')
            ->where('document_prefix', $prefix)->where('business_date', $date)
            ->where('kind_code', $kind)->where('chamber_digit', $digit)
            ->lockForUpdate()->value('last_counter');
        if ($counter < 1 || $counter > 999) {
            // Caller transaction MUST roll back. Never wrap to 001 or expand digits.
            throw new DomainException('I04: counter penomoran harian mencapai 999 untuk jenis/chamber ini.');
        }
        return $prefix . $date . $kind . $digit . str_pad((string) $counter, 3, '0', STR_PAD_LEFT);
    }
}
