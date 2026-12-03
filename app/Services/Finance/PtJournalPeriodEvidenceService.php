<?php

namespace App\Services\Finance;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Metadata-only company period check. Existing I06 controls are REVIEW
 * evidence, not proof that General Posting enforces period locks today.
 */
final class PtJournalPeriodEvidenceService
{
    private const TABLE = 'finance_v1_i06_period_controls';

    public static function assertDate(string $date): void
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            throw new InvalidArgumentException('Tanggal jurnal harus YYYY-MM-DD.');
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Tanggal jurnal tidak valid.');
        }
    }

    public function inspect(string $companyCode, string $businessDate, string $journalDate): array
    {
        $pt = strtoupper(trim($companyCode));
        if (!in_array($pt, ['BKJB', 'MDMF', 'APB'], true)) {
            throw new InvalidArgumentException('Perusahaan tidak valid.');
        }
        self::assertDate($businessDate);
        self::assertDate($journalDate);

        $tableReady = Schema::hasTable(self::TABLE)
            && collect(['company_code', 'period_ym', 'is_locked', 'approval_reference'])
                ->every(static fn (string $column): bool => Schema::hasColumn(self::TABLE, $column));
        $months = array_values(array_unique([substr($businessDate, 0, 7), substr($journalDate, 0, 7)]));
        $periods = [];
        foreach ($months as $month) {
            $record = $tableReady ? DB::table(self::TABLE)
                ->where('company_code', $pt)->where('period_ym', $month)
                ->first(['is_locked', 'approval_reference', 'updated_at']) : null;
            $periods[] = [
                'period_ym' => $month,
                'evidence_present' => $record !== null,
                'is_locked' => $record !== null ? (bool) $record->is_locked : null,
                'approval_reference_present' => $record !== null && trim((string) $record->approval_reference) !== '',
                'updated_at' => $record?->updated_at,
            ];
        }

        $allExplicitOpen = $tableReady && $periods !== [] && collect($periods)->every(
            static fn (array $row): bool => $row['evidence_present'] && $row['is_locked'] === false
        );
        return [
            'company_code' => $pt,
            'business_date' => $businessDate,
            'journal_date' => $journalDate,
            'period_control_table_ready' => $tableReady,
            'periods' => $periods,
            'i06_periods_all_explicit_open' => $allExplicitOpen,
            'active_gp_writer_period_enforcement_verified' => false,
            'permission_and_approval_http_verified' => false,
            'status' => $allExplicitOpen ? 'PERIOD_EVIDENCE_PRESENT_NOT_POST_AUTHORIZATION'
                : 'PERIOD_EVIDENCE_INCOMPLETE_OR_LOCKED',
            'database_writes' => 0,
        ];
    }
}
