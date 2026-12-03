<?php

namespace App\Services\ErpCoaFinanceV1;

use App\Support\OutletScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * I12 is an accounting READER, never a writer or an activation of the I06 crosswalk.
 * Payroll I13, HPP I17 and legacy COGS remain distinct ledgers/source lifecycles.
 */
final class I12PayrollHppCogsCoaAuditService
{
    public const CONTRACT = 'ERP-COA-FINANCE-V1-I12';
    public const GATE = 'BLOCKED_PENDING_FINANCE_AND_LIVE_DB_SIGNOFF';
    public const DOMAINS = ['payroll', 'hpp', 'cogs'];

    public function __construct(private readonly I05OutletPaymentMappingService $outlets) {}

    /** @return array{0:array,1:bool} */
    private function scope(Request $request, string $company, string $domain): array
    {
        if (!in_array($domain, self::DOMAINS, true)) abort(404);
        $this->outlets->assertReady($company);
        $tables = [I03CanonicalCoaService::MASTER, I06CanonicalGlBridgeService::MAP,
            'finance_outlet_company_mappings', 'outlets', 'finance_general_postings'];
        $extra = match ($domain) {
            'payroll' => ['finance_payroll_posting_inbox', 'finance_v11_i13_payroll_maps',
                'finance_v11_i13_payroll_accruals', 'finance_v11_i13_payroll_payments',
                'finance_payroll_payments'],
            'hpp' => ['finance_v11_i17_events', 'finance_v11_i17_maps', 'cogs_calculation_runs',
                'finance_cogs_postings', 'finance_v11_i11_sales_recon_links'],
            'cogs' => ['finance_cogs_postings', 'finance_cogs_posting_journals',
                'finance_cogs_account_mappings', 'cogs_calculation_runs', 'finance_v11_i17_events'],
        };
        foreach (array_merge($tables, $extra) as $table) {
            if (!Schema::hasTable($table)) {
                throw ValidationException::withMessages(['setup' => ["Tabel {$table} belum tersedia. Periksa migrasi I03/I06 dan Finance V11."]]);
            }
        }
        $corporate = (bool) $request->attributes->get('outlet_scope_can_adjust', false)
            && !OutletScope::isLocked($request);
        if ($company === 'APB') {
            if (!$corporate) abort(403, 'CoA APB independen; audit PT-wide memerlukan corporate scope.');
            return [[], true];
        }
        return [$this->outlets->allowedOutlets($request, $company), $corporate];
    }

    public function catalog(Request $request, string $company, string $domain): array
    {
        [$allowed, $corporate] = $this->scope($request, $company, $domain);
        return ['contract' => self::CONTRACT, 'company_code' => $company, 'domain' => $domain,
            'today' => CarbonImmutable::now('Asia/Makassar')->toDateString(),
            'business_timezone' => 'Asia/Makassar', 'default_marking' => 'UNMARKING',
            'outlets' => $company === 'APB' ? [] : DB::table('outlets')->whereIn('id', $allowed)
                ->orderBy('name')->get(['id', 'name'])->all(),
            'corporate_scope' => $corporate, 'apb_independent' => true,
            'sources' => match ($domain) {'payroll' => ['PAYROLL', 'BONUS'],
                'hpp' => ['COGS', 'VARIANCE', 'SPOIL', 'RECLASS'], 'cogs' => ['LEGACY_COGS']},
            'posting_armed' => false, 'read_only' => true, 'production_readiness' => self::GATE];
    }

    public function sources(Request $request, string $company, string $domain, ?string $outlet,
        string $from, string $to, string $marking): array
    {
        [$allowed] = $this->scope($request, $company, $domain);
        if ($from > $to || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 31) {
            throw ValidationException::withMessages(['date_from' => ['Jendela audit maksimal 31 hari.']]);
        }
        if ($company === 'APB' && $outlet) abort(422, 'Audit APB memakai PT-wide corporate scope.');
        if ($outlet && $company !== 'APB') $this->outlets->requireOutlet($company, $outlet, $allowed);
        $table = match ($domain) {'payroll' => 'finance_payroll_posting_inbox',
            'hpp' => 'finance_v11_i17_events', 'cogs' => 'finance_cogs_postings'};
        $q = DB::table($table.' as s')->where('s.company_code', $company);
        if ($company !== 'APB') {
            if ($outlet) $q->where('s.outlet_id', $outlet);
            else $q->whereIn('s.outlet_id', $allowed);
        }
        if ($domain === 'payroll') {
            $q->leftJoin('finance_v11_i13_payroll_accruals as a', 'a.payroll_posting_id', '=', 's.id')
                ->leftJoin('finance_general_postings as g', 'g.id', '=', 'a.general_posting_id')
                ->where('s.source_system', 'HR_BACKOFFICE')
                ->whereIn('s.request_type', ['PAYROLL', 'BONUS'])
                ->whereBetween('s.business_date', [$from, $to])
                ->where(fn ($x) => $x->where('g.marking', $marking)
                    ->when($marking === 'UNMARKING', fn ($y) => $y->orWhereNull('g.id')));
            $fields = ['s.id', 's.request_type as kind', 's.company_code', 's.outlet_id',
                's.business_date', 's.status', 's.gross_pay as amount',
                'g.marking as posting_marking', 'g.status as general_posting_status'];
        } elseif ($domain === 'hpp') {
            $q->whereBetween('s.business_date', [$from, $to])->where('s.marking', $marking);
            $fields = ['s.id', 's.source_type as kind', 's.company_code', 's.outlet_id',
                's.business_date', 's.status', 's.marking as posting_marking'];
        } else {
            $q->leftJoin('finance_cogs_posting_journals as j', function ($join) use ($marking): void {
                $join->on('j.cogs_posting_id', '=', 's.id')
                    ->on('j.posting_version', '=', 's.posting_version')
                    ->where('j.marking', $marking)->whereNull('j.reversal_journal_id')
                    ->whereNull('j.reversed_at');
            })->whereBetween('s.journal_date', [$from, $to]);
            if ($marking === 'MARKING') $q->whereNotNull('j.id');
            else $q->where(function ($w): void {
                $w->whereNotNull('j.id')->orWhereNotExists(function ($sub): void {
                    $sub->selectRaw('1')->from('finance_cogs_posting_journals as active_j')
                        ->whereColumn('active_j.cogs_posting_id', 's.id')
                        ->whereColumn('active_j.posting_version', 's.posting_version')
                        ->whereNull('active_j.reversal_journal_id')->whereNull('active_j.reversed_at');
                });
            });
            $fields = ['s.id', 's.company_code', 's.outlet_id',
                's.journal_date as business_date', 's.status', 's.final_cogs_value as amount',
                'j.marking as posting_marking', 'j.amount as allocated_amount'];
        }
        $items = $q->orderByDesc('business_date')->orderByDesc('s.id')->limit(50)->get($fields)
            ->map(function ($row) use ($domain) { $row->kind = $row->kind ?? 'LEGACY_COGS';
                if ($domain === 'hpp') $row->amount = null; return $row; });
        return ['contract' => self::CONTRACT, 'domain' => $domain, 'company_code' => $company,
            'marking' => $marking, 'items' => $items->all(), 'limit' => 50, 'read_only' => true,
            'note' => 'Sumber existing saja; payroll tanpa GP UNASSIGNED, HPP event memakai marking tersimpan, COGS legacy hanya alokasi jurnal yang benar-benar tercatat.',
            'db_writes' => 0];
    }

    public function preview(Request $request, string $company, string $domain, string $id, string $marking): array
    {
        [$allowed] = $this->scope($request, $company, $domain);
        $table = match ($domain) {'payroll' => 'finance_payroll_posting_inbox',
            'hpp' => 'finance_v11_i17_events', 'cogs' => 'finance_cogs_postings'};
        $s = DB::table($table)->where('id', $id)->where('company_code', $company)->first();
        if (!$s) abort(404, 'Dokumen tidak ditemukan dalam PT ini.');
        if ($company !== 'APB') $this->outlets->requireOutlet($company, (string) $s->outlet_id, $allowed);
        $issues = [];
        $date = (string) ($s->business_date ?? $s->journal_date);
        $outlet = (string) ($s->outlet_id ?? '');
        if ($company === 'APB' && $outlet !== '') $issues[] = 'APB_OUTLET_OWNERSHIP_REQUIRES_LIVE_SIGNOFF';
        if ($outlet && !DB::table('finance_outlet_company_mappings')->where('company_code', $company)
            ->where('outlet_id', $outlet)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $date))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->exists()) $issues[] = 'PT_OUTLET_BUSINESS_DATE_MAPPING_UNVERIFIED';
        $segments = match ($domain) {
            'payroll' => $this->payroll($s, $marking, $issues),
            'hpp' => $this->hpp($s, $marking, $issues),
            'cogs' => $this->cogs($s, $marking, $issues),
        };
        $debit = 0; $credit = 0;
        foreach ($segments as &$segment) {
            foreach ($segment['lines'] as &$line) {
                $account = $this->canonical($company, $outlet, $domain, $line, $issues);
                $line['code'] = $account['code'] ?? null;
                $line['name'] = $account['name'] ?? null;
                $debit += $line['debit_cents']; $credit += $line['credit_cents'];
                $line['debit'] = self::money($line['debit_cents']);
                $line['credit'] = self::money($line['credit_cents']);
                unset($line['debit_cents'], $line['credit_cents'], $line['coa_key']);
            }
            unset($line);
        }
        unset($segment);
        if (!$segments) $issues[] = 'NO_SELECTED_MARKING_JOURNAL_EVIDENCE';
        if ($debit !== $credit || (!$debit && $segments)) $issues[] = 'AUDIT_LINES_NOT_BALANCED';
        $issues[] = 'I06_CANONICAL_GL_CUTOVER_NOT_ARMED';
        $issues[] = 'SOURCE_FINGERPRINT_GL_AND_VALUATION_REPLAY_PENDING';
        return ['contract' => self::CONTRACT, 'mode' => 'READ_ONLY_CANONICAL_COST_COA_AUDIT',
            'domain' => $domain, 'id' => $id, 'company_code' => $company, 'outlet_id' => $s->outlet_id,
            'business_date' => $date, 'marking_filter' => $marking, 'source_status' => $s->status,
            'segments' => $segments, 'total_debit' => self::money($debit),
            'total_credit' => self::money($credit), 'balanced_by_amount' => $debit > 0 && $debit === $credit,
            'blockers' => array_values(array_unique($issues)), 'posting_armed' => false,
            'source_accounting_verified' => false, 'production_readiness' => self::GATE,
            'db_writes' => 0, 'gl_writes' => 0];
    }

    private function payroll(object $p, string $marking, array &$issues): array
    {
        if ($p->source_system !== 'HR_BACKOFFICE' || !in_array($p->request_type, ['PAYROLL','BONUS'], true)) {
            abort(422, 'Hanya payroll HR source PAYROLL/BONUS yang bisa diaudit.');
        }
        $gross = self::cents($p->gross_pay); $ded = self::cents($p->deductions);
        $net = self::cents($p->net_pay);
        if ($gross <= 0 || $ded < 0 || $net < 0 || $gross !== $ded + $net) $issues[] = 'PAYROLL_GROSS_DEDUCTION_NET_MISMATCH';
        if ($p->request_type === 'BONUS') $issues[] = 'BONUS_PRODUCTION_VS_ADMINISTRATIVE_COST_CLASSIFICATION_REQUIRES_FINANCE_SIGNOFF';
        if ($p->currency !== 'IDR') $issues[] = 'PAYROLL_CURRENCY_NOT_IDR';
        if ((string) $p->period_from > (string) $p->period_to || (string) $p->business_date < (string) $p->period_from)
            $issues[] = 'PAYROLL_PERIOD_CUTOFF_REQUIRES_REVIEW';
        if (DB::table('finance_payroll_payments')->where('payroll_posting_id', $p->id)->exists())
            $issues[] = 'LEGACY_PAYROLL_PAYMENT_COLLISION';
        $a = DB::table('finance_v11_i13_payroll_accruals')->where('payroll_posting_id', $p->id)->first();
        if (!$a) { $issues[] = 'V11_PAYROLL_ACCRUAL_NOT_STAGED'; return []; }
        // I13 fingerprint also hashes recipient snapshots and split components;
        // it is intentionally NOT equal to the HR inbox source_fingerprint.
        $issues[] = 'I13_PAYROLL_COMPONENT_FINGERPRINT_REPLAY_PENDING';
        if ($a->company_code !== $p->company_code || (string) $a->outlet_id !== (string) $p->outlet_id)
            $issues[] = 'PAYROLL_ACCRUAL_PT_OUTLET_MISMATCH';
        if ((int) $a->recipient_count !== (int) $p->employee_count) $issues[] = 'RECIPIENT_COUNT_CHANGED';
        $pph = self::cents($a->pph21); $bpjs = self::cents($a->bpjs_employee);
        if ($p->request_type === 'BONUS' && $pph !== 0) $issues[] = 'BONUS_CONTAINS_PAYROLL_PPH21_AMOUNT';
        $cash = self::cents($a->cashbon); $other = self::cents($a->other_deductions);
        if (self::cents($a->gross) !== $gross || self::cents($a->deductions) !== $ded
            || self::cents($a->net) !== $net || $ded !== $pph + $bpjs + $cash + $other)
            $issues[] = 'PAYROLL_COMPONENTS_DO_NOT_RECONCILE';
        $segments = [];
        $gp = $this->gp($a->general_posting_id, $p, (string) $p->business_date, $issues);
        if ($gp && $gp->marking === $marking) {
            $lines = [self::line($p->request_type === 'BONUS' ? 'BONUS_EXPENSE' : 'SALARY_EXPENSE', $gross, 0),
                self::line('SALARY_PAYABLE', 0, $net), self::line('PPH21_PAYABLE', 0, $pph),
                self::line('BPJS_EMPLOYEE_PAYABLE', 0, $bpjs), self::line('CASHBON_RECEIVABLE', 0, $cash),
                self::line('OTHER_DEDUCTION_CLEARING', 0, $other)];
            $segments[] = ['kind' => 'PAYROLL_ACCRUAL_'.$p->request_type, 'status' => $a->status,
                'general_posting_status' => $gp->status, 'marking' => $gp->marking,
                'journal_id' => $a->posted_journal_id, 'lines' => array_values(array_filter($lines, self::nonzero(...)))];
            if ($gp->status === 'POSTED') $issues[] = 'PAYROLL_ACCRUAL_ALREADY_POSTED_DO_NOT_REPOST';
            if ($a->reversal_journal_id) $issues[] = 'PAYROLL_ACCRUAL_HAS_REVERSAL';
        } elseif (!$gp && $marking === 'UNMARKING') $issues[] = 'PAYROLL_ACCRUAL_GP_UNASSIGNED';
        $payments = DB::table('finance_v11_i13_payroll_payments')->where('payroll_posting_id', $p->id)
            ->orderBy('payment_date')->limit(51)->get();
        if ($payments->count() > 50) $issues[] = 'PAYROLL_PAYMENT_COUNT_EXCEEDS_50_AUDIT_INCOMPLETE';
        $sum = 0;
        foreach ($payments as $payment) {
            $amount = self::cents($payment->amount); $sum += $amount;
            if ($amount <= 0) $issues[] = 'PAYROLL_PAYMENT_NOT_POSITIVE';
            if ($payment->company_code !== $p->company_code) $issues[] = 'PAYROLL_PAYMENT_COMPANY_MISMATCH';
            if ((string) $payment->payment_date < (string) $p->business_date) $issues[] = 'PAYROLL_PAYMENT_BEFORE_ACCRUAL_BUSINESS_DATE';
            $paymentGp = $this->gp($payment->general_posting_id, $p, (string) $payment->payment_date, $issues);
            if ($paymentGp && $paymentGp->marking === $marking) {
                $segments[] = ['kind' => 'PAYROLL_PAYMENT', 'status' => $payment->status,
                    'business_date' => $payment->payment_date, 'journal_id' => $payment->posted_journal_id,
                    'marking' => $paymentGp->marking, 'general_posting_status' => $paymentGp->status,
                    'lines' => [self::line('SALARY_PAYABLE', $amount, 0),
                        self::line('BANK_PAYMENT', 0, $amount, (string) $payment->bank_v11_coa_id)]];
                if ($paymentGp->status === 'POSTED') $issues[] = 'PAYROLL_PAYMENT_ALREADY_POSTED_DO_NOT_REPOST';
                if ($payment->reversal_journal_id) $issues[] = 'PAYROLL_PAYMENT_HAS_REVERSAL';
            }
        }
        if ($sum > $net) $issues[] = 'PAYROLL_PAYMENTS_EXCEED_NET';
        $issues[] = 'PAYROLL_HR_RECIPIENT_FROZEN_EVIDENCE_NOT_REPLAYED';
        return $segments;
    }

    private function hpp(object $e, string $marking, array &$issues): array
    {
        if ($e->marking !== $marking) abort(404, 'Marking event HPP tidak sesuai filter.');
        if (!in_array($e->source_type, ['COGS','VARIANCE','SPOIL','RECLASS'], true)) abort(422);
        $snapshot = json_decode((string) $e->source_snapshot, true);
        $src = is_array($snapshot) ? ($snapshot['source'] ?? []) : [];
        if (!is_array($src) || ($src['type'] ?? null) !== $e->source_type
            || (string) ($src['reference_id'] ?? '') !== (string) $e->reference_id
            || (string) ($src['business_date'] ?? '') !== (string) $e->business_date
            || (string) ($src['outlet_id'] ?? '') !== (string) $e->outlet_id)
            $issues[] = 'HPP_SOURCE_SNAPSHOT_IDENTITY_MISMATCH';
        // I17 event fingerprint hashes the source object PLUS allocations.
        $expectedFingerprint = hash('sha256', json_encode([$src, $snapshot['allocations'] ?? []],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        if ($expectedFingerprint !== $e->source_fingerprint) $issues[] = 'I17_EVENT_FINGERPRINT_MISMATCH';
        $issues[] = 'HPP_SOURCE_FINGERPRINT_NEEDS_LIVE_REPLAY';
        $gp = $this->gp($e->general_posting_id, $e, (string) $e->business_date, $issues);
        if (!$gp) $issues[] = 'HPP_GP_NOT_LINKED';
        if ($gp && $gp->marking !== $marking) $issues[] = 'HPP_EVENT_GP_MARKING_MISMATCH';
        if ($e->posted_journal_id || $gp?->status === 'POSTED') $issues[] = 'HPP_ALREADY_POSTED_DO_NOT_REPOST';
        if ($e->reversal_journal_id) $issues[] = 'HPP_EVENT_HAS_REVERSAL';
        $lines = [];
        if ($e->source_type === 'COGS') {
            $v = self::cents($src['value'] ?? '0');
            if ($v <= 0) $issues[] = 'HPP_FINAL_COGS_NOT_POSITIVE';
            $lines = [self::line('COGS_EXPENSE', max(0, $v), 0), self::line('INVENTORY', 0, max(0, $v))];
            $run = DB::table('cogs_calculation_runs')->where('id', $e->reference_id)->first();
            if (!$run || $run->status !== 'closed' || !$run->closed_at || (int) $run->attention_count !== 0
                || (int) $run->data_quality_score < 100 || self::cents($run->reconciliation_difference) !== 0
                || (string) $run->source_fingerprint !== (string) ($src['source_fingerprint'] ?? '')
                || self::cents($run->final_cogs_value) !== $v || (string) $run->outlet_id !== (string) $e->outlet_id)
                $issues[] = 'HPP_CLOSED_RUN_VALUATION_OR_FINGERPRINT_NOT_CLEAN';
            if (DB::table('finance_cogs_postings')->where('cogs_calculation_run_id', $e->reference_id)->exists())
                $issues[] = 'HPP_LEGACY_COGS_SAME_RUN_COLLISION';
            if ($run && DB::table('finance_v11_i17_events')->where('outlet_id', $e->outlet_id)
                ->where('id', '<>', $e->id)->whereIn('source_type', ['VARIANCE','SPOIL'])
                ->whereIn('status', ['DRAFT','POSTED'])
                ->whereBetween('business_date', [$run->period_from, $run->period_to])->exists())
                $issues[] = 'HPP_VARIANCE_SPOIL_DOUBLE_COUNT_RISK';
        } elseif ($e->source_type === 'VARIANCE') {
            $short = self::cents($src['shortage'] ?? '0'); $surplus = self::cents($src['surplus'] ?? '0');
            if ($short < 0 || $surplus < 0 || $short + $surplus <= 0)
                $issues[] = 'HPP_VARIANCE_INVALID_SIGN_OR_ZERO';
            $lines = [self::line('VARIANCE_LOSS', $short, 0), self::line('INVENTORY', 0, $short),
                self::line('INVENTORY', $surplus, 0), self::line('VARIANCE_GAIN', 0, $surplus)];
            $issues[] = 'STOCK_OPNAME_VARIANCE_LIVE_EVIDENCE_NOT_REPLAYED';
        } elseif ($e->source_type === 'SPOIL') {
            $v = self::cents($src['value'] ?? '0');
            if ($v <= 0) $issues[] = 'HPP_SPOIL_VALUATION_NOT_POSITIVE';
            $lines = [self::line('SPOIL_EXPENSE', $v, 0), self::line('INVENTORY', 0, $v)];
            $issues[] = 'STOCK_SPOIL_MOVEMENT_VALUATION_NOT_REPLAYED';
        } else {
            $v = self::cents($src['revenue'] ?? '0'); $alloc = $snapshot['allocations'] ?? [];
            $lines[] = self::line('REVENUE_GENERAL', $v, 0);
            $total = 0;
            if (!is_array($alloc)) $alloc = [];
            foreach ($alloc as $category => $amount) {
                if (!in_array($category, ['BAR','KITCHEN','SNACK','OTHER'], true)) {
                    $issues[] = 'HPP_RECLASS_UNKNOWN_CATEGORY'; continue;
                }
                $cents = self::cents($amount); $total += $cents;
                $lines[] = self::line('REVENUE_'.$category, 0, $cents);
            }
            if ($v <= 0 || $total !== $v) $issues[] = 'HPP_RECLASS_ALLOCATION_REVENUE_MISMATCH';
            if (empty($src['source_gp_id']) || !DB::table('finance_general_postings')
                ->where('id', $src['source_gp_id'])->where('company_code', $e->company_code)
                ->where('marking', $marking)->where('status', 'POSTED')->exists())
                $issues[] = 'HPP_RECLASS_POSTED_SALES_GP_EVIDENCE_MISSING';
            $issues[] = 'RECLASS_ONLY_DO_NOT_DUPLICATE_ORIGINAL_SALES';
            $issues[] = 'RECLASS_SOURCE_REVENUE_ACCOUNT_AND_CATEGORY_EVIDENCE_REPLAY_PENDING';
        }
        $lines = array_values(array_filter($lines, self::nonzero(...)));
        if (in_array($e->source_type, ['VARIANCE','SPOIL'], true) && DB::table('cogs_calculation_runs')
            ->where('outlet_id', $e->outlet_id)->where('status', 'closed')
            ->where('period_from', '<=', $e->business_date)->where('period_to', '>=', $e->business_date)->exists())
            $issues[] = 'HPP_EVENT_INSIDE_CLOSED_COGS_PERIOD_DOUBLE_COUNT_RISK';
        return [['kind' => 'V11_'.$e->source_type, 'status' => $e->status, 'marking' => $e->marking,
            'general_posting_status' => $gp?->status, 'journal_id' => $e->posted_journal_id,
            'lines' => $lines]];
    }

    private function cogs(object $p, string $marking, array &$issues): array
    {
        $j = DB::table('finance_cogs_posting_journals')->where('cogs_posting_id', $p->id)
            ->where('posting_version', $p->posting_version)->where('marking', $marking)
            ->whereNull('reversal_journal_id')->whereNull('reversed_at')->limit(2)->get();
        if ($j->count() > 1) $issues[] = 'COGS_LEGACY_DUPLICATE_POSTED_MARKING_JOURNAL';
        if ($j->isEmpty()) { $issues[] = 'COGS_LEGACY_MARKING_HAS_NO_ACTIVE_JOURNAL'; return []; }
        $run = DB::table('cogs_calculation_runs')->where('id', $p->cogs_calculation_run_id)->first();
        if (!$run || $run->status !== 'closed' || !$run->closed_at || (int) $run->attention_count !== 0
            || (int) $run->data_quality_score < 100 || self::cents($run->reconciliation_difference) !== 0
            || (string) $run->source_fingerprint !== (string) $p->source_fingerprint
            || (string) $run->outlet_id !== (string) $p->outlet_id)
            $issues[] = 'LEGACY_COGS_RUN_VALUATION_SOURCE_CHANGED_OR_NOT_CLOSED';
        if ($run && self::cents($run->final_cogs_value) !== self::cents($p->final_cogs_value))
            $issues[] = 'LEGACY_COGS_FINAL_VALUE_MISMATCH';
        if (DB::table('finance_v11_i17_events')->where('source_type', 'COGS')
            ->where('reference_id', $p->cogs_calculation_run_id)->exists())
            $issues[] = 'LEGACY_COGS_V11_SAME_RUN_COLLISION';
        $m = $p->mapping_id ? DB::table('finance_cogs_account_mappings')->where('id', $p->mapping_id)->first() : null;
        if (!$m || !$m->is_active || $m->company_code !== $p->company_code
            || ($m->outlet_id && (string) $m->outlet_id !== (string) $p->outlet_id))
            $issues[] = 'LEGACY_COGS_PINNED_MAPPING_MISSING_OR_STALE';
        $segments = [];
        foreach ($j as $entry) {
            $value = self::cents($entry->amount);
            if ($value <= 0) $issues[] = 'LEGACY_COGS_ALLOCATION_NON_POSITIVE';
            $segments[] = ['kind' => 'LEGACY_COGS_ACTUAL_POSTED_ALLOCATION', 'status' => $p->status,
                'marking' => $entry->marking, 'journal_id' => $entry->journal_entry_id,
                'reversed_at' => $entry->reversed_at, 'posting_version' => $entry->posting_version,
                'lines' => [self::line('COGS_EXPENSE', $value, 0, (string) ($m->cogs_account_id ?? ''), 'legacy'),
                    self::line('INVENTORY', 0, $value, (string) ($m->inventory_account_id ?? ''), 'legacy')]];
        }
        $issues[] = 'LEGACY_COGS_POSTING_ALREADY_EXISTS_DO_NOT_REPOST';
        return $segments;
    }

    private function gp(?string $id, object $s, string $date, array &$issues): ?object
    {
        if (!$id) return null;
        $gp = DB::table('finance_general_postings')->where('id', $id)
            ->first(['id','company_code','outlet_id','business_date','marking','status']);
        if (!$gp) { $issues[] = 'GENERAL_POSTING_REFERENCE_DANGLING'; return null; }
        if ((string) $gp->company_code !== (string) $s->company_code
            || (string) ($gp->outlet_id ?? '') !== (string) ($s->outlet_id ?? '')
            || (string) $gp->business_date !== $date) $issues[] = 'GENERAL_POSTING_PT_OUTLET_OR_DATE_MISMATCH';
        return $gp;
    }

    private function canonical(string $company, string $outlet, string $domain, array $line, array &$issues): ?array
    {
        $role = $line['role']; $key = $line['coa_key'];
        if ($key) { $ids = [$key]; }
        elseif ($domain === 'payroll') {
            $maps = DB::table('finance_v11_i13_payroll_maps')->where('company_code', $company)
                ->where('role', $role)->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('outlet_id')->when($outlet !== '', fn ($x) => $x->orWhere('outlet_id', $outlet)))
                ->orderByRaw('CASE WHEN outlet_id IS NULL THEN 1 ELSE 0 END')->limit(3)->get();
            if ($maps->isEmpty()) { $issues[] = 'V11_ROLE_MAP_MISSING:'.$role; return null; }
            $chosen = $maps->first();
            if ($maps->filter(fn ($x) => (string) ($x->outlet_id ?? '') === (string) ($chosen->outlet_id ?? ''))->count() !== 1)
                $issues[] = 'V11_ROLE_MAP_AMBIGUOUS:'.$role;
            if (!$chosen->outlet_id && $outlet !== '') $issues[] = 'PAYROLL_ROLE_PT_WIDE_MAP_REQUIRES_OUTLET_REVIEW:'.$role;
            $ids = [(string) $chosen->v11_coa_id];
        } else {
            $maps = DB::table('finance_v11_i17_maps')->where('company_code', $company)
                ->where('outlet_id', $outlet)->where('role', $role)->where('is_active', true)
                ->limit(2)->get();
            if ($maps->count() !== 1) { $issues[] = 'HPP_ROLE_MAP_MISSING_OR_AMBIGUOUS:'.$role; return null; }
            $ids = [(string) $maps->first()->v11_coa_id];
        }
        $q = DB::table(I06CanonicalGlBridgeService::MAP.' as m')
            ->join(I03CanonicalCoaService::MASTER.' as c', 'c.id', '=', 'm.canonical_coa_id')
            ->where('m.company_code', $company)->where('c.company_code', $company)
            ->where('c.workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
            ->where($line['source'] === 'legacy' ? 'm.legacy_coa_id' : 'm.v11_coa_id', $ids[0]);
        $bridges = $q->limit(2)->get(['m.status','m.is_active', 'c.code', 'c.name',
            'c.account_type','c.is_active as coa_active','c.is_postable','c.is_header']);
        if ($bridges->count() !== 1) { $issues[] = 'I06_CROSSWALK_NOT_UNIQUE:'.$role; return null; }
        $coa = $bridges->first();
        if ($coa->status !== 'APPROVED' || !$coa->is_active || !$coa->coa_active
            || !$coa->is_postable || $coa->is_header) $issues[] = 'I06_CANONICAL_ACCOUNT_NOT_APPROVED_ACTIVE_LEAF:'.$role;
        $code = (string) $coa->code; $type = (string) $coa->account_type;
        $valid = match ($role) {
            'SALARY_EXPENSE' => in_array($code, ['6010101','6010102','7010101'], true) && $type === 'EXPENSE',
            'BONUS_EXPENSE' => in_array($code, ['6010103','7010102'], true) && $type === 'EXPENSE',
            'SALARY_PAYABLE' => $code === '2030101' && $type === 'LIABILITY',
            'PPH21_PAYABLE' => $type === 'LIABILITY' && str_contains(mb_strtoupper((string) $coa->name), 'PPH 21'),
            'BPJS_EMPLOYEE_PAYABLE' => $type === 'LIABILITY' && str_contains(mb_strtoupper((string) $coa->name), 'BPJS'),
            'CASHBON_RECEIVABLE' => $type === 'ASSET' && str_starts_with($code, '104'),
            'OTHER_DEDUCTION_CLEARING' => in_array($type, ['ASSET','LIABILITY'], true),
            'BANK_PAYMENT' => $type === 'ASSET' && str_starts_with($code, '102'),
            'INVENTORY' => $type === 'ASSET' && str_starts_with($code, '105') && !str_starts_with($code, '10509'),
            'COGS_EXPENSE' => in_array($type, ['EXPENSE','COGS'], true) && str_starts_with($code, '50101'),
            'VARIANCE_LOSS', 'SPOIL_EXPENSE' => in_array($type, ['EXPENSE','COGS'], true) && str_starts_with($code, '50103'),
            'VARIANCE_GAIN' => in_array($type, ['EXPENSE','COGS','REVENUE'], true) && str_starts_with($code, '501'),
            'REVENUE_GENERAL', 'REVENUE_BAR', 'REVENUE_KITCHEN', 'REVENUE_SNACK', 'REVENUE_OTHER'
                => $type === 'REVENUE' && str_starts_with($code, '4'),
            default => false,
        };
        if (!$valid) $issues[] = 'CANONICAL_COA_ROLE_WRONG_PT_TYPE_OR_DETAIL:'.$role;
        if ($role === 'BONUS_EXPENSE' && $code === '6010103') $issues[] = 'BONUS_PRODUCTION_INCENTIVE_CLASSIFICATION_NEEDS_FINANCE_SIGNOFF';
        return ['code' => $code, 'name' => (string) $coa->name];
    }

    public static function line(string $role, int $debit, int $credit, string $coaKey = '', string $source = 'v11'): array
    {
        return ['role' => $role, 'debit_cents' => $debit, 'credit_cents' => $credit,
            'coa_key' => $coaKey, 'source' => $source];
    }
    public static function nonzero(array $line): bool { return $line['debit_cents'] !== 0 || $line['credit_cents'] !== 0; }

    public static function cents(mixed $value): int
    {
        $s = trim((string) $value);
        if (!preg_match('/^-?(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/D', $s)) {
            throw ValidationException::withMessages(['amount' => ['Nominal maksimal dua desimal, tanpa eksponen/float.']]);
        }
        $negative = str_starts_with($s, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($s, '-'), 2), 2, '');
        $cents = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        return $negative ? -$cents : $cents;
    }
    public static function money(int $cents): string
    {
        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'
            .str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }
}
