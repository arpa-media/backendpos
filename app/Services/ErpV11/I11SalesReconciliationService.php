<?php

namespace App\Services\ErpV11;

use App\Services\Finance\FinanceReconciliationSourceService;
use App\Services\Finance\FinanceF02MappingAccountRules;
use App\Services\Finance\FinanceGeneralPostingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * F06: one reconciliation -> one or two MARKING-scoped native V11 GP drafts.
 * No legacy CoA bridge, no GL writer and no automatic settlement posting.
 * Legacy reconciliation auto-post is intentionally blocked after I11 deployment.
 */
final class I11SalesReconciliationService
{
    private const TABLE = 'finance_v11_i11_sales_recon_links';

    public function __construct(
        private readonly FinanceGeneralPostingService $nativeGp,
        private readonly FinanceReconciliationSourceService $source,
    ) {}

    public function assertReady(): void
    {
        foreach ([self::TABLE, 'finance_reconciliations', 'finance_reconciliation_scope_summaries',
            'finance_reconciliation_payment_allocations', 'finance_v11_coa_mappings',
            'finance_v11_company_coas', 'finance_f03_gp_v11_draft_lines', 'finance_general_postings'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new InvalidArgumentException("I11 requires {$table}. Apply I08–I11 migrations in order.");
            }
        }
    }

    public function hasLinks(string $reconciliationId): bool
    {
        return Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->where('reconciliation_id', $reconciliationId)->exists();
    }

    public function assertMutable(string $reconciliationId): void
    {
        if ($this->hasLinks($reconciliationId)) {
            throw new InvalidArgumentException('Reconciliation sudah memiliki draft General Posting V11. Koreksi draft di General Posting; untuk membatalkan sebelum posted, hapus draft General Posting dahulu.');
        }
    }

    public function state(string $id): array
    {
        $this->assertReady();
        $links = DB::table(self::TABLE . ' as l')
            ->join('finance_general_postings as g', 'g.id', '=', 'l.general_posting_id')
            ->where('l.reconciliation_id', $id)->orderBy('l.marking')
            ->get(['l.id', 'l.marking', 'l.general_posting_id', 'l.posted_journal_id',
                'l.reconciliation_version', 'g.status as general_status', 'g.posting_no',
                'g.posting_version', 'g.amount', 'g.source_fingerprint'])
            ->map(fn ($r) => (array) $r)->all();
        return ['staged' => count($links) > 0, 'links' => $links,
            'all_posted' => count($links) > 0 && collect($links)->every(fn ($x) => $x['general_status'] === 'POSTED')];
    }

    public function preview(string $id): array
    {
        $this->assertReady();
        $r = $this->reconciliation($id);
        return ['reconciliation_id' => $id, 'reconciliation_no' => $r->reconciliation_no,
            'business_date' => $r->business_date, 'company_code' => $r->company_code,
            'scopes' => $this->prepareScopes($r, true)];
    }

    public function stage(string $id, string $journalDate, string $expectedUpdatedAt, ?string $actor): array
    {
        $this->assertReady();
        return DB::transaction(function () use ($id, $journalDate, $expectedUpdatedAt, $actor): array {
            $r = $this->reconciliation($id, true);
            if ((string) $r->updated_at !== $expectedUpdatedAt) {
                throw new InvalidArgumentException('Reconciliation berubah sejak popup dibuka. Muat ulang sebelum staging.');
            }
            if ($this->hasLinks($id)) return $this->state($id) + ['idempotent' => true];
            if (DB::table('finance_reconciliation_postings')->where('reconciliation_id', $id)->exists()) {
                throw new InvalidArgumentException('Reconciliation memiliki histori jurnal legacy. Tidak boleh dipost ulang lewat I11 tanpa migrasi histori yang diverifikasi.');
            }
            if ($journalDate < (string) $r->business_date) {
                throw new InvalidArgumentException('Tanggal jurnal tidak boleh mendahului business date outlet.');
            }
            $scopes = $this->prepareScopes($r, true);
            if ($scopes === []) throw new InvalidArgumentException('Tidak ada nilai penjualan yang layak dibuatkan draft.');
            foreach ($scopes as $scope) {
                $marking = $scope['marking'];
                $identity = 'ERP_F06_I11:RECON:'.$id.':'.$marking;
                $staged = $this->nativeGp->stageNativeV11System([
                    'company_code' => (string) $r->company_code,
                    'outlet_id' => (string) $r->outlet_id,
                    'source_code' => 'ERP11_PENJUALAN',
                    'source_key' => 'ERP11:'.$r->company_code.':'.$r->outlet_id.':PENJUALAN:'.hash('sha256', $identity),
                    'source_module' => 'PENJUALAN', 'source_identity' => $identity,
                    'business_date' => (string) $r->business_date,
                    'journal_date' => $journalDate,
                    'marking' => $marking,
                    'reference_no' => (string) $r->reconciliation_no,
                    'description' => 'Reconciliation Penjualan ' . $r->reconciliation_no . ' · ' . $marking,
                    'metadata' => ['f06_reconciliation' => ['id' => $id, 'marking' => $marking,
                        'source_revision' => $this->revisionHash($r), 'settlement_flow' => 'F07_H_PLUS_1_PENDING']],
                ], $scope['v11_lines'], $actor);
                if (($staged['status'] ?? '') !== 'DRAFT') throw new InvalidArgumentException('General Posting F03 tidak menghasilkan DRAFT.');
                DB::table(self::TABLE)->insert([
                    'id' => (string) Str::ulid(), 'reconciliation_id' => $id,
                    'general_posting_id' => (string) $staged['general_posting_id'],
                    'marking' => $marking, 'source_fingerprint' => (string) $r->source_fingerprint,
                    'source_revision' => $this->revisionHash($r), 'reconciliation_version' => 0,
                    'posted_journal_id' => null, 'posted_journal_no' => null,
                    'created_by_user_id' => $actor, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            return $this->state($id) + ['idempotent' => false];
        }, 3);
    }

    private function prepareScopes(object $r, bool $checkSource): array
    {
        if ($r->status !== 'DRAFT') throw new InvalidArgumentException('Hanya Reconciliation DRAFT dapat dikirim ke General Posting.');
        if (! (bool) $r->has_overhandle || ! $r->overhandle_report_id) {
            throw new InvalidArgumentException('Overhandle Report penutupan SPV (Report 4 / Closing) wajib tersedia.');
        }
        if ((int) $r->unresolved_payment_count !== 0) {
            throw new InvalidArgumentException('Actual semua payment method wajib diselesaikan dahulu.');
        }
        if (! in_array((string) $r->company_code, ['BKJB', 'MDMF'], true)) {
            throw new InvalidArgumentException('F03 DRAFT CoA V11 saat ini hanya mendukung BKJB/MDMF. Data PT lain tetap dapat dilihat, tetapi tidak dapat dibuatkan draft jurnal.');
        }
        // Verify source only on explicit preview/stage, not on report listing/detail (avoids hidden 15s refresh).
        if ($checkSource) {
            app(\App\Services\Finance\FinancePosFreshnessC03::class)->assertCurrent($r);
        }
        $summary = DB::table('finance_reconciliation_scope_summaries')
            ->where('reconciliation_id', $r->id)->orderBy('marking')->get();
        $scopes = [];
        foreach ($summary as $s) {
            $marking = (string) $s->marking;
            if (! in_array($marking, ['MARKING', 'UNMARKING'], true)) throw new InvalidArgumentException('Marking tidak valid.');
            $actual = self::cents($s->effective_actual_total);
            $discount = self::cents($s->discount_total);
            $tax = self::cents($s->tax_total);
            $round = self::cents($s->rounding_total, true);
            if ($actual === 0 && $discount === 0 && $tax === 0 && $round === 0) {
                if (self::cents($s->pos_total) !== 0) {
                    throw new InvalidArgumentException("{$marking}: POS memiliki transaksi tetapi Actual nol. Butuh koreksi atau pembatalan penjualan terverifikasi.");
                }
                continue;
            }
            $revenue = $actual + $discount - $tax - $round;
            if ($actual < 0 || $discount < 0 || $tax < 0 || $revenue < 0) {
                throw new InvalidArgumentException("{$marking}: actual, revenue, discount, dan tax harus >= 0. Koreksi hasil rekonsiliasi dahulu.");
            }
            $allocations = DB::table('finance_reconciliation_payment_allocations as a')
                ->join('finance_reconciliation_payments as p', 'p.id', '=', 'a.reconciliation_payment_id')
                ->where('a.reconciliation_id', $r->id)->where('a.marking', $marking)
                ->where('a.effective_actual_amount', '<>', 0)
                ->orderBy('p.sort_order')
                ->get(['p.payment_method_id', 'p.payment_method_name', 'a.effective_actual_amount', 'a.pos_amount']);
            $lines = []; $allocated = 0; $hasVariance = (self::cents($s->pos_total) !== $actual);
            foreach ($allocations as $a) {
                $amount = self::cents($a->effective_actual_amount);
                if ($amount <= 0) throw new InvalidArgumentException('Actual payment tidak boleh negatif pada jurnal penjualan.');
                $allocated += $amount;
                $hasVariance = $hasVariance || $amount !== self::cents($a->pos_amount);
                if (! $a->payment_method_id) throw new InvalidArgumentException('Payment method tidak memiliki ID katalog; mapping piutang per outlet diperlukan.');
                $this->append($lines, $r, 'PAYMENT_RECEIVABLE', $amount, 0, 'Piutang penjualan · ' . $a->payment_method_name . ' · ' . $marking, (string) $a->payment_method_id);
            }
            if ($allocated !== $actual) throw new InvalidArgumentException("{$marking}: total alokasi payment tidak sama dengan actual. Refresh/Save Actual dahulu.");
            if ($hasVariance && mb_strlen(trim((string) ($r->note ?? ''))) < 10) {
                throw new InvalidArgumentException('Selisih POS vs actual wajib diberi alasan minimal 10 karakter pada Catatan Reconciliation.');
            }
            $this->append($lines, $r, 'DISCOUNT', $discount, 0, 'Diskon penjualan · ' . $marking);
            if ($round < 0) $this->append($lines, $r, 'ROUNDING', -$round, 0, 'Rounding negatif · ' . $marking);
            $this->append($lines, $r, 'SALES_REVENUE', 0, $revenue, 'Pendapatan penjualan final · ' . $marking);
            $this->append($lines, $r, 'OUTPUT_TAX', 0, $tax, 'Pajak keluaran · ' . $marking);
            if ($round > 0) $this->append($lines, $r, 'ROUNDING', 0, $round, 'Rounding positif · ' . $marking);
            if (count($lines) < 2 || count($lines) > 100) throw new InvalidArgumentException("{$marking}: jumlah baris jurnal harus 2–100.");
            $checked = $this->prepareNativeV11Preview((string) $r->company_code, $lines);
            $scopes[] = [
                'marking' => $marking,
                'v11_lines' => $lines,
                'journal' => ['template' => ['code' => 'ERP-V11-I11'],
                    'lines' => $checked['lines'],
                    'total_debit' => $checked['total_debit'], 'total_credit' => $checked['total_credit'], 'balanced' => true],
                'totals' => ['actual' => self::money($actual), 'revenue' => self::money($revenue), 'discount' => self::money($discount), 'tax' => self::money($tax), 'rounding' => self::money($round)],
            ];
        }
        return $scopes;
    }

    private function append(array &$lines, object $r, string $role, int $debit, int $credit, string $description, ?string $payment = null): void
    {
        if ($debit === 0 && $credit === 0) return;
        $key = I09CompanyCoaMappingService::mappingKey((string) $r->company_code, (string) $r->outlet_id, $payment, $role);
        $map = DB::table('finance_v11_coa_mappings as m')
            ->join('finance_v11_company_coas as c', 'c.id', '=', 'm.coa_id')
            ->where('m.mapping_key', $key)->where('m.company_code', $r->company_code)
            ->where('m.mapping_type', $role)->where('m.outlet_id', $r->outlet_id)
            ->where('m.is_active', true)->where('c.company_code', $r->company_code)
            ->where('c.is_active', true)->where('c.is_postable', true)->where('c.is_header', false)
            ->first(['c.id as coa_id', 'c.name', 'c.account_type', 'c.normal_balance']);
        if (! $map || ! in_array((string) $map->normal_balance, ['DEBIT','CREDIT'], true)
            || ! FinanceF02MappingAccountRules::allows($role, (string) $map->account_type, (string) $map->name)) {
            throw new InvalidArgumentException("Mapping CoA V11 {$role}" . ($payment ? ' untuk payment method ' . $payment : '') . ' belum aktif atau tidak sesuai kategori akun. Lengkapi Mapping CoA.');
        }
        $lines[] = ['v11_coa_id' => (string) $map->coa_id, 'debit' => self::money($debit),
            'credit' => self::money($credit), 'description' => $description];
    }

    /** Preview checks the actual PT CoA, while F03 freezes it again under one ACID transaction on stage. */
    private function prepareNativeV11Preview(string $company, array $lines): array
    {
        if (count($lines) < 2 || count($lines) > 100) throw new InvalidArgumentException('Baris jurnal harus 2–100.');
        $ids = array_values(array_unique(array_column($lines, 'v11_coa_id')));
        $accounts = DB::table('finance_v11_company_coas')->where('company_code', $company)
            ->whereIn('id', $ids)->where('is_active', true)->where('is_postable', true)
            ->where('is_header', false)->get(['id','code','name','normal_balance'])->keyBy('id');
        $debit = 0; $credit = 0; $preview = [];
        foreach ($lines as $line) {
            $account = $accounts->get($line['v11_coa_id']);
            if (!$account || !in_array((string) $account->normal_balance, ['DEBIT','CREDIT'], true)) {
                throw new InvalidArgumentException('Akun V11 sudah tidak aktif/postable, atau salah PT.');
            }
            $d = self::cents($line['debit']); $c = self::cents($line['credit']);
            if (($d === 0 && $c === 0) || ($d !== 0 && $c !== 0)) throw new InvalidArgumentException('Baris harus debit ATAU kredit.');
            $debit += $d; $credit += $c;
            $preview[] = ['account_code' => (string) $account->code, 'account_name' => (string) $account->name,
                'debit' => $line['debit'], 'credit' => $line['credit'], 'description' => $line['description']];
        }
        if ($debit <= 0 || $debit !== $credit) throw new InvalidArgumentException('Jurnal reconciliation tidak seimbang.');
        return ['lines' => $preview, 'total_debit' => self::money($debit), 'total_credit' => self::money($credit)];
    }

    public static function cents(mixed $value, bool $signed = false): int
    {
        $s = trim((string) $value);
        if (! preg_match('/^(-?)(\d{1,15})(?:\.(\d{1,2}))?$/', $s, $m)) {
            throw new InvalidArgumentException('Nominal tidak valid atau memiliki lebih dari dua desimal.');
        }
        if ($m[1] === '-' && ! $signed) throw new InvalidArgumentException('Nominal tidak boleh negatif.');
        return ($m[1] === '-' ? -1 : 1) * ((int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0'));
    }

    public static function money(int $cents): string
    {
        return ($cents < 0 ? '-' : '') . intdiv(abs($cents), 100) . '.' . str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    private function revisionHash(object $r): string
    {
        $rows = DB::table('finance_reconciliation_payments')->where('reconciliation_id', $r->id)
            ->orderBy('id')->get(['id', 'effective_actual_amount', 'actual_override_amount', 'note']);
        $scopes = DB::table('finance_reconciliation_scope_summaries')->where('reconciliation_id', $r->id)
            ->orderBy('marking')->get(['marking', 'effective_actual_total', 'discount_total', 'tax_total', 'rounding_total']);
        return hash('sha256', json_encode([$r->source_fingerprint, (string)$r->note, $rows, $scopes], JSON_UNESCAPED_UNICODE));
    }

    /** Called while the General Posting transaction is open, before writing to GL. */
    public function beforeGeneralPost(object $g): void
    {
        if ((string) $g->source_code !== 'ERP11_PENJUALAN') return;
        if (!$this->hasGeneralLink((string) $g->id)) throw new InvalidArgumentException('C03: GP penjualan tanpa lineage I11.');
        $link = DB::table(self::TABLE)->where('general_posting_id', $g->id)->lockForUpdate()->first();
        $r = $this->reconciliation((string) $link->reconciliation_id, true);
        if (! in_array((string) $r->status, ['DRAFT', 'POSTED'], true)
            || (string) $r->outlet_id !== (string) $g->outlet_id
            || (string) $r->company_code !== (string) $g->company_code
            || (string) $r->business_date !== (string) $g->business_date
            || (string) $link->marking !== (string) $g->marking
            || ! hash_equals((string) $link->source_fingerprint, (string) $r->source_fingerprint)
            || ! hash_equals((string) $link->source_revision, $this->revisionHash($r))) {
            throw new InvalidArgumentException('Reconciliation berubah sejak jurnal dibuat. Reversal dan audit diperlukan sebelum posting.');
        }
        if (DB::table('finance_reconciliation_postings')->where('reconciliation_id', $r->id)
            ->whereNull('reversal_journal_id')->where('marking', $g->marking)->exists()) {
            throw new InvalidArgumentException('Jurnal Reconciliation aktif pada marking tersebut sudah ada.');
        }
        app(\App\Services\Finance\FinancePosFreshnessC03::class)->assertCurrent($r);
        // Finance may edit DRAFT lines, but the payment-method receivable must still
        // reconcile with approved Actual. Never allow edits to silently break H+1 settlement.
        $this->assertReceivableContract($g, $r, (string) $link->marking);
    }

    private function assertReceivableContract(object $g, object $r, string $marking): void
    {
        $expected = [];
        $allocations = DB::table('finance_reconciliation_payment_allocations as a')
            ->join('finance_reconciliation_payments as p', 'p.id', '=', 'a.reconciliation_payment_id')
            ->where('a.reconciliation_id', $r->id)->where('a.marking', $marking)
            ->where('a.effective_actual_amount', '<>', 0)
            ->get(['p.payment_method_id', 'a.effective_actual_amount']);
        foreach ($allocations as $a) {
            if (! $a->payment_method_id) throw new InvalidArgumentException('Payment method tanpa ID tidak dapat diselesaikan.');
            $key = I09CompanyCoaMappingService::mappingKey((string) $r->company_code, (string) $r->outlet_id,
                (string) $a->payment_method_id, 'PAYMENT_RECEIVABLE');
            $bridge = DB::table('finance_v11_coa_mappings as m')
                ->join('finance_v11_company_coas as c', 'c.id', '=', 'm.coa_id')
                ->join('finance_v11_i10_coa_gl_bridges as b', 'b.v11_coa_id', '=', 'c.id')
                ->join('finance_chart_of_accounts as gl', 'gl.id', '=', 'b.legacy_coa_id')
                ->where('m.mapping_key', $key)->where('m.mapping_type', 'PAYMENT_RECEIVABLE')
                ->where('m.company_code', $r->company_code)
                ->where('m.outlet_id', $r->outlet_id)
                ->where('m.payment_method_id', $a->payment_method_id)
                ->where('m.is_active', true)
                ->where('c.company_code', $r->company_code)
                ->where('c.is_active', true)->where('c.is_postable', true)->where('c.is_header', false)
                ->where('b.company_code', $r->company_code)->where('b.is_active', true)
                ->where('gl.is_active', true)->where('gl.is_postable', true)
                ->whereColumn('c.code', 'gl.code')
                ->first(['b.legacy_coa_id']);
            if (! $bridge) throw new InvalidArgumentException('Mapping receivable PT/payment atau crosswalk berubah. Periksa I09/I10.');
            $account = (string) $bridge->legacy_coa_id;
            $expected[$account] = ($expected[$account] ?? 0) + self::cents($a->effective_actual_amount);
        }
        $meta = json_decode((string) $g->metadata, true);
        $snapshotLines = (array) ($meta['snapshot_lines'] ?? []);
        if (! $snapshotLines) throw new InvalidArgumentException('Snapshot jurnal GP tidak tersedia.');
        $actual = array_fill_keys(array_keys($expected), 0);
        foreach ($snapshotLines as $line) {
            $account = (string) ($line['account_id'] ?? '');
            if (array_key_exists($account, $actual)) {
                $actual[$account] += self::cents($line['debit'] ?? 0) - self::cents($line['credit'] ?? 0);
            }
        }
        if ($actual !== $expected) {
            throw new InvalidArgumentException('Nilai piutang per payment method pada Draft GP berbeda dari Actual Reconciliation. Sesuaikan jurnal tanpa mengubah total piutang yang diakui.');
        }
    }

    /** Called after the GL journal is written inside the SAME DB transaction. */
    public function afterGeneralPost(object $g, string $journalId, string $journalNo, ?string $actor): void
    {
        if ((string) $g->source_code !== 'ERP11_PENJUALAN' || ! $this->hasGeneralLink((string) $g->id)) return;
        $link = DB::table(self::TABLE)->where('general_posting_id', $g->id)->lockForUpdate()->first();
        $r = $this->reconciliation((string) $link->reconciliation_id, true);
        $siblings = DB::table(self::TABLE)->where('reconciliation_id', $r->id)->lockForUpdate()->get();
        $maxVersion = (int) DB::table('finance_reconciliation_postings')->where('reconciliation_id', $r->id)->max('posting_version');
        $otherCurrent = $siblings->first(fn ($s) => (string) $s->id !== (string) $link->id && $s->posted_journal_id && (int) $s->reconciliation_version === $maxVersion);
        $previousOwn = (int) $link->reconciliation_version;
        $version = ($otherCurrent && $previousOwn < $maxVersion) ? $maxVersion : ($previousOwn > 0 ? $maxVersion + 1 : max(1, $maxVersion));
        $version = max(1, $version);
        DB::table('finance_reconciliation_postings')->insert([
            'id' => (string) Str::ulid(), 'reconciliation_id' => $r->id,
            'posting_version' => $version, 'marking' => (string) $link->marking,
            'journal_entry_id' => $journalId, 'journal_no' => $journalNo,
            'reversal_journal_id' => null, 'reversal_journal_no' => null,
            'posted_at' => now(), 'reversed_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table(self::TABLE)->where('id', $link->id)->update([
            'posted_journal_id' => $journalId, 'posted_journal_no' => $journalNo,
            'reconciliation_version' => $version, 'updated_at' => now(),
        ]);
        DB::table('finance_reconciliation_scope_summaries')->where('reconciliation_id', $r->id)
            ->where('marking', $link->marking)->update(['journal_entry_id' => $journalId, 'journal_no' => $journalNo, 'updated_at' => now()]);
        $all = DB::table(self::TABLE)->where('reconciliation_id', $r->id)->get(['posted_journal_id','reconciliation_version']);
        if ($all->isNotEmpty() && $all->every(fn ($s) => $s->posted_journal_id !== null && (int) $s->reconciliation_version === $version)) {
            DB::table('finance_reconciliations')->where('id', $r->id)->update([
                'status' => 'POSTED', 'posting_version' => $version, 'posted_at' => now(),
                'posted_by_user_id' => $actor, 'updated_by_user_id' => $actor, 'updated_at' => now(),
            ]);
        }
    }

    public function beforeGeneralReopen(object $g, string $journalId): void
    {
        if ((string) $g->source_code !== 'ERP11_PENJUALAN' || ! $this->hasGeneralLink((string) $g->id)) return;
        if (Schema::hasTable('finance_settlement_sources') && Schema::hasTable('finance_settlements')) {
            $active = DB::table('finance_settlement_sources as s')
                ->join('finance_settlements as t', 't.settlement_source_id', '=', 's.id')
                ->where('s.source_journal_entry_id', $journalId)->whereIn('t.status', ['DRAFT','POSTED'])->exists();
            if ($active) throw new InvalidArgumentException('Settlement aktif harus direversal sebelum jurnal penjualan dapat di-unpost.');
        }
    }

    public function afterGeneralReopen(object $g, string $journalId, string $reverseId, string $reverseNo): void
    {
        if ((string) $g->source_code !== 'ERP11_PENJUALAN' || ! $this->hasGeneralLink((string) $g->id)) return;
        $link = DB::table(self::TABLE)->where('general_posting_id', $g->id)->lockForUpdate()->first();
        $r = $this->reconciliation((string) $link->reconciliation_id, true);
        DB::table('finance_reconciliation_postings')->where('reconciliation_id', $r->id)
            ->where('journal_entry_id', $journalId)->update([
                'reversal_journal_id' => $reverseId, 'reversal_journal_no' => $reverseNo,
                'reversed_at' => now(), 'updated_at' => now(),
            ]);
        DB::table(self::TABLE)->where('id', $link->id)->update([
            'posted_journal_id' => null, 'posted_journal_no' => null, 'updated_at' => now(),
        ]);
        DB::table('finance_reconciliation_scope_summaries')->where('reconciliation_id', $r->id)
            ->where('marking', $link->marking)->update(['journal_entry_id' => null, 'journal_no' => null, 'updated_at' => now()]);
        DB::table('finance_reconciliations')->where('id', $r->id)->update([
            'status' => 'DRAFT', 'posted_at' => null, 'posted_by_user_id' => null, 'updated_at' => now(),
        ]);
    }

    public function beforeGeneralDelete(object $g): void
    {
        if ((string) $g->source_code !== 'ERP11_PENJUALAN' || ! $this->hasGeneralLink((string) $g->id)) return;
        $link = DB::table(self::TABLE)->where('general_posting_id', $g->id)->lockForUpdate()->first();
        if (DB::table('finance_reconciliation_postings')->where('reconciliation_id', $link->reconciliation_id)->exists()) {
            throw new InvalidArgumentException('Reconciliation pernah POSTED. Histori wajib dipertahankan, draft tidak dapat dihapus.');
        }
        DB::table(self::TABLE)->where('id', $link->id)->delete();
    }

    private function hasGeneralLink(string $id): bool
    {
        return Schema::hasTable(self::TABLE) && DB::table(self::TABLE)->where('general_posting_id', $id)->exists();
    }

    private function reconciliation(string $id, bool $lock = false): object
    {
        $query = DB::table('finance_reconciliations')->where('id', $id);
        if ($lock) $query->lockForUpdate();
        $row = $query->first();
        if (! $row) throw new InvalidArgumentException('Reconciliation tidak ditemukan.');
        return $row;
    }
}
