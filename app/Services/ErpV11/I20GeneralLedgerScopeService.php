<?php

namespace App\Services\ErpV11;

use App\Support\BackofficeOutletScope;
use App\Support\FinanceOutletFilter;
use App\Support\Finance\FinanceGeneralPostingReadGate;
use App\Support\Finance\V10I19Money as Money;
use App\Support\OutletScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * ERP V11 I20 — read-only General Ledger hierarchy.
 * All source amounts come from the already-posted GL lines; no new ledger.
 * Scope labels are derived from the journal's *historical* company/outlet values.
 */
final class I20GeneralLedgerScopeService
{
    private const COMPANY_CODES = ['BKJB', 'MDMF', 'APB'];
    private const CHAMBER_UNMAPPED = 'UNMAPPED';

    public function summary(Request $request): array
    {
        $f = $this->filters($request, false);
        $scope = $this->access($request, $f);
        $account = $this->account($f['account_id']);
        $date = $this->dateColumn($f);
        [$kindExpr, $idExpr] = $this->expressions();

        $select = "e.company_code AS company_code, {$kindExpr} AS scope_kind, {$idExpr} AS scope_id";
        $group = "e.company_code, {$kindExpr}, {$idExpr}";
        $opening = $this->base($f, $scope)
            ->where($date, '<', $f['date_from'])
            ->selectRaw($select)->selectRaw('COALESCE(SUM(l.debit),0) AS debit, COALESCE(SUM(l.credit),0) AS credit')
            ->groupByRaw($group)->get();
        $period = $this->base($f, $scope)
            ->whereBetween($date, [$f['date_from'], $f['date_to']])
            ->selectRaw($select)->selectRaw('COALESCE(SUM(l.debit),0) AS debit, COALESCE(SUM(l.credit),0) AS credit, COUNT(DISTINCT e.id) AS journal_count, COUNT(l.id) AS line_count')
            ->groupByRaw($group)->get();

        $groups = [];
        foreach ($opening as $r) {
            $key = $this->key($r);
            $groups[$key] = $this->emptyGroup($r);
            $groups[$key]['opening_cents'] = Money::signed($account->normal_balance, Money::cents($r->debit), Money::cents($r->credit));
        }
        foreach ($period as $r) {
            $key = $this->key($r);
            if (! isset($groups[$key])) $groups[$key] = $this->emptyGroup($r);
            $groups[$key]['debit_cents'] = Money::cents($r->debit);
            $groups[$key]['credit_cents'] = Money::cents($r->credit);
            $groups[$key]['journal_count'] = (int) $r->journal_count;
            $groups[$key]['line_count'] = (int) $r->line_count;
        }

        // A single batched outlet lookup; never a query per scope row.
        $outletIds = array_values(array_unique(array_map(
            fn ($g) => $g['scope_id'],
            array_filter(array_values($groups), fn ($g) => $g['scope_kind'] === 'OUTLET')
        )));
        $outlets = $outletIds ? DB::table('outlets')->whereIn('id', $outletIds)
            ->get(['id', 'code', 'name'])->keyBy('id') : collect();

        $rows = [];
        $totalOpening = $totalDebit = $totalCredit = $totalEnding = $totalLines = 0;
        $warnings = [];
        foreach ($groups as $g) {
            $company = $g['company_code'];
            $id = $g['scope_id'];
            $outlet = $g['scope_kind'] === 'OUTLET' ? $outlets->get($id) : null;
            $movement = Money::signed($account->normal_balance, $g['debit_cents'], $g['credit_cents']);
            $ending = $g['opening_cents'] + $movement;
            if ($g['scope_kind'] === 'CHAMBER' && $id === self::CHAMBER_UNMAPPED) {
                $warnings[] = $company.': ada jurnal tanpa identitas chamber; tidak dipetakan otomatis.';
            }
            if ($g['scope_kind'] === 'OUTLET' && ! $outlet) {
                $warnings[] = $company.': master outlet untuk ID '.$id.' tidak ditemukan.';
            }
            $rows[] = [
                'company_code' => $company, 'scope_kind' => $g['scope_kind'], 'scope_id' => $id,
                'scope_label' => $g['scope_kind'] === 'OUTLET'
                    ? (string) ($outlet->name ?? 'Outlet tidak tersedia')
                    : ($id === self::CHAMBER_UNMAPPED ? 'Chamber belum dipetakan' : 'Chamber '.$id),
                'outlet_code' => $g['scope_kind'] === 'OUTLET' ? (string) ($outlet->code ?? '') : null,
                'opening_balance' => Money::display($g['opening_cents']),
                'period_debit' => Money::display($g['debit_cents']),
                'period_credit' => Money::display($g['credit_cents']),
                'movement' => Money::display($movement),
                'ending_balance' => Money::display($ending),
                'journal_count' => $g['journal_count'], 'line_count' => $g['line_count'],
            ];
            $totalOpening += $g['opening_cents'];
            $totalDebit += $g['debit_cents'];
            $totalCredit += $g['credit_cents'];
            $totalEnding += $ending;
            $totalLines += $g['line_count'];
        }
        usort($rows, fn ($a, $b) => strcmp(
            $a['company_code'].'|'.$a['scope_kind'].'|'.$a['scope_label'].'|'.$a['scope_id'],
            $b['company_code'].'|'.$b['scope_kind'].'|'.$b['scope_label'].'|'.$b['scope_id']
        ));

        $independent = $this->base($f, $scope)->whereBetween($date, [$f['date_from'], $f['date_to']])
            ->selectRaw('COALESCE(SUM(l.debit),0) AS debit, COALESCE(SUM(l.credit),0) AS credit, COUNT(l.id) AS lines')->first();
        $matched = $totalDebit === Money::cents($independent->debit ?? 0)
            && $totalCredit === Money::cents($independent->credit ?? 0)
            && $totalLines === (int) ($independent->lines ?? 0)
            && $totalEnding === $totalOpening + Money::signed($account->normal_balance, $totalDebit, $totalCredit);

        return [
            'account' => [ 'id' => (string) $account->id, 'code' => (string) $account->code,
                'name' => (string) $account->name, 'normal_balance' => (string) $account->normal_balance ],
            'groups' => $rows,
            'summary' => [
                'opening_balance' => Money::display($totalOpening), 'period_debit' => Money::display($totalDebit),
                'period_credit' => Money::display($totalCredit), 'ending_balance' => Money::display($totalEnding),
                'scope_count' => count($rows), 'line_count' => $totalLines,
                'reconciliation_status' => $matched ? ($warnings || $f['include_audit'] ? 'UNVERIFIED' : 'VERIFIED') : 'MISMATCH',
                'group_totals_match' => $matched, 'warnings' => array_values(array_unique($warnings)),
            ],
        ];
    }

    public function detail(Request $request): array
    {
        $f = $this->filters($request, true);
        $scope = $this->access($request, $f);
        $account = $this->account($f['account_id']);
        $date = $this->dateColumn($f);
        [$kindExpr, $idExpr] = $this->expressions();
        $company = $f['company_code'];
        $kind = $f['scope_kind'];
        $id = $f['scope_id'];
        if ($scope['company'] && $scope['company'] !== $company) throw new InvalidArgumentException('PT berada di luar akses.');
        if ($kind === 'OUTLET' && ! in_array($id, $scope['allowed'], true)) throw new InvalidArgumentException('Outlet berada di luar akses.');
        if ($scope['outlet'] && ($kind !== 'OUTLET' || $scope['outlet'] !== $id)) throw new InvalidArgumentException('Outlet tidak sesuai filter.');
        if ($kind === 'CHAMBER' && ! $scope['corporate']) throw new InvalidArgumentException('Jurnal chamber membutuhkan akses corporate.');

        $build = fn () => $this->base($f, $scope)->where('e.company_code', $company)
            ->whereRaw("{$kindExpr} = ?", [$kind])->whereRaw("{$idExpr} = ?", [$id]);
        $opened = $build()->where($date, '<', $f['date_from'])
            ->selectRaw('COALESCE(SUM(l.debit),0) AS debit, COALESCE(SUM(l.credit),0) AS credit')->first();
        $openingCents = Money::signed($account->normal_balance, Money::cents($opened->debit ?? 0), Money::cents($opened->credit ?? 0));

        $period = $build()->whereBetween($date, [$f['date_from'], $f['date_to']]);
        $page = $f['page']; $perPage = $f['per_page']; $offset = ($page - 1) * $perPage;
        $prefixCents = 0;
        if ($offset > 0) {
            $prior = (clone $period)->select(['l.debit', 'l.credit'])
                ->orderBy($date)->orderBy('e.journal_no')->orderBy('l.line_no')->orderBy('l.id')->limit($offset);
            $sum = DB::query()->fromSub($prior, 'prior_lines')
                ->selectRaw('COALESCE(SUM(debit),0) AS debit, COALESCE(SUM(credit),0) AS credit')->first();
            $prefixCents = Money::signed($account->normal_balance, Money::cents($sum->debit ?? 0), Money::cents($sum->credit ?? 0));
        }
        $paginator = (clone $period)
            ->leftJoin('outlets as o', 'o.id', '=', 'e.outlet_id')
            ->orderBy($date)->orderBy('e.journal_no')->orderBy('l.line_no')->orderBy('l.id')
            ->select(['l.id AS line_id', 'l.description AS line_description', 'l.debit', 'l.credit',
                'e.id AS journal_entry_id', 'e.journal_no', 'e.journal_date', 'e.business_date',
                'e.company_code', 'e.outlet_id', 'e.marking', 'e.source_type', 'e.reference_no',
                'e.description AS journal_description', 'e.status', 'o.name AS outlet_name'])
            ->paginate($perPage, ['*'], 'page', $page);
        $running = $openingCents + $prefixCents;
        $items = [];
        foreach ($paginator->items() as $r) {
            $debit = Money::cents($r->debit); $credit = Money::cents($r->credit);
            $running += Money::signed($account->normal_balance, $debit, $credit);
            $items[] = [
                'line_id' => (string) $r->line_id, 'journal_entry_id' => (string) $r->journal_entry_id,
                'journal_no' => (string) $r->journal_no, 'journal_date' => (string) $r->journal_date,
                'business_date' => (string) $r->business_date, 'company_code' => (string) $r->company_code,
                'scope_label' => $kind === 'CHAMBER' ? ($id === self::CHAMBER_UNMAPPED ? 'Chamber belum dipetakan' : 'Chamber '.$id) : (string) ($r->outlet_name ?? 'Outlet'),
                'marking' => (string) $r->marking, 'source_type' => (string) $r->source_type,
                'reference_no' => (string) ($r->reference_no ?? ''),
                'description' => (string) ($r->line_description ?: $r->journal_description ?: ''),
                'debit' => Money::display($debit), 'credit' => Money::display($credit),
                'running_balance' => Money::display($running), 'status' => (string) $r->status,
            ];
        }
        return [
            'scope' => ['company_code' => $company, 'scope_kind' => $kind, 'scope_id' => $id],
            'opening_balance' => Money::display($openingCents),
            'page_opening_balance' => Money::display($openingCents + $prefixCents),
            'page_ending_balance' => Money::display($running),
            'items' => $items,
            'pagination' => [ 'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total() ],
        ];
    }

    private function filters(Request $request, bool $withDetail): array
    {
        foreach (['include_audit'] as $key) {
            if ($request->has($key) && is_string($request->input($key))) {
                $bool = filter_var($request->input($key), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($bool !== null) $request->merge([$key => $bool ? 1 : 0]);
            }
        }
        $rules = [
            'account_id' => ['required', 'string', 'size:26'],
            'scope' => ['nullable', 'string', 'max:80'], 'marking' => ['nullable', 'in:ALL,MARKING,UNMARKING'],
            'date_basis' => ['nullable', 'in:JOURNAL,BUSINESS'],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'source_type' => ['nullable', 'string', 'max:40'], 'include_audit' => ['nullable', 'boolean'],
        ];
        if ($withDetail) $rules += [
            'company_code' => ['required', 'in:BKJB,MDMF,APB,UNMAPPED'],
            'scope_kind' => ['required', 'in:OUTLET,CHAMBER'],
            'scope_id' => ['required', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ];
        $data = $request->validate($rules);
        return [
            'account_id' => $data['account_id'], 'scope' => trim($data['scope'] ?? 'ALL') ?: 'ALL',
            'marking' => $data['marking'] ?? 'ALL', 'date_basis' => $data['date_basis'] ?? 'BUSINESS',
            'date_from' => $data['date_from'], 'date_to' => $data['date_to'],
            'source_type' => strtoupper(trim($data['source_type'] ?? '')),
            'include_audit' => (bool) ($data['include_audit'] ?? false),
            'company_code' => strtoupper($data['company_code'] ?? ''),
            'scope_kind' => strtoupper($data['scope_kind'] ?? ''), 'scope_id' => $data['scope_id'] ?? '',
            'page' => max(1, (int) ($data['page'] ?? 1)),
            'per_page' => min(100, max(10, (int) ($data['per_page'] ?? 25))),
        ];
    }

    private function access(Request $request, array $f): array
    {
        $result = BackofficeOutletScope::resolve($request, FinanceOutletFilter::FILTER_ALL, false);
        $allowed = array_values(array_unique(array_filter(array_map('strval', $result['outlet_ids'] ?? []))));
        $corporate = (bool) $request->attributes->get('outlet_scope_can_adjust', false) && ! OutletScope::isLocked($request);
        $selectedCompany = null; $selectedOutlet = null;
        $requested = $f['scope'];
        if (str_starts_with($requested, 'PT:')) {
            $selectedCompany = strtoupper(substr($requested, 3));
            if (! in_array($selectedCompany, self::COMPANY_CODES, true)) throw new InvalidArgumentException('PT tidak dikenal.');
            if (Schema::hasTable('finance_companies') && ! DB::table('finance_companies')->where('code', $selectedCompany)->exists()) {
                throw new InvalidArgumentException('PT belum terdaftar.');
            }
        } elseif (str_starts_with($requested, 'OUTLET:')) {
            $selectedOutlet = substr($requested, 7);
            if (! in_array($selectedOutlet, $allowed, true)) throw new InvalidArgumentException('Outlet berada di luar akses.');
            if (! DB::table('outlets')->where('id', $selectedOutlet)->exists()) throw new InvalidArgumentException('Outlet tidak ditemukan.');
        } elseif ($requested !== 'ALL') {
            throw new InvalidArgumentException('Scope tidak dikenal.');
        }
        return ['allowed' => $allowed, 'corporate' => $corporate, 'company' => $selectedCompany, 'outlet' => $selectedOutlet];
    }

    private function account(string $id): object
    {
        $account = DB::table('finance_chart_of_accounts')->where('id', $id)->first(['id', 'code', 'name', 'normal_balance']);
        if (! $account) throw new InvalidArgumentException('CoA tidak ditemukan.');
        return $account;
    }

    private function base(array $f, array $scope): Builder
    {
        $q = DB::table('finance_journal_entry_lines AS l')->join('finance_journal_entries AS e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.account_id', $f['account_id']);
        if ($f['include_audit']) {
            $q->whereIn('e.status', ['POSTED', 'REVERSED']);
            FinanceGeneralPostingReadGate::applyAuditLinked($q, 'e');
        } else {
            $q->where('e.status', 'POSTED')->whereNull('e.reversal_of_journal_id')->whereNull('e.reversal_journal_id');
            FinanceGeneralPostingReadGate::applyActive($q, 'e');
        }
        if ($scope['company']) $q->where('e.company_code', $scope['company']);
        if ($scope['outlet']) $q->where('e.outlet_id', $scope['outlet']);
        $q->where(function ($inner) use ($scope): void {
            if ($scope['allowed']) $inner->whereIn('e.outlet_id', $scope['allowed']);
            if ($scope['corporate']) {
                if ($scope['allowed']) $inner->orWhereNull('e.outlet_id');
                else $inner->whereNull('e.outlet_id');
            }
            if (! $scope['allowed'] && ! $scope['corporate']) $inner->whereRaw('1=0');
        });
        if ($f['marking'] !== 'ALL') $q->where('e.marking', $f['marking']);
        if ($f['source_type'] !== '') {
            $q->where(function ($inside) use ($f): void {
                $inside->where('e.source_type', $f['source_type'])
                    ->orWhere(function ($rev) use ($f): void {
                        $rev->where('e.source_type', 'REVERSAL')
                            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(e.source_meta, '$.original_source_type')) = ?", [$f['source_type']]);
                    });
            });
        }
        return $q;
    }

    private function expressions(): array
    {
        $chamber = "COALESCE(".
            "CASE WHEN UPPER(JSON_UNQUOTE(JSON_EXTRACT(e.source_meta, '$.scope_type'))) = 'CHAMBER' ".
            "THEN NULLIF(JSON_UNQUOTE(JSON_EXTRACT(e.source_meta, '$.scope_id')), '') END, ".
            "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(e.source_meta, '$.chamber_code')), ''), ".
            "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(e.source_meta, '$.chamber')), ''), 'UNMAPPED')";
        return ["CASE WHEN e.outlet_id IS NULL THEN 'CHAMBER' ELSE 'OUTLET' END",
            "CASE WHEN e.outlet_id IS NULL THEN {$chamber} ELSE e.outlet_id END"];
    }

    private function emptyGroup(object $r): array
    {
        return [
            'company_code' => strtoupper((string) ($r->company_code ?: 'UNMAPPED')),
            'scope_kind' => (string) $r->scope_kind, 'scope_id' => (string) $r->scope_id,
            'opening_cents' => 0, 'debit_cents' => 0, 'credit_cents' => 0,
            'journal_count' => 0, 'line_count' => 0,
        ];
    }
    private function key(object $r): string
    {
        return (string) $r->company_code.'|'.(string) $r->scope_kind.'|'.(string) $r->scope_id;
    }
    private function dateColumn(array $f): string
    {
        return $f['date_basis'] === 'JOURNAL' ? 'e.journal_date' : 'e.business_date';
    }
}
