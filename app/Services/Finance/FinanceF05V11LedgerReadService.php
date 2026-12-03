<?php

namespace App\Services\Finance;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

/** F05: posted-only PT V11 read model. Never writes journals or falls back to legacy. */
final class FinanceF05V11LedgerReadService
{
    private const REQUIRED = ['finance_v11_company_coas', 'finance_pt_journal_entries', 'finance_pt_journal_lines'];
    // Finance TKJ is BKJB + MDMF. APB belongs to the separate Housemade portal.
    private const TKJ_COMPANIES = ['BKJB', 'MDMF'];

    public function options(): array
    {
        $this->schemaReady();
        return [
            'companies' => DB::table('finance_companies')->whereIn('code', self::TKJ_COMPANIES)
                ->orderBy('code')->get(['code', 'name'])->all(),
            'outlets' => DB::table('outlets as o')
                ->join('finance_outlet_company_mappings as m', function ($join): void {
                    $join->on('m.outlet_id', '=', 'o.id')->where('m.is_active', true);
                })->whereIn('m.company_code',self::TKJ_COMPANIES)
                ->orderBy('o.name')->get(['o.id', 'o.code', 'o.name', 'm.company_code'])->all(),
            'source_types' => DB::table('finance_pt_journal_entries')->where('status', 'POSTED')
                ->whereIn('company_code',self::TKJ_COMPANIES)
                ->distinct()->orderBy('source_type')->pluck('source_type')->all(),
            'read_scope' => 'TKJ_BKJB_MDMF', 'journal_source' => 'PT_V11_POSTED_ONLY',
        ];
    }

    public function overview(array $filters): array
    {
        $this->schemaReady();
        $opening = $this->aggregate($filters, 'opening');
        $period = $this->aggregate($filters, 'period');
        $combined = [];
        foreach ([$opening, $period] as $bucket => $rows) {
            foreach ($rows as $row) {
                $key = (string) $row->company_code.'|'.(string) $row->account_id;
                $combined[$key] ??= $this->emptyAccount($row);
                $name = $bucket === 0 ? 'opening' : 'period';
                $combined[$key][$name.'_debit_cents'] = self::cents($row->total_debit);
                $combined[$key][$name.'_credit_cents'] = self::cents($row->total_credit);
                if ($bucket === 1) $combined[$key]['journal_count'] = (int) $row->journal_count;
            }
        }

        $groups = []; $debit = 0; $credit = 0; $openingDebit = 0; $openingCredit = 0; $visible = 0;
        $term = mb_strtolower(trim((string) ($filters['account_query'] ?? '')));
        foreach ($combined as $account) {
            if ($term !== '' && !str_contains(mb_strtolower($account['account_code'].' '.$account['account_name']), $term)) continue;
            $visible++;
            $openingDebit += $account['opening_debit_cents'];
            $openingCredit += $account['opening_credit_cents'];
            $debit += $account['period_debit_cents'];
            $credit += $account['period_credit_cents'];
            $account = $this->finish($account);
            $type = $account['account_type'];
            $groups[$type] ??= [];
            $code = $account['account_code'];
            $groups[$type][$code] ??= ['code' => $code, 'name' => $account['account_name'], 'companies' => []];
            $groups[$type][$code]['companies'][] = $account;
        }
        ksort($groups); $output = [];
        foreach ($groups as $type => $codes) {
            ksort($codes, SORT_NATURAL);
            $output[] = ['account_type' => $type, 'accounts' => array_values($codes)];
        }
        return [
            'status' => $combined === [] ? 'NO_POSTED_V11_JOURNALS' : ($visible === 0 ? 'NO_MATCHING_V11_ACCOUNTS' : 'V11_READ_ONLY'),
            'journal_source' => 'PT_V11_POSTED_ONLY', 'legacy_included' => false,
            'groups' => $output,
            'summary' => ['account_count' => $visible, 'type_count' => count($output),
                'opening_debit' => self::amount($openingDebit), 'opening_credit' => self::amount($openingCredit),
                'period_debit' => self::amount($debit), 'period_credit' => self::amount($credit)],
            'database_writes' => 0,
        ];
    }

    public function outlets(array $filters, string $accountId): array
    {
        $this->schemaReady();
        $this->assertAccount($accountId, $filters['company_code'] ?? null);
        $opening = $this->aggregate($filters, 'opening', $accountId, true);
        $period = $this->aggregate($filters, 'period', $accountId, true);
        $rows = [];
        foreach ([$opening, $period] as $bucket => $items) {
            foreach ($items as $r) {
                $key = $r->outlet_id === null ? 'PT' : (string) $r->outlet_id;
                $rows[$key] ??= $this->emptyAccount($r) + ['outlet_id' => $r->outlet_id, 'outlet_name' => 'Kantor Pusat / PT'];
                $field = $bucket === 0 ? 'opening' : 'period';
                $rows[$key][$field.'_debit_cents'] = self::cents($r->total_debit);
                $rows[$key][$field.'_credit_cents'] = self::cents($r->total_credit);
                if ($bucket === 1) $rows[$key]['journal_count'] = (int) $r->journal_count;
            }
        }
        $ids = array_values(array_filter(array_keys($rows), fn ($id) => $id !== 'PT'));
        $names = $ids ? DB::table('outlets')->whereIn('id', $ids)->pluck('name', 'id') : collect();
        $result = [];
        foreach ($rows as $key => $row) {
            if ($key !== 'PT') $row['outlet_name'] = (string) ($names->get($key) ?? $key);
            $result[] = $this->finish($row);
        }
        usort($result, fn ($a, $b) => strcmp($a['outlet_name'], $b['outlet_name']));
        return ['items' => $result, 'journal_source' => 'PT_V11_POSTED_ONLY'];
    }

    public function transactions(array $filters, string $accountId, int $page, int $perPage): array
    {
        $this->schemaReady();
        $account = $this->assertAccount($accountId, $filters['company_code'] ?? null);
        $date = $this->dateColumn($filters);
        $opening = $this->accountTotals($filters, $accountId, 'opening');
        $netOpening = (self::cents($opening->debit) - self::cents($opening->credit)) * $this->sign($account);
        $query = $this->dated($this->base($filters)->where('l.company_coa_id', $accountId), $filters, 'period');
        $pager = (clone $query)->select(['l.id as line_id', 'j.id as journal_entry_id', 'l.line_no',
            'j.journal_no', 'j.journal_date', 'j.business_date', 'j.company_code', 'j.outlet_id',
            'j.marking', 'j.source_type', 'j.reference_no', 'j.description as journal_description',
            // ERP-FZ02:GL-MAIN-REDAKSI: journal header is primary, line text retained.
            'j.reversal_of_journal_id', 'l.description as line_description',
            DB::raw("COALESCE(NULLIF(TRIM(j.description), ''), l.description) as description"),
            'l.debit', 'l.credit'])
            ->orderBy($date)->orderBy('j.id')->orderBy('l.line_no')
            ->paginate($perPage, ['*'], 'page', $page);
        $items = $pager->items(); $prior = 0;
        if ($items !== []) {
            $first = $items[0]; $at = $first->{$date === 'j.business_date' ? 'business_date' : 'journal_date'};
            $before = $this->dated($this->base($filters)->where('l.company_coa_id', $accountId), $filters, 'period')
                ->where(function ($query) use ($date, $first, $at): void {
                    $query->where($date, '<', $at)
                        ->orWhere(function ($same) use ($date, $first, $at): void {
                            $same->where($date, $at)->where('j.id', '<', $first->journal_entry_id);
                        })->orWhere(function ($same) use ($date, $first, $at): void {
                            $same->where($date, $at)->where('j.id', $first->journal_entry_id)
                                ->where('l.line_no', '<', $first->line_no);
                        });
                })->selectRaw('COALESCE(SUM(l.debit), 0) as debit, COALESCE(SUM(l.credit), 0) as credit')->first();
            $prior = (self::cents($before->debit) - self::cents($before->credit)) * $this->sign($account);
        }
        $running = $netOpening + $prior;
        $names = collect($items)->pluck('outlet_id')->filter()->unique()->all();
        $outlets = $names ? DB::table('outlets')->whereIn('id', $names)->pluck('name', 'id') : collect();
        $result = [];
        foreach ($items as $line) {
            $running += (self::cents($line->debit) - self::cents($line->credit)) * $this->sign($account);
            $result[] = (array) $line + [
                'outlet_name' => $line->outlet_id === null ? 'Kantor Pusat / PT' : (string) ($outlets->get($line->outlet_id) ?? $line->outlet_id),
                'running_balance' => self::amount($running),
                'is_reversal' => $line->reversal_of_journal_id !== null,
            ];
        }
        return ['items' => $result,
            'opening_balance' => self::amount($netOpening),
            'page_opening_balance' => self::amount($netOpening + $prior),
            'pagination' => ['current_page' => $pager->currentPage(), 'last_page' => $pager->lastPage(),
                'per_page' => $pager->perPage(), 'total' => $pager->total()],
            'journal_source' => 'PT_V11_POSTED_ONLY'];
    }

    public function journal(string $id): array
    {
        $this->schemaReady();
        $header = DB::table('finance_pt_journal_entries')->where('id', $id)
            ->whereIn('company_code',self::TKJ_COMPANIES)->where('status', 'POSTED')->first();
        if (!$header) throw new InvalidArgumentException('Jurnal V11 POSTED tidak ditemukan.');
        $lines = DB::table('finance_pt_journal_lines')->where('company_code', $header->company_code)
            ->where('journal_entry_id', $id)->orderBy('line_no')
            ->get(['id', 'line_no', 'account_code', 'account_name', 'description', 'debit', 'credit']);
        return (array) $header + ['lines' => $lines->all(), 'journal_source' => 'PT_V11_POSTED_ONLY'];
    }

    private function aggregate(array $filters, string $mode, ?string $accountId = null, bool $groupOutlet = false): array
    {
        $query = $this->dated($this->base($filters), $filters, $mode);
        if ($accountId !== null) $query->where('l.company_coa_id', $accountId);
        $columns = ['c.id', 'c.company_code', 'c.code', 'c.name', 'c.account_type', 'c.normal_balance'];
        if ($groupOutlet) $columns[] = 'j.outlet_id';
        return $query->select([
            'c.id as account_id', 'c.company_code', 'c.code as account_code', 'c.name as account_name',
            'c.account_type', 'c.normal_balance',
            ...($groupOutlet ? ['j.outlet_id'] : []),
        ])->selectRaw('COALESCE(SUM(l.debit), 0) as total_debit, COALESCE(SUM(l.credit), 0) as total_credit, COUNT(DISTINCT j.id) as journal_count')
            ->groupBy(...$columns)->get()->all();
    }

    private function accountTotals(array $filters, string $accountId, string $mode): object
    {
        return $this->dated($this->base($filters)->where('l.company_coa_id', $accountId), $filters, $mode)
            ->selectRaw('COALESCE(SUM(l.debit), 0) as debit, COALESCE(SUM(l.credit), 0) as credit')->first();
    }

    private function dated(Builder $query, array $filters, string $mode): Builder
    {
        $date = $this->dateColumn($filters);
        if ($mode === 'opening') {
            if (!empty($filters['date_from'])) $query->where($date, '<', $filters['date_from']);
            else $query->whereRaw('1=0');
        } else {
            if (!empty($filters['date_from'])) $query->where($date, '>=', $filters['date_from']);
            if (!empty($filters['date_to'])) $query->where($date, '<=', $filters['date_to']);
        }
        return $query;
    }

    private function base(array $filters): Builder
    {
        $query = DB::table('finance_pt_journal_lines as l')
            ->join('finance_pt_journal_entries as j', function ($join): void {
                $join->on('j.id', '=', 'l.journal_entry_id')->on('j.company_code', '=', 'l.company_code');
            })->join('finance_v11_company_coas as c', function ($join): void {
                $join->on('c.id', '=', 'l.company_coa_id')->on('c.company_code', '=', 'l.company_code');
            })->where('j.status', 'POSTED')->whereIn('j.company_code',self::TKJ_COMPANIES);
        if (!empty($filters['company_code'])) $query->where('j.company_code', $filters['company_code']);
        if (!empty($filters['outlet_id'])) $query->where('j.outlet_id', $filters['outlet_id']);
        if (!empty($filters['marking']) && $filters['marking'] !== 'ALL') $query->where('j.marking', $filters['marking']);
        if (!empty($filters['source_type'])) $query->where('j.source_type', $filters['source_type']);
        return $query;
    }

    private function assertAccount(string $id, ?string $company): object
    {
        $query = DB::table('finance_v11_company_coas')->where('id', $id)
            ->whereIn('company_code', self::TKJ_COMPANIES);
        if ($company) $query->where('company_code', $company);
        $account = $query->first(['id', 'company_code', 'normal_balance']);
        if (!$account) throw new InvalidArgumentException('Akun V11 pada PT yang dipilih tidak ditemukan.');
        return $account;
    }

    private function emptyAccount(object $row): array
    {
        return ['account_id' => (string) $row->account_id, 'company_code' => (string) $row->company_code,
            'account_code' => (string) $row->account_code, 'account_name' => (string) $row->account_name,
            'account_type' => (string) $row->account_type, 'normal_balance' => (string) $row->normal_balance,
            'opening_debit_cents' => 0, 'opening_credit_cents' => 0,
            'period_debit_cents' => 0, 'period_credit_cents' => 0, 'journal_count' => 0];
    }

    private function finish(array $row): array
    {
        $sign = $row['normal_balance'] === 'CREDIT' ? -1 : 1;
        $opening = ($row['opening_debit_cents'] - $row['opening_credit_cents']) * $sign;
        $movement = ($row['period_debit_cents'] - $row['period_credit_cents']) * $sign;
        $row['opening_balance'] = self::amount($opening);
        $row['period_debit'] = self::amount($row['period_debit_cents']);
        $row['period_credit'] = self::amount($row['period_credit_cents']);
        $row['movement'] = self::amount($movement);
        $row['ending_balance'] = self::amount($opening + $movement);
        foreach (array_keys($row) as $key) if (str_ends_with($key, '_cents')) unset($row[$key]);
        return $row;
    }

    private function sign(object $coa): int { return $coa->normal_balance === 'CREDIT' ? -1 : 1; }
    private function dateColumn(array $filters): string { return ($filters['date_basis'] ?? 'BUSINESS') === 'JOURNAL' ? 'j.journal_date' : 'j.business_date'; }

    private function schemaReady(): void
    {
        foreach (self::REQUIRED as $table) if (!Schema::hasTable($table)) {
            throw new RuntimeException('Tabel GL V11 belum tersedia: '.$table);
        }
    }

    private static function cents(mixed $amount): int
    {
        $s = trim((string) ($amount ?? '0'));
        if (!preg_match('/^(-?)([0-9]+)(?:\.([0-9]{1,2}))?$/D', $s, $m)) {
            throw new RuntimeException('Nilai moneter jurnal V11 tidak valid.');
        }
        $whole = (int) $m[2];
        if ($whole > intdiv(PHP_INT_MAX, 100)) throw new RuntimeException('Nominal melampaui kapasitas perhitungan.');
        $cents = $whole * 100 + (int) str_pad($m[3] ?? '', 2, '0');
        return $m[1] === '-' ? -$cents : $cents;
    }

    private static function amount(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);
        return $sign.intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }
}
