<?php

namespace App\Services\Finance;

use App\Services\ErpV11\I09CompanyCoaMappingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** H+1 settlement of F06 frozen A/R (DRAFT or verified PT POSTED); always creates GP DRAFT. */
final class FinanceF07SettlementDraftService
{
    private const BATCH = 'finance_v11_i12_settlements';
    private const ITEMS = 'finance_f07_settlement_draft_allocations';

    public function __construct(private readonly FinanceGeneralPostingService $gp) {}

    public function assertReady(): void
    {
        foreach ([self::BATCH, self::ITEMS, 'finance_v11_i12_settlement_allocations',
            'finance_v11_i11_sales_recon_links', 'finance_reconciliation_payment_allocations',
            'finance_f03_gp_v11_draft_lines', 'finance_v11_company_coas',
            'finance_v11_coa_mappings'] as $name) {
            if (!Schema::hasTable($name)) throw new InvalidArgumentException("F07 membutuhkan {$name}; jalankan migration F07 bila belum tersedia.");
        }
    }

    public static function cents(mixed $value, bool $allowZero = false): int
    {
        $text = trim((string) $value);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $text)) {
            throw new InvalidArgumentException('Nominal harus nonnegatif, maksimal dua desimal.');
        }
        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '');
        $cents = (int) $whole * 100 + (int) str_pad($fraction, 2, '0', STR_PAD_RIGHT);
        if (!$allowZero && $cents <= 0) throw new InvalidArgumentException('Nominal harus lebih besar dari nol.');
        return $cents;
    }

    public static function money(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** All Finance viewers can see every company. Stage is separately scoped in the controller. */
    private function candidateQuery()
    {
        return DB::table('finance_reconciliation_payment_allocations as a')
            ->join('finance_reconciliation_payments as p', 'p.id', '=', 'a.reconciliation_payment_id')
            ->join('finance_reconciliations as r', 'r.id', '=', 'a.reconciliation_id')
            ->leftJoin('outlets as o', 'o.id', '=', 'r.outlet_id')
            ->join('finance_v11_i11_sales_recon_links as l', function ($q): void {
                $q->on('l.reconciliation_id', '=', 'r.id')->on('l.marking', '=', 'a.marking');
            })
            ->join('finance_general_postings as g', 'g.id', '=', 'l.general_posting_id')
            ->whereIn('r.status', ['DRAFT','POSTED'])
            ->where('g.source_code', 'ERP11_PENJUALAN')
            ->where('g.metadata', 'like', '%"posting_mode":"V11_NATIVE_SNAPSHOT"%')
            ->whereNull('l.posted_journal_id')
            ->where(function ($q): void {
                // Draft settlement is allowed before Sales POST, but cannot be POSTED
                // until all contributing Sales journals are active in PT V11.
                $q->where(function ($draft): void {
                    $draft->where('g.status', 'DRAFT')->where('g.posting_version', 0)
                        ->where('l.reconciliation_version', 0);
                })->orWhere(function ($posted): void {
                    $posted->where('g.status', 'POSTED')->where('g.posting_version', 1)
                        ->where('l.reconciliation_version', 1)
                        ->whereExists(function ($sidecar): void {
                            $sidecar->selectRaw('1')
                                ->from('finance_f03_hf03_pt_domain_journal_refs as d')
                                ->join('finance_pt_journal_entries as j', function ($join): void {
                                    $join->on('j.id', '=', 'd.journal_entry_id')
                                        ->on('j.company_code', '=', 'd.company_code');
                                })
                                ->whereColumn('d.general_posting_id', 'g.id')
                                ->whereColumn('d.source_row_id', 'l.id')
                                ->whereColumn('d.company_code', 'g.company_code')
                                ->where('d.module', 'I11')->where('d.posting_version', 1)
                                ->where('d.status', 'POSTED')->whereNull('d.reversal_journal_id')
                                ->where('j.status', 'POSTED')->whereNull('j.reversal_journal_id');
                        });
                });
            })
            ->where('a.effective_actual_amount', '>', 0)
            ->whereNotNull('p.payment_method_id')
            ->whereColumn('g.company_code', 'r.company_code')
            ->whereColumn('g.outlet_id', 'r.outlet_id')
            ->whereColumn('g.business_date', 'r.business_date')
            ->whereColumn('g.marking', 'a.marking');
    }

    private function source(string $id, bool $lock): object
    {
        $q = $this->candidateQuery()->where('a.id', $id)
            ->select(['a.id as allocation_id', 'a.effective_actual_amount', 'a.marking',
                'p.payment_method_id', 'p.payment_method_name', 'r.id as reconciliation_id',
                'r.reconciliation_no', 'r.company_code', 'r.outlet_id', 'r.business_date',
                'r.source_fingerprint as reconciliation_fingerprint', 'g.id as source_gp_id',
                'g.source_fingerprint as gp_fingerprint', 'g.metadata as gp_metadata',
                'l.source_fingerprint as link_fingerprint', 'l.source_revision', 'g.status as gp_status']);
        if ($lock) $q->lockForUpdate();
        $row = $q->first();
        if (!$row) throw new InvalidArgumentException('Source F06 frozen DRAFT/PT POSTED tidak tersedia, berubah, atau sudah dibatalkan.');
        $meta = json_decode((string) $row->gp_metadata, true) ?: [];
        if (($meta['posting_mode'] ?? '') !== 'V11_NATIVE_SNAPSHOT'
            || !str_starts_with((string) ($meta['source_identity'] ?? ''), 'ERP_F06_I11:RECON:')
            || !preg_match('/^[a-f0-9]{64}$/', (string) ($meta['f03_snapshot_sha256'] ?? ''))
            || !hash_equals((string) $row->link_fingerprint, (string) $row->reconciliation_fingerprint)) {
            throw new InvalidArgumentException('Snapshot/lineage sumber Reconciliation F06 tidak cocok.');
        }
        $row->snapshot_sha256 = (string) $meta['f03_snapshot_sha256'];
        return $row;
    }

    private function reserved(string $allocationId): int
    {
        $f07 = DB::table(self::ITEMS.' as x')->join(self::BATCH.' as b', 'b.id', '=', 'x.settlement_id')
            ->where('x.reconciliation_allocation_id', $allocationId)
            ->whereIn('b.status', ['DRAFT', 'POSTED'])->sum('x.gross_amount');
        $i12 = DB::table('finance_v11_i12_settlement_allocations as x')
            ->join(self::BATCH.' as b', 'b.id', '=', 'x.settlement_id')
            ->where('x.reconciliation_allocation_id', $allocationId)
            ->whereIn('b.status', ['DRAFT', 'POSTED'])->sum('x.gross_amount');
        // A legacy settlement linked to this source would risk double recovery.
        if (Schema::hasTable('finance_settlement_sources') && Schema::hasTable('finance_settlements')) {
            $legacy = DB::table('finance_settlement_sources as s')
                ->join('finance_settlements as t', 't.settlement_source_id', '=', 's.id')
                ->where('s.reconciliation_allocation_id', $allocationId)
                ->whereIn('t.status', ['DRAFT', 'POSTED'])->exists();
            if ($legacy) throw new InvalidArgumentException('Source mempunyai settlement legacy aktif; tidak boleh dibuat dobel.');
        }
        return self::cents((string) $f07, true) + self::cents((string) $i12, true);
    }

    public function sources(array $filters): array
    {
        $this->assertReady();
        $rows = $this->candidateQuery()
            ->when($filters['company_code'] ?? null, fn ($q, $v) => $q->where('r.company_code', $v))
            ->when($filters['outlet_id'] ?? null, fn ($q, $v) => $q->where('r.outlet_id', $v))
            ->when($filters['marking'] ?? null, fn ($q, $v) => $q->where('a.marking', $v))
            ->when($filters['date_from'] ?? null, fn ($q, $v) => $q->where('r.business_date', '>=', $v))
            ->when($filters['date_to'] ?? null, fn ($q, $v) => $q->where('r.business_date', '<=', $v))
            ->orderByDesc('r.business_date')->orderBy('a.id')->limit(200)
            ->get(['a.id as allocation_id', 'a.effective_actual_amount', 'a.marking',
                'p.payment_method_id', 'p.payment_method_name', 'r.reconciliation_no',
                'r.company_code', 'r.outlet_id', 'r.business_date', 'g.id as source_gp_id',
                'o.name as outlet_name', 'g.status as gp_status']);
        $ids = $rows->pluck('allocation_id')->all();
        $f07 = $ids ? DB::table(self::ITEMS.' as x')
            ->join(self::BATCH.' as b','b.id','=','x.settlement_id')
            ->whereIn('x.reconciliation_allocation_id', $ids)->whereIn('b.status',['DRAFT','POSTED'])
            ->groupBy('x.reconciliation_allocation_id')
            ->selectRaw('x.reconciliation_allocation_id, SUM(x.gross_amount) AS used')->get()
            ->keyBy('reconciliation_allocation_id') : collect();
        $i12 = $ids ? DB::table('finance_v11_i12_settlement_allocations as x')
            ->join(self::BATCH.' as b','b.id','=','x.settlement_id')
            ->whereIn('x.reconciliation_allocation_id', $ids)->whereIn('b.status',['DRAFT','POSTED'])
            ->groupBy('x.reconciliation_allocation_id')
            ->selectRaw('x.reconciliation_allocation_id, SUM(x.gross_amount) AS used')->get()
            ->keyBy('reconciliation_allocation_id') : collect();
        $legacy = $ids && Schema::hasTable('finance_settlement_sources') && Schema::hasTable('finance_settlements')
            ? DB::table('finance_settlement_sources as s')
                ->join('finance_settlements as t','t.settlement_source_id','=','s.id')
                ->whereIn('s.reconciliation_allocation_id', $ids)
                ->whereIn('t.status', ['DRAFT','POSTED'])->pluck('s.reconciliation_allocation_id')->all() : [];
        return $rows->map(function ($r) use ($f07, $i12, $legacy): array {
            $gross = self::cents((string) $r->effective_actual_amount);
            $reserved = in_array((string) $r->allocation_id, $legacy, true) ? $gross
                : self::cents((string) ($f07[$r->allocation_id]->used ?? '0'), true)
                    + self::cents((string) ($i12[$r->allocation_id]->used ?? '0'), true);
            return [...(array) $r, 'used_amount' => self::money($reserved),
                'available_amount' => self::money(max(0, $gross - $reserved)),
                'expected_settlement_date' => CarbonImmutable::parse($r->business_date)->addDay()->toDateString(),
                'source_status' => 'RECON_GP_'.strtoupper((string) $r->gp_status)];
        })->all();
    }

    private function mappedCoa(string $company, string $outlet, string $payment, string $role): string
    {
        $key = I09CompanyCoaMappingService::mappingKey($company, $outlet, $payment, $role);
        $account = DB::table('finance_v11_coa_mappings as m')
            ->join('finance_v11_company_coas as c', 'c.id', '=', 'm.coa_id')
            ->where('m.mapping_key', $key)->where('m.mapping_type', $role)
            ->where('m.company_code', $company)->where('m.outlet_id', $outlet)
            ->where('m.payment_method_id', $payment)->where('m.is_active', true)
            ->where('c.company_code', $company)->where('c.is_active', true)
            ->where('c.is_header', false)->where('c.is_postable', true)
            ->first(['c.id', 'c.name', 'c.account_type', 'c.normal_balance']);
        if (!$account || !in_array((string) $account->normal_balance, ['DEBIT','CREDIT'], true)
            || !FinanceF02MappingAccountRules::allows($role, (string) $account->account_type, (string) $account->name)) {
            throw new InvalidArgumentException("Mapping CoA V11 {$role} belum aktif/valid untuk {$company}, outlet dan payment method tersebut.");
        }
        return (string) $account->id;
    }

    /** Full AR parity across ALL payments sharing an account, not only the selected method. */
    private function assertFrozenReceivables(object $source): string
    {
        $rows = DB::table('finance_reconciliation_payment_allocations as a')
            ->join('finance_reconciliation_payments as p', 'p.id', '=', 'a.reconciliation_payment_id')
            ->where('a.reconciliation_id', $source->reconciliation_id)->where('a.marking', $source->marking)
            ->where('a.effective_actual_amount', '>', 0)
            ->get(['a.effective_actual_amount', 'p.payment_method_id']);
        $expected = [];
        foreach ($rows as $r) {
            if (!$r->payment_method_id) throw new InvalidArgumentException('Payment method sumber tidak punya ID.');
            $coa = $this->mappedCoa((string) $source->company_code, (string) $source->outlet_id,
                (string) $r->payment_method_id, 'PAYMENT_RECEIVABLE');
            $expected[$coa] = ($expected[$coa] ?? 0) + self::cents((string) $r->effective_actual_amount);
        }
        $lines = DB::table('finance_f03_gp_v11_draft_lines')
            ->where('general_posting_id', $source->source_gp_id)->orderBy('line_no')
            ->get(['company_coa_id', 'debit', 'credit', 'snapshot_sha256']);
        if ($lines->count() < 2 || $lines->count() > 100) throw new InvalidArgumentException('Frozen F03 source tidak lengkap.');
        $actual = array_fill_keys(array_keys($expected), 0);
        foreach ($lines as $line) {
            if (!hash_equals($source->snapshot_sha256, (string) $line->snapshot_sha256)) {
                throw new InvalidArgumentException('Frozen snapshot hash F06 tidak cocok.');
            }
            if (array_key_exists((string) $line->company_coa_id, $actual)) {
                $actual[(string) $line->company_coa_id] += self::cents((string) $line->debit, true)
                    - self::cents((string) $line->credit, true);
            }
        }
        ksort($expected); ksort($actual);
        if ($expected === [] || $expected !== $actual) {
            throw new InvalidArgumentException('Piutang per CoA dari F03 tidak sama dengan alokasi payment Rekonsiliasi.');
        }
        return $source->snapshot_sha256;
    }

    private function build(array $data, ?array $writeOutlets, bool $lock): array
    {
        $this->assertReady();
        $requested = $data['items'] ?? [];
        if (!is_array($requested) || count($requested) < 1 || count($requested) > 40) {
            throw new InvalidArgumentException('Pilih 1–40 alokasi piutang untuk settlement.');
        }
        $date = (string) ($data['settlement_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) throw new InvalidArgumentException('Tanggal settlement tidak valid.');
        $selected = []; $total = 0; $scope = null; $latest = ''; $ids = []; $freshRecons = [];
        usort($requested, fn ($a,$b) => strcmp((string) ($a['allocation_id'] ?? ''), (string) ($b['allocation_id'] ?? '')));
        foreach ($requested as $item) {
            $id = (string) ($item['allocation_id'] ?? '');
            if (in_array($id, $ids, true)) throw new InvalidArgumentException('Alokasi source duplikat.');
            $ids[] = $id;
            $s = $this->source($id, $lock);
            if ($writeOutlets !== null && !in_array((string) $s->outlet_id, $writeOutlets, true)) {
                throw new InvalidArgumentException('Outlet settlement tidak diizinkan untuk mutasi akun ini.');
            }
            if (!in_array((string) $s->company_code, ['BKJB', 'MDMF'], true)) {
                throw new InvalidArgumentException('F03 native DRAFT belum mendukung PT ini.');
            }
            if (!isset($freshRecons[$s->reconciliation_id])) {
                app(FinancePosFreshnessC03::class)->assertById((string)$s->reconciliation_id,(string)$s->company_code,(string)$s->outlet_id,(string)$s->business_date,(string)$s->link_fingerprint);
                $freshRecons[$s->reconciliation_id] = true;
            }
            $key = implode('|', [$s->company_code, $s->outlet_id, $s->payment_method_id, $s->marking]);
            if ($scope !== null && $scope !== $key) {
                throw new InvalidArgumentException('Satu batch hanya untuk satu PT, outlet, payment method dan marking.');
            }
            $scope = $key;
            // Calendar-day default H+1, no invented receipt and no legacy CoA bridge.
            $minDate = CarbonImmutable::parse((string) $s->business_date)->addDay()->toDateString();
            if ($date < $minDate) throw new InvalidArgumentException("Tanggal settlement lebih awal dari H+1 ({$minDate}).");
            $available = max(0, self::cents((string) $s->effective_actual_amount) - $this->reserved($id));
            $amount = self::cents((string) ($item['amount'] ?? ''));
            if ($amount > $available) throw new InvalidArgumentException('Nominal settlement melebihi piutang tersisa. Refresh sumber.');
            $this->assertFrozenReceivables($s);
            $coa = $this->mappedCoa((string) $s->company_code, (string) $s->outlet_id,
                (string) $s->payment_method_id, 'PAYMENT_RECEIVABLE');
            $selected[] = ['source' => $s, 'amount' => $amount, 'coa_id' => $coa];
            $total += $amount;
            if ($latest < (string) $s->business_date) $latest = (string) $s->business_date;
        }
        $s = $selected[0]['source'];
        $company = (string) $s->company_code; $outlet = (string) $s->outlet_id;
        $payment = (string) $s->payment_method_id;
        // ERP-FZ08:RULES-AND-BANK — mapping gives defaults, reviewer may override BANK only.
        $fz08 = app(Fz08BankSettlementRuleService::class);
        $rule = $fz08->find($company,$outlet,$payment,(string)$s->marking);
        $eligible = $latest;
        foreach ($selected as $one) {
            $start = CarbonImmutable::parse((string)$one['source']->business_date)
                ->addDays((int)($rule->settlement_days ?? 1))->toDateString();
            if ($date < $start) throw new InvalidArgumentException("Tanggal settlement harus minimal H+".($rule->settlement_days??1)." ({$start}).");
            if ($eligible < $start) $eligible = $start;
        }
        $defaultBank = $rule ? (string)$rule->bank_coa_id : $this->mappedCoa($company,$outlet,$payment,'PAYMENT_BANK');
        $overrideBank = trim((string)($data['bank_coa_id']??''));
        $bankCoa = $overrideBank !== '' ? $overrideBank : $defaultBank;
        if ($rule || $overrideBank !== '') $fz08->assertBank($company,$bankCoa);
        $mdr = isset($data['mdr_amount']) && $data['mdr_amount'] !== ''
            ? self::cents((string)$data['mdr_amount'], true)
            : (int)round($total*(float)($rule->mdr_rate??0)/100)
                + self::cents((string)($rule->mdr_fixed??'0'),true);
        $admin = isset($data['admin_amount']) && $data['admin_amount'] !== ''
            ? self::cents((string)$data['admin_amount'], true)
            : (int)round($total*(float)($rule->admin_rate??0)/100)
                + self::cents((string)($rule->admin_fixed??'0'),true);
        if ($mdr + $admin > $total) throw new InvalidArgumentException('MDR dan admin melebihi total piutang.');
        $bank = !isset($data['bank_amount']) || $data['bank_amount'] === ''
            ? $total - $mdr - $admin : self::cents((string) $data['bank_amount'], true);
        if ($bank + $mdr + $admin !== $total) {
            throw new InvalidArgumentException('Penerimaan bank + MDR + admin harus sama persis dengan piutang yang dilunasi.');
        }
        $lines = [];
        if ($bank > 0) $lines[] = ['v11_coa_id' => $bankCoa,
            'debit' => self::money($bank), 'credit' => '0.00', 'description' => 'Dana masuk bank · '.$s->payment_method_name];
        if ($mdr > 0) $lines[] = ['v11_coa_id' => $this->mappedCoa($company,$outlet,$payment,'PAYMENT_MDR_EXPENSE'),
            'debit' => self::money($mdr), 'credit' => '0.00', 'description' => 'Beban MDR · '.$s->payment_method_name];
        if ($admin > 0) $lines[] = ['v11_coa_id' => $this->mappedCoa($company,$outlet,$payment,'PAYMENT_ADMIN_FEE'),
            'debit' => self::money($admin), 'credit' => '0.00', 'description' => 'Beban admin · '.$s->payment_method_name];
        foreach ($selected as $one) {
            $lines[] = ['v11_coa_id' => $one['coa_id'], 'debit' => '0.00',
                'credit' => self::money($one['amount']), 'description' => 'Pelunasan piutang · '.$one['source']->reconciliation_no];
        }
        if (count($lines) < 2 || count($lines) > 100) throw new InvalidArgumentException('Jumlah baris GP Settlement harus 2–100.');
        return [
            'company_code' => $company, 'outlet_id' => $outlet, 'payment_method_id' => $payment,
            'payment_method_name' => (string) $s->payment_method_name,
            'marking' => (string) $s->marking, 'settlement_date' => $date,
            'latest_business_date' => $latest,
            // ERP-FZ08:PREVIEW-CONTEXT — bank selection and frozen mapping rule.
            'bank_coa_id' => $bankCoa,
            'bank_default_coa_id' => $defaultBank,
            'bank_selection' => $overrideBank !== '' && $overrideBank !== $defaultBank ? 'OVERRIDE' : 'MAPPING',
            'bank_rule_id' => $rule?->id,
            'eligible_from' => $eligible,
            'h_days' => (int)($rule->settlement_days ?? 1),
            'rule_snapshot' => [
                'mdr_rate' => (string)($rule->mdr_rate??'0'),
                'mdr_fixed' => (string)($rule->mdr_fixed??'0'),
                'admin_rate' => (string)($rule->admin_rate??'0'),
                'admin_fixed' => (string)($rule->admin_fixed??'0'),
            ],
            'gross_amount' => self::money($total), 'bank_amount' => self::money($bank),
            'mdr_amount' => self::money($mdr), 'admin_amount' => self::money($admin),
            'lines' => $lines, 'sources' => $selected, 'balanced' => true,
        ];
    }

    public function preview(array $input, array $allowed): array
    {
        $b = $this->build($input, $allowed, false);
        $accounts = DB::table('finance_v11_company_coas')
            ->where('company_code', $b['company_code'])
            ->whereIn('id', array_values(array_unique(array_column($b['lines'], 'v11_coa_id'))))
            ->get(['id','code','name','account_type'])->keyBy('id');
        $b['lines'] = array_map(static function (array $line) use ($accounts): array {
            $a = $accounts->get($line['v11_coa_id']);
            return $line + ['account_code' => (string) ($a->code ?? ''),
                'account_name' => (string) ($a->name ?? ''), 'account_type' => (string) ($a->account_type ?? '')];
        }, $b['lines']);
        return array_diff_key($b, ['sources' => true]) + [
            'source_count' => count($b['sources']),
            'bank_options' => app(Fz08BankSettlementRuleService::class)->bankOptions($b['company_code']),
        ];
    }

    public function stage(array $input, array $allowed, ?string $actor, ?string $attachment): array
    {
        if (!trim((string) ($input['bank_reference'] ?? '')) && !$attachment) {
            throw new InvalidArgumentException('Referensi mutasi bank atau bukti transfer wajib tersedia sebelum membuat draft pelunasan.');
        }
        return DB::transaction(function () use ($input, $allowed, $actor, $attachment): array {
            $b = $this->build($input, $allowed, true);
            $id = (string) Str::ulid();
            $reference = trim((string) ($input['bank_reference'] ?? '')) ?: null;
            DB::table(self::BATCH)->insert([
                'id' => $id, 'company_code' => $b['company_code'], 'outlet_id' => $b['outlet_id'],
                'payment_method_id' => $b['payment_method_id'], 'marking' => $b['marking'],
                'settlement_date' => $b['settlement_date'], 'latest_business_date' => $b['latest_business_date'],
                'status' => 'DRAFT', 'gross_amount' => $b['gross_amount'], 'bank_amount' => $b['bank_amount'],
                'mdr_amount' => $b['mdr_amount'], 'admin_amount' => $b['admin_amount'],
                'bank_reference' => $reference, 'attachment_path' => $attachment,
                'note' => trim((string) ($input['note'] ?? '')) ?: null,
                'created_by_user_id' => $actor, 'updated_by_user_id' => $actor,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            // ERP-FZ08:IMMUTABLE-BANK-EVIDENCE — preserve selection even if mapping changes.
            DB::table('finance_fz08_settlement_bank_evidence')->insert([
                'settlement_id'=>$id,'bank_coa_id'=>$b['bank_coa_id'],
                'rule_id'=>$b['bank_rule_id'],'eligible_from'=>$b['eligible_from'],
                'selection'=>$b['bank_selection'],
                'mdr_rate'=>$b['rule_snapshot']['mdr_rate'],
                'mdr_fixed'=>$b['rule_snapshot']['mdr_fixed'],
                'admin_rate'=>$b['rule_snapshot']['admin_rate'],
                'admin_fixed'=>$b['rule_snapshot']['admin_fixed'],
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            $identity = 'ERP_F07_I12:SETTLEMENT:'.$id;
            $staged = $this->gp->stageNativeV11System([
                'company_code' => $b['company_code'], 'outlet_id' => $b['outlet_id'],
                'source_code' => 'ERP11_SETTLEMENT', 'source_module' => 'SETTLEMENT',
                'source_identity' => $identity,
                'source_key' => 'ERP11:'.$b['company_code'].':'.$b['outlet_id'].':SETTLEMENT:'.hash('sha256', $identity),
                'business_date' => $b['settlement_date'], 'journal_date' => $b['settlement_date'],
                'marking' => $b['marking'], 'reference_no' => $reference ?: 'SET-'.$id,
                'description' => 'Pelunasan piutang H+1 '.$b['payment_method_name'].' · '.$b['marking'],
                'metadata' => ['f07_settlement' => ['id' => $id, 'source_count' => count($b['sources']),
                    'f06_source_gp_ids' => array_values(array_unique(array_map(
                        fn ($one) => (string) $one['source']->source_gp_id, $b['sources'])))]],
            ], $b['lines'], $actor);
            if (($staged['status'] ?? '') !== 'DRAFT') throw new InvalidArgumentException('General Posting F07 tidak berstatus DRAFT.');
            foreach ($b['sources'] as $one) {
                $s = $one['source'];
                DB::table(self::ITEMS)->insert([
                    'id' => (string) Str::ulid(), 'settlement_id' => $id,
                    'reconciliation_allocation_id' => (string) $s->allocation_id,
                    'source_general_posting_id' => (string) $s->source_gp_id,
                    'receivable_coa_id' => $one['coa_id'], 'company_code' => $b['company_code'],
                    'gross_amount' => self::money($one['amount']),
                    'source_fingerprint' => (string) $s->gp_fingerprint,
                    'source_snapshot_sha256' => (string) $s->snapshot_sha256,
                    'source_revision' => (string) $s->source_revision,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table(self::BATCH)->where('id', $id)->update([
                'general_posting_id' => (string) $staged['general_posting_id'], 'updated_at' => now(),
            ]);
            return ['id' => $id, 'general_posting_id' => (string) $staged['general_posting_id'],
                'status' => 'DRAFT', 'gross_amount' => $b['gross_amount'], 'bank_amount' => $b['bank_amount'],
                'database_writes' => 'DRAFT_ONLY', 'gl_posted' => false];
        }, 3);
    }

    public function batches(array $filters): array
    {
        $this->assertReady();
        return DB::table(self::BATCH.' as b')
            ->leftJoin('finance_general_postings as g', 'g.id', '=', 'b.general_posting_id')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from(self::ITEMS.' as x')
                ->whereColumn('x.settlement_id', 'b.id'))
            ->when($filters['company_code'] ?? null, fn ($q, $v) => $q->where('b.company_code', $v))
            ->when($filters['outlet_id'] ?? null, fn ($q, $v) => $q->where('b.outlet_id', $v))
            ->when($filters['date_from'] ?? null, fn ($q, $v) => $q->where('b.settlement_date', '>=', $v))
            ->when($filters['date_to'] ?? null, fn ($q, $v) => $q->where('b.settlement_date', '<=', $v))
            ->orderByDesc('b.created_at')->limit(100)
            ->get(['b.*', 'g.posting_no', 'g.status as general_status'])
            ->map(fn ($r) => (array) $r)->all();
    }

    public function details(string $id): array
    {
        $this->assertReady();
        $batch = DB::table(self::BATCH.' as b')->where('b.id', $id)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from(self::ITEMS.' as x')
                ->whereColumn('x.settlement_id', 'b.id'))->first(['b.*']);
        if (!$batch) throw new InvalidArgumentException('Settlement F07 tidak ditemukan.');
        return ['batch' => (array) $batch,
            'items' => DB::table(self::ITEMS)->where('settlement_id', $id)->get()->map(fn ($r) => (array) $r)->all()];
    }

    /** Protect the F06 source GP from deletion while a non-cancelled F07 batch uses it. */
    public function beforeGeneralDelete(object $g): void
    {
        if ((string) $g->source_code !== 'ERP11_PENJUALAN' || !Schema::hasTable(self::ITEMS)) return;
        $exists = DB::table(self::ITEMS.' as x')->join(self::BATCH.' as b', 'b.id', '=', 'x.settlement_id')
            ->where('x.source_general_posting_id', $g->id)
            ->whereIn('b.status', ['DRAFT', 'POSTED'])->exists();
        if ($exists) throw new InvalidArgumentException('GP Penjualan dipakai Settlement F07 aktif. Hapus draft settlement terlebih dahulu.');
    }
}
