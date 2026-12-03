<?php

namespace App\Services\Finance;

use Illuminate\Validation\ValidationException;

/**
 * Read-only company journal draft planner for the future single GP/GL writer.
 * Rejects legacy account IDs and cross-PT accounts. Never writes a ledger row.
 */
final class PtJournalDraftPlanner
{
    public function __construct(private readonly CompanyCoaAccountResolver $accounts)
    {
    }

    public function preview(string $companyCode, array $lines): array
    {
        $companyCode = strtoupper(trim($companyCode));
        if (!in_array($companyCode, CompanyCoaAccountResolver::COMPANIES, true)) {
            throw ValidationException::withMessages(['company_code' => ['Perusahaan tidak tersedia.']]);
        }
        if (count($lines) < 2 || count($lines) > 100) {
            throw ValidationException::withMessages(['lines' => ['Jurnal harus memiliki 2–100 baris.']]);
        }

        $result = [];
        $totalDebit = 0;
        $totalCredit = 0;
        foreach (array_values($lines) as $index => $line) {
            if (!is_array($line)) {
                throw ValidationException::withMessages(['lines' => ['Format baris jurnal tidak valid.']]);
            }
            if (array_key_exists('account_id', $line)) {
                throw ValidationException::withMessages(['lines' => ['Gunakan akun CoA perusahaan, bukan CoA legacy.']]);
            }
            $linePt = strtoupper(trim((string) ($line['company_code'] ?? $companyCode)));
            if ($linePt !== $companyCode) {
                throw ValidationException::withMessages(['lines' => ['Akun pada baris jurnal harus berasal dari PT yang sama.']]);
            }

            $account = $this->accounts->activePostableAccount(
                $companyCode, (string) ($line['company_coa_id'] ?? '')
            );
            $debit = self::decimalToCents($line['debit'] ?? '0');
            $credit = self::decimalToCents($line['credit'] ?? '0');
            if (($debit === 0 && $credit === 0) || ($debit !== 0 && $credit !== 0)) {
                throw ValidationException::withMessages([
                    'lines' => ['Baris '.($index + 1).' harus berisi salah satu: debit atau kredit.'],
                ]);
            }

            $totalDebit += $debit;
            $totalCredit += $credit;
            $result[] = [
                'line_no' => $index + 1,
                'company_code' => $companyCode,
                'company_coa_id' => $account['company_coa_id'],
                'account_code' => $account['account_code'],
                'account_name' => $account['account_name'],
                'account_type' => $account['account_type'],
                'normal_balance' => $account['normal_balance'],
                'debit' => self::centsToDecimal($debit),
                'credit' => self::centsToDecimal($credit),
                'description' => trim((string) ($line['description'] ?? '')),
            ];
        }
        if ($totalDebit <= 0 || $totalDebit !== $totalCredit) {
            throw ValidationException::withMessages(['lines' => ['Total debit dan kredit harus seimbang.']]);
        }

        return [
            'company_code' => $companyCode,
            'lines' => $result,
            'line_count' => count($result),
            'total_debit' => self::centsToDecimal($totalDebit),
            'total_credit' => self::centsToDecimal($totalCredit),
            'balanced' => true,
            'posting_status' => 'PREVIEW_ONLY',
            'journal_created' => false,
        ];
    }

    public static function decimalToCents(mixed $value): int
    {
        // Monetary input must arrive as a plain decimal string; floats and
        // scientific notation can silently change the posted amount.
        if (!is_string($value) && !is_int($value)) {
            throw ValidationException::withMessages(['amount' => ['Nominal harus berupa angka desimal.']]);
        }
        $plain = trim((string) $value);
        if (!preg_match('/^(0|[1-9][0-9]{0,13})(?:\.([0-9]{1,2}))?$/D', $plain, $matches)) {
            throw ValidationException::withMessages(['amount' => ['Nominal tidak valid atau melebihi dua angka desimal.']]);
        }
        $fraction = str_pad((string) ($matches[2] ?? ''), 2, '0', STR_PAD_RIGHT);
        return ((int) $matches[1] * 100) + (int) $fraction;
    }

    public static function centsToDecimal(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
