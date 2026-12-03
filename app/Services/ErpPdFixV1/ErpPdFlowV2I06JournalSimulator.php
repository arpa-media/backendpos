<?php

declare(strict_types=1);

namespace App\Services\ErpPdFixV1;

use InvalidArgumentException;

/**
 * Pure, deterministic journal proposals. NO persistence or Laravel dependency.
 * Account roles are placeholders, never real or authorized CoA bindings.
 */
final class ErpPdFlowV2I06JournalSimulator
{
    public static function cents(mixed $amount, bool $allowZero = false): int
    {
        $text = trim((string) $amount);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $text)) {
            throw new InvalidArgumentException('Nominal tidak valid untuk simulasi; maksimal 12 digit dan 2 desimal.');
        }
        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '');
        $result = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        if (!$allowZero && $result === 0) throw new InvalidArgumentException('Nominal harus positif.');
        return $result;
    }

    public static function money(int $cents): string
    {
        $abs = abs($cents);
        return ($cents < 0 ? '-' : '') . intdiv($abs, 100) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @param array<int,array{role:string,debit:int,credit:int}> $lines */
    private static function entry(string $stage, string $state, array $lines, string $note): array
    {
        $debit = 0;
        $credit = 0;
        foreach ($lines as $line) {
            if ($line['debit'] < 0 || $line['credit'] < 0 || ($line['debit'] && $line['credit'])) {
                throw new InvalidArgumentException('Line journal tidak valid.');
            }
            $debit += $line['debit'];
            $credit += $line['credit'];
        }
        if ($debit !== $credit || $debit === 0) throw new InvalidArgumentException('Jurnal tidak seimbang.');
        return [
            'stage' => $stage, 'evidence' => $state, 'posting_status' => 'SIMULATION_ONLY',
            'lines' => array_map(static fn (array $line): array => [
                'account_role' => $line['role'], 'debit' => self::money($line['debit']),
                'credit' => self::money($line['credit']),
            ], $lines),
            'total_debit' => self::money($debit), 'total_credit' => self::money($credit),
            'balanced' => true, 'note' => $note,
        ];
    }

    public static function simulate(int $poCents, ?int $releasedCents, ?int $realizedCents = null, ?int $vatCents = null): array
    {
        if ($poCents <= 0 || ($releasedCents !== null && $releasedCents <= 0)
            || ($realizedCents !== null && $realizedCents <= 0)
            || ($vatCents !== null && ($realizedCents === null || $vatCents < 0 || $vatCents > $realizedCents))) {
            throw new InvalidArgumentException('Nominal PO, release, realisasi, atau pajak tidak konsisten.');
        }

        $current = [];
        $proposed = [self::entry('PO_ISSUED_ACCRUAL', 'PO_ISSUED_OR_RELEASED', [
            ['role' => 'PO_COST_OR_ASSET_UNDECIDED', 'debit' => $poCents, 'credit' => 0],
            ['role' => 'AP_PO_NEW_MAPPING_REQUIRED', 'debit' => 0, 'credit' => $poCents],
        ], 'Usulan saja; klasifikasi biaya/persediaan/aset serta pengakuan sebelum GR belum disetujui.')];

        if ($releasedCents !== null) {
            $current[] = self::entry('ADVANCE', 'RELEASE_EVIDENCE_PRESENT', [
                ['role' => 'ADVANCE_ASSET', 'debit' => $releasedCents, 'credit' => 0],
                ['role' => 'BANK_CASH', 'debit' => 0, 'credit' => $releasedCents],
            ], 'Baseline I14; stage/GP hanya melalui guard existing.');
            $proposed[] = self::entry('FUNDS_RELEASED_AP_PAYMENT', 'RELEASE_EVIDENCE_PRESENT', [
                ['role' => 'AP_PO_NEW_MAPPING_REQUIRED', 'debit' => $releasedCents, 'credit' => 0],
                ['role' => 'BANK_CASH', 'debit' => 0, 'credit' => $releasedCents],
            ], 'Usulan saja; jangan menyamakan bukti transfer dengan jurnal GL POSTED.');
        }

        if ($realizedCents !== null && $vatCents !== null) {
            $expense = $realizedCents - $vatCents;
            $lines = [];
            if ($expense > 0) $lines[] = ['role' => 'REALIZED_COST_OR_ASSET', 'debit' => $expense, 'credit' => 0];
            if ($vatCents > 0) $lines[] = ['role' => 'VAT_INPUT', 'debit' => $vatCents, 'credit' => 0];
            $lines[] = ['role' => 'ADVANCE_ASSET', 'debit' => 0, 'credit' => $realizedCents];
            $current[] = self::entry('REALIZATION_AFTER_GR_SA', 'FINAL_AMOUNT_PRESENT_NOT_APPROVED_FOR_POST', $lines,
                'Baseline I14 mensyaratkan GR final, tax/final review, settlement, dan advance POSTED.');
        }

        return [
            'baseline_i14_advance' => [
                'policy' => 'CURRENT_I14_ADVANCE', 'po_stage' => 'NON_LEDGER_COMMITMENT',
                'entries' => $current,
                'realization_note' => 'Realisasi hanya menggunakan nominal aktual final; bukan otomatis nilai PO.',
            ],
            'requested_po_accrual' => [
                'policy' => 'PROPOSED_PO_ISSUED_ACCRUAL_UNAPPROVED', 'entries' => $proposed,
                'remaining_ap_after_release' => $releasedCents === null ? null : self::money($poCents - $releasedCents),
                'gr_sa_note' => 'GR/SA perlu adjustment-only atas beda aktual/PPN/diskon/potongan; rumus final belum boleh diaktifkan.',
            ],
            'simulated_drafts_created' => 0, 'database_writes' => 0,
        ];
    }
}
