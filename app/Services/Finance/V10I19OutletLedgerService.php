<?php
namespace App\Services\Finance;

use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\Finance\FinanceGeneralPostingReadGate;
use App\Support\Finance\V10I19Money as Money;
use App\Support\OutletScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/** Read-only general ledger outlet accordion; never touches journal source state. */
final class V10I19OutletLedgerService
{
    public function summary(Request $request): array
    {
        $f = $this->filters($request);
        $scope = $this->scope($request, $f);
        $account = $this->account($f['account_id']);
        $column = $f['date_basis'] === 'BUSINESS' ? 'e.business_date' : 'e.journal_date';

        // Two index-friendly group aggregates: opening history and selected period.
        // Do not count historical opening journals as period transactions.
        $opening = $this->base($f, $scope)->where($column, '<', $f['date_from'])
            ->select(['e.company_code', 'e.outlet_id'])
            ->selectRaw('SUM(l.debit) AS debit, SUM(l.credit) AS credit')
            ->groupBy('e.company_code', 'e.outlet_id')->get();
        $period = $this->base($f, $scope)->whereBetween($column, [$f['date_from'], $f['date_to']])
            ->select(['e.company_code', 'e.outlet_id'])
            ->selectRaw('SUM(l.debit) AS debit, SUM(l.credit) AS credit, COUNT(DISTINCT e.id) AS journal_count, COUNT(l.id) AS line_count')
            ->groupBy('e.company_code', 'e.outlet_id')->get();

        $groups = [];
        foreach ($opening as $r) {
            $key = $this->key((string) $r->company_code, $r->outlet_id);
            $groups[$key] = $this->emptyGroup($r->company_code, $r->outlet_id);
            $groups[$key]['opening_balance_cents'] = Money::signed($account->normal_balance, Money::cents($r->debit), Money::cents($r->credit));
        }
        foreach ($period as $r) {
            $key = $this->key((string) $r->company_code, $r->outlet_id);
            if (! isset($groups[$key])) $groups[$key] = $this->emptyGroup($r->company_code, $r->outlet_id);
            $groups[$key]['debit_cents'] = Money::cents($r->debit);
            $groups[$key]['credit_cents'] = Money::cents($r->credit);
            $groups[$key]['journal_count'] = (int) $r->journal_count;
            $groups[$key]['line_count'] = (int) $r->line_count;
        }

        $outletIds = array_values(array_unique(array_filter(array_map(fn ($x) => $x['outlet_id'], $groups))));
        $outlets = $outletIds ? DB::table('outlets')->whereIn('id', $outletIds)->get(['id','code','name'])->keyBy('id') : collect();
        $mappings = $outletIds && Schema::hasTable('finance_outlet_company_mappings')
            ? DB::table('finance_outlet_company_mappings')->where('is_active', true)->whereIn('outlet_id', $outletIds)
                ->get(['outlet_id', 'company_code'])->groupBy('outlet_id') : collect();
        $mappingWarnings = [];
        $companies = [];
        $totals = ['opening' => 0, 'debit' => 0, 'credit' => 0, 'ending' => 0, 'journal_count' => 0, 'line_count' => 0];
        foreach ($groups as $r) {
            $company = $r['company_code'];
            $id = $r['outlet_id'];
            $info = $id ? $outlets->get($id) : null;
            $mapped = $id ? ($mappings->get($id) ?? collect())->pluck('company_code')->map(fn ($x) => strtoupper((string) $x))->unique()->all() : [];
            $warnings = [];
            if ($id && ! $mapped) $warnings[] = 'Outlet belum mempunyai mapping PT aktif untuk pembandingan.';
            if ($id && $mapped && ! in_array($company, $mapped, true)) {
                $warnings[] = 'PT mapping sekarang berbeda dari PT yang tercatat pada jurnal historis.';
            }
            if ($id && ! $info) $warnings[] = 'Outlet pada jurnal tidak ditemukan di master saat ini.';
            $movement = Money::signed($account->normal_balance, $r['debit_cents'], $r['credit_cents']);
            $ending = $r['opening_balance_cents'] + $movement;
            $item = [
                'company_code' => $company, 'outlet_id' => $id,
                'outlet_code' => (string) ($info->code ?? ''),
                'outlet_name' => $id ? (string) ($info->name ?? 'Outlet tidak ditemukan') : 'Corporate',
                'opening_balance' => Money::display($r['opening_balance_cents']),
                'debit' => Money::display($r['debit_cents']), 'credit' => Money::display($r['credit_cents']),
                'movement' => Money::display($movement), 'ending_balance' => Money::display($ending),
                'journal_count' => $r['journal_count'], 'line_count' => $r['line_count'],
                'warnings' => $warnings,
            ];
            $companyKey = $company === '' ? 'UNMAPPED' : $company;
            if (! isset($companies[$companyKey])) $companies[$companyKey] = ['company_code' => $companyKey, 'outlets' => [], 'cents' => ['opening' => 0, 'debit' => 0, 'credit' => 0, 'ending' => 0], 'journal_count' => 0, 'line_count' => 0];
            $companies[$companyKey]['outlets'][] = $item;
            foreach (['opening' => $r['opening_balance_cents'], 'debit' => $r['debit_cents'], 'credit' => $r['credit_cents'], 'ending' => $ending] as $k => $cents) {
                $companies[$companyKey]['cents'][$k] += $cents;
                $totals[$k] += $cents;
            }
            $companies[$companyKey]['journal_count'] += $r['journal_count'];
            $companies[$companyKey]['line_count'] += $r['line_count'];
            if ($warnings) $mappingWarnings[] = $companyKey.' / '.$item['outlet_name'];
        }
        ksort($companies, SORT_STRING);
        foreach ($companies as &$company) {
            usort($company['outlets'], fn ($a, $b) => strcmp($a['outlet_name'].'|'.$a['outlet_id'], $b['outlet_name'].'|'.$b['outlet_id']));
            foreach ($company['cents'] as $k => $v) $company[$k === 'opening' ? 'opening_balance' : ($k === 'ending' ? 'ending_balance' : $k)] = Money::display($v);
            unset($company['cents']);
            $company['outlet_count'] = count($company['outlets']);
        }
        unset($company);

        // Independent scoped aggregate reconciles subtotal totals against the live posted lines.
        $check = $this->base($f, $scope)->whereBetween($column, [$f['date_from'], $f['date_to']])
            ->selectRaw('COALESCE(SUM(l.debit),0) AS debit, COALESCE(SUM(l.credit),0) AS credit, COUNT(l.id) AS line_count')->first();
        $balancedGroups = $totals['debit'] === Money::cents($check->debit ?? 0)
            && $totals['credit'] === Money::cents($check->credit ?? 0)
            && $totals['line_count'] === (int) ($check->line_count ?? 0);
        $balanceEquation = $totals['opening'] + Money::signed($account->normal_balance, $totals['debit'], $totals['credit']) === $totals['ending'];
        $status = ! $balancedGroups || ! $balanceEquation ? 'MISMATCH' : ($f['include_audit'] || $mappingWarnings || count($groups) === 0 ? 'UNVERIFIED' : 'VERIFIED');
        return [
            'account' => ['id' => (string) $account->id, 'code' => (string) $account->code, 'name' => (string) $account->name, 'normal_balance' => (string) $account->normal_balance],
            'filters' => $f, 'companies' => array_values($companies),
            'summary' => [
                'opening_balance' => Money::display($totals['opening']), 'debit' => Money::display($totals['debit']),
                'credit' => Money::display($totals['credit']), 'ending_balance' => Money::display($totals['ending']),
                'journal_count_by_outlet' => $totals['journal_count'], // May count one cross-outlet journal twice.
                'line_count' => $totals['line_count'], 'company_count' => count($companies), 'outlet_count' => count($groups),
                'reconciliation_status' => $status, 'group_totals_match' => $balancedGroups,
                'balance_equation_match' => $balanceEquation, 'mapping_warnings' => $mappingWarnings,
            ],
            'fingerprint' => $this->fingerprint($f, $groups, $totals, $status),
        ];
    }

    public function detail(Request $request): array
    {
        $f = $this->filters($request);
        $scope = $this->scope($request, $f);
        $account = $this->account($f['account_id']);
        $data = $request->validate([
            'company_code' => ['required', 'string', 'max:24', 'regex:/^[A-Za-z0-9_-]+$/'],
            'outlet_id' => ['required', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $company = strtoupper($data['company_code']);
        $outlet = $data['outlet_id'] === 'CORPORATE' ? null : $data['outlet_id'];
        if ($outlet !== null && ! in_array($outlet, $scope['allowed'], true)) {
            throw new InvalidArgumentException('Outlet tidak diizinkan.');
        }
        if ($outlet === null && ! $scope['corporate']) throw new InvalidArgumentException('Akses Corporate tidak tersedia.');
        if ($scope['company'] && $scope['company'] !== $company) throw new InvalidArgumentException('PT berada di luar scope.');
        if ($scope['outlet'] && $scope['outlet'] !== $outlet) throw new InvalidArgumentException('Outlet berada di luar scope.');
        $column = $f['date_basis'] === 'BUSINESS' ? 'e.business_date' : 'e.journal_date';
        $groupQuery = fn () => $this->base($f, $scope)
            ->where('e.company_code', $company)
            ->when($outlet === null, fn ($q) => $q->whereNull('e.outlet_id'), fn ($q) => $q->where('e.outlet_id', $outlet));
        $opening = $groupQuery()->where($column, '<', $f['date_from'])
            ->selectRaw('COALESCE(SUM(l.debit),0) AS debit, COALESCE(SUM(l.credit),0) AS credit')->first();
        $period = $groupQuery()->whereBetween($column, [$f['date_from'], $f['date_to']]);
        $sums = (clone $period)->selectRaw('COALESCE(SUM(l.debit),0) AS debit, COALESCE(SUM(l.credit),0) AS credit, COUNT(DISTINCT e.id) AS journal_count')->first();
        $openingCents = Money::signed($account->normal_balance, Money::cents($opening->debit ?? 0), Money::cents($opening->credit ?? 0));
        $debit = Money::cents($sums->debit ?? 0); $credit = Money::cents($sums->credit ?? 0);
        $paginator = $period->orderBy($column)->orderBy('e.journal_no')->orderBy('l.line_no')->orderBy('l.id')
            ->select(['l.id AS line_id', 'l.line_no', 'l.description AS line_description', 'l.debit', 'l.credit',
                'e.id AS journal_entry_id', 'e.journal_no', 'e.journal_date', 'e.business_date', 'e.source_type',
                'e.reference_no', 'e.description AS journal_description', 'e.status', 'e.company_code', 'e.outlet_id'])
            ->paginate((int) ($data['per_page'] ?? 25), ['*'], 'page', (int) ($data['page'] ?? 1));
        return [
            'account_id' => (string) $account->id, 'company_code' => $company, 'outlet_id' => $outlet,
            'opening_balance' => Money::display($openingCents), 'debit' => Money::display($debit), 'credit' => Money::display($credit),
            'ending_balance' => Money::display($openingCents + Money::signed($account->normal_balance, $debit, $credit)),
            'journal_count' => (int) ($sums->journal_count ?? 0),
            'items' => collect($paginator->items())->map(fn ($r) => [
                'line_id' => (string) $r->line_id, 'journal_entry_id' => (string) $r->journal_entry_id,
                'journal_no' => (string) $r->journal_no, 'journal_date' => (string) $r->journal_date, 'business_date' => (string) $r->business_date,
                'source_type' => (string) $r->source_type, 'reference_no' => (string) ($r->reference_no ?? ''),
                'description' => (string) ($r->line_description ?: $r->journal_description ?: ''),
                'debit' => Money::display(Money::cents($r->debit)), 'credit' => Money::display(Money::cents($r->credit)),
                'status' => (string) $r->status,
            ])->all(),
            'pagination' => ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'total' => $paginator->total(), 'per_page' => $paginator->perPage()],
        ];
    }

    private function account(string $id): object
    {
        $account = DB::table('finance_chart_of_accounts')->where('id', $id)->where('is_postable', true)
            ->first(['id', 'code', 'name', 'normal_balance']);
        if (! $account) throw new InvalidArgumentException('COA tidak ditemukan.');
        return $account;
    }

    private function filters(Request $request): array
    {
        $f = $request->validate([
            'account_id' => ['required', 'string', 'size:26'],
            'scope' => ['nullable', 'string', 'max:80'],
            'date_basis' => ['nullable', 'in:JOURNAL,BUSINESS'],
            'date_from' => ['required', 'date_format:Y-m-d'], 'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'marking' => ['nullable', 'in:ALL,MARKING,UNMARKING'],
            'source_type' => ['nullable', 'string', 'max:40'],
            'include_audit' => ['nullable', 'in:0,1,true,false'],
        ]);
        $start = CarbonImmutable::parse($f['date_from']);
        $end = CarbonImmutable::parse($f['date_to']);
        if ($start->diffInDays($end) > 366) throw new InvalidArgumentException('Rentang tanggal maksimum 366 hari.');
        return [
            'account_id' => (string) $f['account_id'], 'scope' => (string) ($f['scope'] ?? 'ALL'),
            'date_basis' => (string) ($f['date_basis'] ?? 'JOURNAL'),
            'date_from' => (string) $f['date_from'], 'date_to' => (string) $f['date_to'],
            'marking' => (string) ($f['marking'] ?? 'ALL'), 'source_type' => strtoupper((string) ($f['source_type'] ?? '')),
            'include_audit' => in_array(($f['include_audit'] ?? false), [true, 'true', '1', 1], true),
        ];
    }

    private function scope(Request $request, array $f): array
    {
        $scope = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $allowed = array_values(array_unique(array_filter(array_map('strval', $scope['outlet_ids'] ?? []))));
        $corporate = (bool) $request->attributes->get('outlet_scope_can_adjust', false) && ! OutletScope::isLocked($request);
        $requested = trim($f['scope']) ?: 'ALL';
        $selectedOutlet = null;
        $company = null;
        if (str_starts_with($requested, 'OUTLET:')) {
            $selectedOutlet = substr($requested, 7);
            if (! in_array($selectedOutlet, $allowed, true)) throw new InvalidArgumentException('Outlet berada di luar akses Anda.');
        } elseif (str_starts_with($requested, 'PT:')) {
            $company = strtoupper(substr($requested, 3));
            if (! preg_match('/^[A-Z0-9_-]{2,24}$/', $company)) throw new InvalidArgumentException('Kode PT tidak valid.');
            if (Schema::hasTable('finance_companies') && ! DB::table('finance_companies')->where('code', $company)->exists()) throw new InvalidArgumentException('PT tidak ditemukan.');
        } elseif ($requested !== 'ALL') {
            throw new InvalidArgumentException('Scope laporan tidak dikenal.');
        }
        return ['allowed' => $allowed, 'corporate' => $corporate, 'outlet' => $selectedOutlet, 'company' => $company];
    }

    private function base(array $f, array $scope): Builder
    {
        $query = DB::table('finance_journal_entry_lines AS l')->join('finance_journal_entries AS e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.account_id', $f['account_id']);
        if ($f['include_audit']) {
            $query->whereIn('e.status', ['POSTED','REVERSED']);
            FinanceGeneralPostingReadGate::applyAuditLinked($query, 'e');
        } else {
            $query->where('e.status', 'POSTED')->whereNull('e.reversal_of_journal_id')->whereNull('e.reversal_journal_id');
            FinanceGeneralPostingReadGate::applyActive($query, 'e');
        }
        if ($scope['company']) $query->where('e.company_code', $scope['company']);
        if ($scope['outlet']) $query->where('e.outlet_id', $scope['outlet']);
        $query->where(function ($q) use ($scope): void {
            if ($scope['allowed']) $q->whereIn('e.outlet_id', $scope['allowed']);
            if ($scope['corporate']) {
                if ($scope['allowed']) $q->orWhereNull('e.outlet_id');
                else $q->whereNull('e.outlet_id');
            }
            if (! $scope['allowed'] && ! $scope['corporate']) $q->whereRaw('1=0');
        });
        if ($f['marking'] !== 'ALL') $query->where('e.marking', $f['marking']);
        if ($f['source_type'] !== '') {
            $source = $f['source_type'];
            $query->where(function ($q) use ($source): void {
                $q->where('e.source_type', $source)->orWhere(function ($r) use ($source): void {
                    $r->where('e.source_type', 'REVERSAL')
                        ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(e.source_meta, '$.original_source_type')) = ?", [$source]);
                });
            });
        }
        return $query;
    }

    private function emptyGroup(mixed $company, mixed $outlet): array
    {
        return [
            'company_code' => strtoupper((string) $company), 'outlet_id' => $outlet ? (string) $outlet : null,
            'opening_balance_cents' => 0, 'debit_cents' => 0, 'credit_cents' => 0, 'journal_count' => 0, 'line_count' => 0,
        ];
    }
    private function key(string $company, mixed $outlet): string
    {
        return strtoupper($company).'|'.($outlet ?: 'CORPORATE');
    }
    private function fingerprint(array $f, array $groups, array $totals, string $status): string
    {
        ksort($groups, SORT_STRING);
        return hash('sha256', json_encode([$f, $groups, $totals, $status], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
