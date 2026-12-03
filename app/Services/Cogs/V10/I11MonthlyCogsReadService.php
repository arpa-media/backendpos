<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Read-only I11 monthly projection from I10. Each call processes at most seven dates.
 * A date is independent ONLY when both closing and previous-calendar-day submitted
 * opnames are canonical. No multi-day interval is attributed to a single date.
 */
final class I11MonthlyCogsReadService
{
    private const CLASSIFICATION = 'cogs_v10_i11_category_divisions';
    private const MAX_SKUS_PER_DAY = 10000;

    public function __construct(
        private readonly I10ValueCogsReadService $valueCogs,
        private readonly I08VarianceReadService $variance,
    ) {}

    public function assertReady(): void
    {
        $this->valueCogs->assertReady();
        foreach ([self::CLASSIFICATION, 'cogs_v10_i11_category_division_audits',
            'stk_skus', 'stk_categories', 'stk_stock_opnames'] as $table) {
            if (! Schema::hasTable($table)) throw new RuntimeException('I11 prerequisite missing: '.$table);
        }
    }

    public function outlets(?string $lockedId): array
    {
        return $this->variance->outlets($lockedId);
    }

    public function categories(): array
    {
        $this->assertReady();
        $mappings = DB::table(self::CLASSIFICATION)->get(['category_id', 'division', 'updated_at'])
            ->keyBy('category_id');
        return DB::table('stk_categories as c')->whereNull('c.deleted_at')
            ->leftJoin('stk_skus as s', function ($join): void {
                $join->on('s.category_id', '=', 'c.id')->whereNull('s.deleted_at');
            })->groupBy('c.id', 'c.code', 'c.name')->orderBy('c.name')
            ->get(['c.id', 'c.code', 'c.name', DB::raw('COUNT(s.id) AS sku_count')])
            ->map(static fn ($r) => [
                'category_id' => (string) $r->id, 'code' => (string) $r->code,
                'name' => (string) $r->name, 'sku_count' => (int) $r->sku_count,
                'division' => $mappings->get($r->id)?->division ?? null,
                'updated_at' => $mappings->get($r->id)?->updated_at ?? null,
            ])->all();
    }

    /** @return array<string,mixed> */
    public function preview(string $outletId, int $year, int $month, int $part): array
    {
        $this->assertReady();
        if (! checkdate($month, 1, $year) || $part < 1 || $part > 5) {
            throw ValidationException::withMessages(['period' => ['Invalid month/part.']]);
        }
        $first = CarbonImmutable::parse(sprintf('%04d-%02d-01', $year, $month));
        $last = $first->endOfMonth();
        $days = $last->day;
        $partStart = ($part - 1) * 7 + 1;
        $partEnd = min($partStart + 6, $days);
        if ($partStart > $days) return $this->emptyPart($outletId, $year, $month, $part);

        // Existing I08 listing applies the canonical reset boundary. Max 32 days in this scan.
        $submitted = $this->variance->opnames($outletId, $first->subDay()->toDateString(), $last->toDateString());
        if (count($submitted) >= 90) throw new RuntimeException('Too many submitted opnames; month snapshot requires dedicated read model.');
        $byDate = [];
        foreach ($submitted as $opname) $byDate[$opname['date']][] = $opname;
        $mappingRows = DB::table(self::CLASSIFICATION)->orderBy('category_id')
            ->get(['category_id', 'division', 'updated_at']);
        $divisionByCategory = [];
        foreach ($mappingRows as $m) $divisionByCategory[(string) $m->category_id] = (string) $m->division;
        $classificationFingerprint = hash('sha256', json_encode($mappingRows->map(static fn ($r) =>
            [(string) $r->category_id, (string) $r->division, (string) $r->updated_at])->all(), JSON_THROW_ON_ERROR));

        $resultDays = [];
        for ($d = $partStart; $d <= $partEnd; $d++) {
            $date = $first->day($d)->toDateString();
            $prevDate = $first->day($d)->subDay()->toDateString();
            $closeOptions = $byDate[$date] ?? [];
            $prevOptions = $byDate[$prevDate] ?? [];
            $row = $this->emptyDay($date);
            $row['stock_opname_id'] = $closeOptions[0]['id'] ?? null;
            if (! $closeOptions) {
                $row['warnings'] = ['CLOSING_OPNAME_MISSING'];
                $resultDays[] = $row;
                continue;
            }
            if (count($closeOptions) !== 1 || count($prevOptions) !== 1) {
                $row['status'] = 'unverified';
                $row['warnings'] = [count($closeOptions) !== 1 ? 'DUPLICATE_CLOSING_OPNAME' : 'PREVIOUS_DAY_OPNAME_MISSING_OR_DUPLICATE'];
                $resultDays[] = $row;
                continue;
            }
            try {
                // Internal service call takes full SKU set without the public API's 100-row pagination.
                $v = $this->valueCogs->preview($outletId, (string) $closeOptions[0]['id'], 1,
                    self::MAX_SKUS_PER_DAY + 1);
                if (($v['opening_date'] ?? null) !== $prevDate
                    || (int) ($v['inventory_total_rows'] ?? 0) > self::MAX_SKUS_PER_DAY
                    || count($v['items'] ?? []) !== (int) ($v['inventory_total_rows'] ?? 0)) {
                    $row['status'] = 'unverified';
                    $row['warnings'] = ['DAILY_ANCHOR_OR_SKU_LIMIT_UNVERIFIED'];
                    $resultDays[] = $row;
                    continue;
                }
                $ids = array_values(array_unique(array_map(static fn ($r) => (string) $r['sku_id'], $v['items'])));
                $skuCategories = [];
                foreach (array_chunk($ids, 500) as $batch) {
                    foreach (DB::table('stk_skus')->whereIn('id', $batch)->get(['id', 'category_id']) as $sku) {
                        $skuCategories[(string) $sku->id] = (string) ($sku->category_id ?? '');
                    }
                }
                $divisionBySku = [];
                foreach ($ids as $id) $divisionBySku[$id] = $divisionByCategory[$skuCategories[$id] ?? ''] ?? null;
                $split = I11MonthlyCogsMath::split($v['items'], $divisionBySku);
                $warnings = $v['warnings'] ?? [];
                if ($split['unclassified']) $warnings[] = 'UNCLASSIFIED_SKU:'.implode(',', $split['unclassified']);
                if ($split['unvalued']) $warnings[] = 'UNVALUED_SKU:'.implode(',', array_slice($split['unvalued'], 0, 15));
                foreach (I11MonthlyCogsMath::FIELDS as $field => $source) {
                    $original = $v['summary'][$source] ?? null;
                    $recomputed = $split['total'][$field];
                    if ($original === null || $recomputed === null ||
                        ExactDecimal::normalize((string) $original, 2) !== $recomputed) {
                        $warnings[] = 'I10_TOTAL_MISMATCH_OR_UNAVAILABLE:'.$field;
                    }
                }
                $warnings = array_values(array_unique($warnings)); sort($warnings, SORT_STRING);
                $status = ($v['ready_for_financial_use'] ?? false) && ! $warnings ? 'verified' : 'partial';
                $row = [
                    ...$row, 'status' => $status,
                    'groups' => $split['groups'],
                    'total' => $status === 'verified' ? $split['total'] : I11MonthlyCogsMath::blank(),
                    'stock_opname_id' => (string) $closeOptions[0]['id'],
                    'opening_date' => $v['opening_date'],
                    'source_fingerprint' => $v['source_fingerprint'],
                    'warnings' => $warnings,
                    'unclassified_sku_count' => count($split['unclassified']),
                    'unvalued_sku_count' => count($split['unvalued']),
                    'sku_count' => (int) $v['inventory_total_rows'],
                ];
            } catch (Throwable $exception) {
                // Fail closed. Never invent 0 values for a reader error.
                $row['status'] = 'unverified';
                $row['warnings'] = ['DAILY_SOURCE_PREVIEW_FAILED'];
            }
            $resultDays[] = $row;
        }
        $verified = count(array_filter($resultDays, static fn ($row) => $row['status'] === 'verified'));
        $fingerprint = hash('sha256', json_encode([
            'engine' => 'erp-v10-i11-monthly-v1', 'outlet' => $outletId,
            'period' => sprintf('%04d-%02d', $year, $month), 'part' => $part,
            'classification' => $classificationFingerprint, 'days' => $resultDays,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return [
            'engine' => 'erp-v10-i11-monthly-v1', 'read_only' => true,
            'outlet_id' => $outletId, 'year' => $year, 'month' => $month,
            'days_in_month' => $days, 'total_parts' => (int) ceil($days / 7),
            'part' => $part, 'classification_fingerprint' => $classificationFingerprint,
            'source_fingerprint' => $fingerprint,
            'coverage' => ['days_returned' => count($resultDays), 'verified_days' => $verified,
                'unverified_days' => count($resultDays) - $verified],
            'days' => $resultDays,
            'notes' => [
                'Values are closing-opname unit-cost valuations per I10; they are not invoice amounts.',
                'Every date requires consecutive canonical submitted opnames: previous day and current day.',
                'Unclassified SKUs and missing costs prevent verified totals; no missing day becomes zero.',
                'BAR/KITCHEN classification is explicit category configuration, not guessed from names.',
                'Source changes between chunks require full reload; report is preview-only.',
            ],
        ];
    }

    private function emptyDay(string $day): array
    {
        return [
            'date' => $day, 'status' => 'missing_opname', 'stock_opname_id' => null,
            'opening_date' => null, 'groups' => ['BAR' => I11MonthlyCogsMath::blank(),
                'KITCHEN' => I11MonthlyCogsMath::blank()],
            'total' => I11MonthlyCogsMath::blank(), 'warnings' => [],
            'sku_count' => null, 'unclassified_sku_count' => null,
            'unvalued_sku_count' => null, 'source_fingerprint' => null,
        ];
    }

    private function emptyPart(string $outlet, int $year, int $month, int $part): array
    {
        return ['engine' => 'erp-v10-i11-monthly-v1', 'read_only' => true, 'outlet_id' => $outlet,
            'year' => $year, 'month' => $month, 'part' => $part,
            'days_in_month' => CarbonImmutable::parse(sprintf('%04d-%02d-01', $year, $month))->endOfMonth()->day,
            'total_parts' => (int) ceil(CarbonImmutable::parse(sprintf('%04d-%02d-01', $year, $month))->endOfMonth()->day / 7),
            'classification_fingerprint' => null, 'source_fingerprint' => null,
            'coverage' => ['days_returned' => 0, 'verified_days' => 0, 'unverified_days' => 0],
            'days' => []];
    }
}
