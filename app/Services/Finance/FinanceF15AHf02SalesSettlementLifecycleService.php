<?php

namespace App\Services\Finance;

use App\Services\ErpV11\I09CompanyCoaMappingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Local-only I11/I12 PT callback. All PT IDs live in the typed HF03 sidecar.
 * Legacy journal FK columns and finance_reconciliation_postings are untouched.
 * Called by the F03-HF06 writer INSIDE its existing atomic PT transaction.
 */
final class FinanceF15AHf02SalesSettlementLifecycleService
{
    private const SIDECAR = 'finance_f03_hf03_pt_domain_journal_refs';
    private const I11 = 'finance_v11_i11_sales_recon_links';
    private const I12 = 'finance_v11_i12_settlements';
    private const ALLOC = 'finance_f07_settlement_draft_allocations';

    public function enabled(): bool
    {
        return config('finance_f15a_hf02.sales_settlement_enabled', false) === true
            && app(FinanceF15ALocalGpWriterService::class)->isActive();
    }

    public function preview(object $gp, array $domain, string $action): array
    {
        if (!$this->enabled()) throw new LogicException('HF02 Sales/Settlement hanya untuk pilot lokal dengan opt-in tersendiri.');
        if (!in_array($action, ['post', 'reverse'], true)) throw new InvalidArgumentException('Action callback tidak dikenal.');
        $sources = $domain['domain_sources'] ?? [];
        if (count($sources) !== 1 || !in_array($sources[0]['module'], ['I11','I12'], true)
            || !$sources[0]['company_verified'] || $sources[0]['legacy_posted_journal_id'] !== null
            || $sources[0]['legacy_reversal_journal_id'] !== null) {
            throw new LogicException('HF02 memerlukan satu sumber I11/I12 tanpa legacy FK/duplikasi PT.');
        }
        $source = $sources[0];
        $meta = json_decode((string) $gp->metadata, true);
        $module = $source['module'];
        $expectedSource = $module === 'I11' ? 'ERP11_PENJUALAN' : 'ERP11_SETTLEMENT';
        $expectedModule = $module === 'I11' ? 'PENJUALAN' : 'SETTLEMENT';
        if ($gp->source_code !== $expectedSource || !is_array($meta)
            || ($meta['posting_mode'] ?? '') !== 'V11_NATIVE_SNAPSHOT'
            || ($meta['source_module'] ?? '') !== $expectedModule
            || !str_starts_with((string) $gp->source_key, 'ERP11:')) {
            throw new LogicException('GP bukan sumber native V11 I11/I12 yang diizinkan.');
        }
        if ($action === 'post' && ($gp->status !== 'DRAFT' || (int) $gp->posting_version !== 0)) {
            throw new LogicException('HF02 hanya mengizinkan POST pertama DRAFT.');
        }
        if ($action === 'reverse' && ($gp->status !== 'POSTED' || (int) $gp->posting_version !== 1)) {
            throw new LogicException('HF02 hanya mengizinkan reversal POST pertama.');
        }
        $evidence = $module === 'I11'
            ? $this->salesEvidence($gp, $source, $meta, $action)
            : $this->settlementEvidence($gp, $source, $meta, $action);
        if ($action === 'reverse') $this->assertActiveSidecar($gp, $source);
        return ['module' => $module, 'source_id' => $source['source_row_id'],
            'gp_fingerprint' => (string) $gp->source_fingerprint, 'action' => $action,
            'evidence' => $evidence];
    }

    private function salesEvidence(object $gp, array $source, array $meta, string $action): array
    {
        if ($source['source_table'] !== self::I11 || $source['status'] !== 'LINK_ONLY') {
            throw new LogicException('I11 harus berasal dari link native, tanpa kolom status legacy.');
        }
        $link = DB::table(self::I11)->where('id', $source['source_row_id'])
            ->where('general_posting_id', $gp->id)->first();
        $recon = $link ? DB::table('finance_reconciliations')->where('id', $link->reconciliation_id)->first() : null;
        $expected = $meta['f06_reconciliation'] ?? null;
        if (!$link || !$recon || !is_array($expected)
            || (string) ($expected['id'] ?? '') !== (string) $recon->id
            || (string) ($expected['marking'] ?? '') !== (string) $link->marking
            || (string) $link->marking !== (string) $gp->marking
            || (string) $recon->company_code !== (string) $gp->company_code
            || (string) $recon->outlet_id !== (string) $gp->outlet_id
            || (string) $recon->business_date !== (string) $gp->business_date
            || !hash_equals((string) $link->source_fingerprint, (string) $recon->source_fingerprint)
            || !hash_equals((string) $link->source_revision, (string) ($expected['source_revision'] ?? ''))
            || !hash_equals((string) $link->source_revision, $this->reconciliationRevision($recon))
            || $link->posted_journal_id !== null || $link->posted_journal_no !== null) {
            throw new LogicException('I11 source/marking/revision PT/outlet berubah atau sudah memakai jurnal legacy.');
        }
        if ($action === 'post') {
            if (!in_array((string) $recon->status, ['DRAFT','POSTED'], true)
                || (int) $link->reconciliation_version !== 0) {
                throw new LogicException('Reconciliation I11 tidak siap POST pertama.');
            }
            if (DB::table('finance_reconciliation_postings')->where('reconciliation_id', $recon->id)
                ->where('marking', $link->marking)->whereNull('reversal_journal_id')->exists()) {
                throw new LogicException('Sudah ada journal legacy aktif untuk marking ini.');
            }
            app(FinancePosFreshnessC03::class)->assertCurrent($recon);
            $this->assertSalesReceivables($gp, $link, $recon);
        } else {
            if ((int) $link->reconciliation_version !== 1) throw new LogicException('Reversal I11 memerlukan versi 1.');
            // A settlement DRAFT is already a reservation of this receivable.
            $hasSettlement = DB::table(self::ALLOC.' as x')
                ->join(self::I12.' as b', 'b.id', '=', 'x.settlement_id')
                ->where('x.source_general_posting_id', $gp->id)
                ->whereIn('b.status', ['DRAFT', 'POSTED'])->exists();
            if ($hasSettlement) throw new LogicException('I11 dipakai F07 DRAFT/POSTED; batalkan/retur settlement dahulu.');
        }
        return ['reconciliation_id' => (string) $recon->id, 'marking' => (string) $link->marking,
            'status' => (string) $recon->status, 'revision' => (string) $link->source_revision,
            'reconciliation_version' => (int) $link->reconciliation_version,
            'link_updated_at' => (string) $link->updated_at,
            'reconciliation_updated_at' => (string) $recon->updated_at];
    }

    private function settlementEvidence(object $gp, array $source, array $meta, string $action): array
    {
        if ($source['source_table'] !== self::I12) throw new LogicException('Source I12 bukan batch settlement.');
        $batch = DB::table(self::I12)->where('id', $source['source_row_id'])
            ->where('general_posting_id', $gp->id)->first();
        $expected = $meta['f07_settlement'] ?? null;
        if (!$batch || !is_array($expected) || (string) ($expected['id'] ?? '') !== (string) $batch->id
            || (string) $batch->company_code !== (string) $gp->company_code
            || (string) $batch->outlet_id !== (string) $gp->outlet_id
            || (string) $batch->marking !== (string) $gp->marking
            || (string) $batch->settlement_date !== (string) $gp->business_date
            || (string) $batch->settlement_date !== (string) $gp->journal_date
            || $batch->posted_journal_id !== null || $batch->reversal_journal_id !== null
            || $batch->status !== ($action === 'post' ? 'DRAFT' : 'POSTED')) {
            throw new LogicException('I12 batch, status atau sumber PT tidak cocok; legacy journal tidak boleh bercampur.');
        }
        if (!$batch->bank_reference && !$batch->attachment_path) {
            throw new LogicException('Settlement wajib ada bukti/referensi penerimaan bank.');
        }
        $gross = FinanceF07SettlementDraftService::cents((string) $batch->gross_amount);
        $bank = FinanceF07SettlementDraftService::cents((string) $batch->bank_amount, true);
        $mdr = FinanceF07SettlementDraftService::cents((string) $batch->mdr_amount, true);
        $admin = FinanceF07SettlementDraftService::cents((string) $batch->admin_amount, true);
        if ($gross !== $bank + $mdr + $admin) throw new LogicException('Settlement gross != bank + MDR + admin.');

        $items = DB::table(self::ALLOC)->where('settlement_id', $batch->id)->orderBy('id')->limit(41)->get();
        if ($items->isEmpty() || $items->count() > 40 || $items->count() !== (int) ($expected['source_count'] ?? -1)) {
            throw new LogicException('Lineage F07 allocation tidak lengkap.');
        }
        $sum = 0; $credited = []; $sourceGpIds = []; $freshRecons = [];
        foreach ($items as $item) {
            if ((string) $item->company_code !== (string) $batch->company_code) {
                throw new LogicException('Allocation settlement lintas PT.');
            }
            $s = DB::table('finance_general_postings')->where('id', $item->source_general_posting_id)->first();
            $link = DB::table(self::I11)->where('general_posting_id', $item->source_general_posting_id)->first();
            $allocation = DB::table('finance_reconciliation_payment_allocations as a')
                ->join('finance_reconciliation_payments as p', 'p.id', '=', 'a.reconciliation_payment_id')
                ->where('a.id', $item->reconciliation_allocation_id)
                ->first(['a.reconciliation_id','a.marking','a.effective_actual_amount','p.payment_method_id']);
            if (!$s || !$link || !$allocation || (string) $s->source_code !== 'ERP11_PENJUALAN'
                || $s->status !== 'POSTED' || (int) $s->posting_version !== 1
                || (string) $s->company_code !== (string) $batch->company_code
                || (string) $s->outlet_id !== (string) $batch->outlet_id
                || (string) $s->marking !== (string) $batch->marking
                || (string) $allocation->marking !== (string) $batch->marking
                || (string) $allocation->reconciliation_id !== (string) $link->reconciliation_id
                || (string) $allocation->payment_method_id !== (string) $batch->payment_method_id
                || !hash_equals((string) $item->source_fingerprint, (string) $s->source_fingerprint)
                || !hash_equals((string) $item->source_revision, (string) $link->source_revision)
                || $link->posted_journal_id !== null) {
                throw new LogicException('Settlement hanya dapat POST dari F06 piutang PT yang masih POSTED dan sama fingerprint.');
            }
            // Reversal must stay available even when the source has changed.
            if ($action === 'post' && !isset($freshRecons[$link->reconciliation_id])) {
                app(FinancePosFreshnessC03::class)->assertById((string)$link->reconciliation_id,
                    (string)$s->company_code,(string)$s->outlet_id,(string)$s->business_date,(string)$link->source_fingerprint);
                $freshRecons[$link->reconciliation_id] = true;
            }
            $sourceMeta = json_decode((string) $s->metadata, true) ?: [];
            if (!hash_equals((string) $item->source_snapshot_sha256, (string) ($sourceMeta['f03_snapshot_sha256'] ?? ''))) {
                throw new LogicException('Frozen sumber piutang F06 berubah.');
            }
            $active = DB::table(self::SIDECAR.' as d')
                ->join('finance_pt_journal_entries as j', function ($join) {
                    $join->on('j.id', '=', 'd.journal_entry_id')->on('j.company_code', '=', 'd.company_code');
                })
                ->where('d.company_code', $batch->company_code)
                ->where('d.general_posting_id', $s->id)->where('d.module', 'I11')
                ->where('d.source_row_id', $link->id)->where('d.posting_version', 1)
                ->where('d.status', 'POSTED')->whereNull('d.reversal_journal_id')
                ->where('j.status', 'POSTED')->whereNull('j.reversal_journal_id')->first(['d.id']);
            if (!$active) throw new LogicException('PT I11 source belum POSTED atau telah reversed. Settlement POST diblokir.');
            if (CarbonImmutable::parse((string) $batch->settlement_date)->lessThan(
                CarbonImmutable::parse((string) $s->business_date)->addDay())) {
                throw new LogicException('Settlement H+1 belum terpenuhi.');
            }
            $amount = FinanceF07SettlementDraftService::cents((string) $item->gross_amount);
            if ($amount > FinanceF07SettlementDraftService::cents((string) $allocation->effective_actual_amount)) {
                throw new LogicException('Settlement melebihi piutang sumber.');
            }
            $coa = DB::table('finance_v11_company_coas')->where('id', $item->receivable_coa_id)
                ->where('company_code', $batch->company_code)->where('is_postable', true)->first();
            if (!$coa || (string) $coa->account_type !== 'ASSET') {
                throw new LogicException('CoA piutang F07 harus akun aset transaksi dalam PT.');
            }
            $sum += $amount;
            $credited[$item->receivable_coa_id] = ($credited[$item->receivable_coa_id] ?? 0) + $amount;
            $sourceGpIds[] = (string) $s->id;
        }
        if ($sum !== $gross) throw new LogicException('Jumlah source piutang tidak sama dengan total batch.');
        $sourceGpIds = array_values(array_unique($sourceGpIds)); sort($sourceGpIds);
        $expectedIds = (array) ($expected['f06_source_gp_ids'] ?? []); sort($expectedIds);
        if ($sourceGpIds !== $expectedIds) throw new LogicException('Source GP IDs F07 berubah.');

        // Settlement contains no revenue lines. Its credits must discharge
        // exactly the frozen receivable CoAs in the allocation records.
        $lines = DB::table('finance_f03_gp_v11_draft_lines')->where('general_posting_id', $gp->id)->get();
        $actualCredits = []; $actualDebits = []; $debit = 0; $credit = 0;
        foreach ($lines as $line) {
            $accountType = strtoupper((string) $line->account_type);
            if (in_array($accountType, ['REVENUE','OTHER_INCOME'], true)) {
                throw new LogicException('F07 tidak boleh mengakui pendapatan penjualan kedua kali.');
            }
            $d = FinanceF07SettlementDraftService::cents((string) $line->debit, true);
            $c = FinanceF07SettlementDraftService::cents((string) $line->credit, true);
            if ($d > 0 && $c > 0) throw new LogicException('Satu baris jurnal tidak boleh debit dan kredit.');
            $debit += $d; $credit += $c;
            if ($d > 0) $actualDebits[$line->company_coa_id] = ($actualDebits[$line->company_coa_id] ?? 0) + $d;
            if ($c > 0) $actualCredits[$line->company_coa_id] = ($actualCredits[$line->company_coa_id] ?? 0) + $c;
        }
        ksort($actualCredits); ksort($credited);
        if ($actualCredits !== $credited || $debit !== $gross || $credit !== $gross) {
            throw new LogicException('Debit bank/beban dan kredit piutang F07 tidak sesuai batch/frozen lines.');
        }
        if ($action === 'post') {
            $expectedDebits = [];
            foreach (['PAYMENT_BANK' => $bank, 'PAYMENT_MDR_EXPENSE' => $mdr,
                'PAYMENT_ADMIN_FEE' => $admin] as $role => $amount) {
                if ($amount === 0) continue;
                $coaId = $this->mappedAccountId($batch, $role);
                $expectedDebits[$coaId] = ($expectedDebits[$coaId] ?? 0) + $amount;
            }
            ksort($actualDebits); ksort($expectedDebits);
            if ($actualDebits !== $expectedDebits) {
                throw new LogicException('Akun debit settlement tidak cocok dengan mapping BANK/MDR/ADMIN yang aktif.');
            }
        }
        return ['settlement_id' => (string) $batch->id, 'status' => (string) $batch->status,
            'allocation_count' => $items->count(), 'source_gp_ids' => $sourceGpIds,
            'gross_amount' => (string) $batch->gross_amount,
            'batch_updated_at' => (string) $batch->updated_at];
    }

    private function mappedAccountId(object $batch, string $role): string
    {
        $key = I09CompanyCoaMappingService::mappingKey((string) $batch->company_code,
            (string) $batch->outlet_id, (string) $batch->payment_method_id, $role);
        $record = DB::table('finance_v11_coa_mappings as m')
            ->join('finance_v11_company_coas as c', 'c.id', '=', 'm.coa_id')
            ->where('m.mapping_key', $key)->where('m.mapping_type', $role)
            ->where('m.company_code', $batch->company_code)->where('m.outlet_id', $batch->outlet_id)
            ->where('m.payment_method_id', $batch->payment_method_id)->where('m.is_active', true)
            ->where('c.company_code', $batch->company_code)->where('c.is_active', true)
            ->where('c.is_header', false)->where('c.is_postable', true)
            ->first(['c.id','c.name','c.account_type']);
        if (!$record || !FinanceF02MappingAccountRules::allows($role,
            (string) $record->account_type, (string) $record->name)) {
            throw new LogicException('Mapping settlement '.$role.' berubah atau tidak valid.');
        }
        return (string) $record->id;
    }

    private function assertSalesReceivables(object $gp, object $link, object $recon): void
    {
        $rows = DB::table('finance_reconciliation_payment_allocations as a')
            ->join('finance_reconciliation_payments as p', 'p.id', '=', 'a.reconciliation_payment_id')
            ->where('a.reconciliation_id', $recon->id)->where('a.marking', $link->marking)
            ->where('a.effective_actual_amount', '>', 0)->get(['a.effective_actual_amount','p.payment_method_id']);
        $expected = [];
        foreach ($rows as $row) {
            if (!$row->payment_method_id) throw new LogicException('Payment method I11 wajib memiliki ID.');
            $key = I09CompanyCoaMappingService::mappingKey((string) $gp->company_code,
                (string) $gp->outlet_id, (string) $row->payment_method_id, 'PAYMENT_RECEIVABLE');
            $coa = DB::table('finance_v11_coa_mappings as m')
                ->join('finance_v11_company_coas as c', 'c.id', '=', 'm.coa_id')
                ->where('m.mapping_key', $key)->where('m.mapping_type', 'PAYMENT_RECEIVABLE')
                ->where('m.company_code', $gp->company_code)->where('m.outlet_id', $gp->outlet_id)
                ->where('m.payment_method_id', $row->payment_method_id)->where('m.is_active', true)
                ->where('c.company_code', $gp->company_code)->where('c.is_active', true)
                ->where('c.is_postable', true)->where('c.is_header', false)
                ->first(['c.id','c.name','c.account_type']);
            if (!$coa || !FinanceF02MappingAccountRules::allows('PAYMENT_RECEIVABLE',
                (string) $coa->account_type, (string) $coa->name)) {
                throw new LogicException('Mapping piutang I11 tidak valid lagi.');
            }
            $expected[$coa->id] = ($expected[$coa->id] ?? 0)
                + FinanceF07SettlementDraftService::cents((string) $row->effective_actual_amount);
        }
        $lines = DB::table('finance_f03_gp_v11_draft_lines')->where('general_posting_id', $gp->id)->get();
        $actual = array_fill_keys(array_keys($expected), 0);
        foreach ($lines as $line) {
            if (array_key_exists((string) $line->company_coa_id, $actual)) {
                $actual[(string) $line->company_coa_id] +=
                    FinanceF07SettlementDraftService::cents((string) $line->debit, true)
                    - FinanceF07SettlementDraftService::cents((string) $line->credit, true);
            }
        }
        ksort($expected); ksort($actual);
        if ($expected !== $actual) throw new LogicException('Piutang frozen GP I11 berbeda dengan alokasi Actual.');
    }

    private function reconciliationRevision(object $r): string
    {
        $payments = DB::table('finance_reconciliation_payments')->where('reconciliation_id', $r->id)
            ->orderBy('id')->get(['id','effective_actual_amount','actual_override_amount','note']);
        $scopes = DB::table('finance_reconciliation_scope_summaries')->where('reconciliation_id', $r->id)
            ->orderBy('marking')->get(['marking','effective_actual_total','discount_total','tax_total','rounding_total']);
        return hash('sha256', json_encode([$r->source_fingerprint, (string) $r->note, $payments, $scopes], JSON_UNESCAPED_UNICODE));
    }

    private function assertActiveSidecar(object $gp, array $source): object
    {
        $row = DB::table(self::SIDECAR)->where('company_code', $gp->company_code)
            ->where('general_posting_id', $gp->id)->where('module', $source['module'])
            ->where('source_row_id', $source['source_row_id'])->where('posting_version', 1)
            ->where('status', 'POSTED')->whereNull('reversal_journal_id')->first();
        if (!$row) throw new LogicException('Reversal I11/I12 membutuhkan original sidecar PT POSTED.');
        return $row;
    }

    public function afterPost(object $gp, string $journalId): void
    {
        $this->assertTransaction();
        $source = $this->sourceForGp($gp, 'POSTED', $journalId);
        if ($source->module === 'I12') {
            $changed = DB::table(self::I12)->where('id', $source->source_row_id)
                ->where('general_posting_id', $gp->id)->where('status', 'DRAFT')
                ->whereNull('posted_journal_id')->whereNull('reversal_journal_id')
                ->update(['status' => 'POSTED', 'updated_at' => now()]);
            if ($changed !== 1) throw new LogicException('CAS POST batch I12 gagal. PT transaction rollback.');
            return;
        }
        $link = DB::table(self::I11)->where('id', $source->source_row_id)->first();
        if (!$link) throw new LogicException('I11 link hilang setelah PT POST.');
        $changed = DB::table(self::I11)->where('id', $link->id)->where('reconciliation_version', 0)
            ->whereNull('posted_journal_id')->update(['reconciliation_version' => 1, 'updated_at' => now()]);
        if ($changed !== 1) throw new LogicException('CAS POST reconciliation link I11 gagal.');
        $siblings = DB::table(self::I11)->where('reconciliation_id', $link->reconciliation_id)->get();
        $allPosted = $siblings->isNotEmpty() && $siblings->every(static function ($s) use ($gp): bool {
            return (int) $s->reconciliation_version === 1
                && DB::table(self::SIDECAR)->where('company_code', $gp->company_code)
                    ->where('general_posting_id', $s->general_posting_id)
                    ->where('posting_version', 1)->where('source_table', self::I11)
                    ->where('source_row_id', $s->id)->where('status', 'POSTED')
                    ->whereNull('reversal_journal_id')->exists();
        });
        if ($allPosted) {
            $changed = DB::table('finance_reconciliations')->where('id', $link->reconciliation_id)
                ->where('company_code', $gp->company_code)->where('status', 'DRAFT')
                ->update(['status' => 'POSTED', 'posting_version' => 1,
                    'posted_at' => now(), 'posted_by_user_id' => $gp->posted_by_user_id,
                    'updated_by_user_id' => $gp->posted_by_user_id, 'updated_at' => now()]);
            if ($changed !== 1) throw new LogicException('CAS reconciliation I11 completion gagal.');
        }
    }

    public function afterReverse(object $gp, string $originalId, string $reversalId): void
    {
        $this->assertTransaction();
        $sidecar = DB::table(self::SIDECAR)->where('company_code', $gp->company_code)
            ->where('general_posting_id', $gp->id)->where('posting_version', 1)
            ->where('journal_entry_id', $originalId)->where('status', 'POSTED')
            ->whereIn('module', ['I11', 'I12'])->whereNull('reversal_journal_id')
            ->lockForUpdate()->first();
        $reversal = DB::table('finance_pt_journal_entries')->where('id', $reversalId)
            ->where('company_code', $gp->company_code)->first(['status','reversal_of_journal_id']);
        if (!$sidecar || !$reversal || $reversal->status !== 'POSTED'
            || $reversal->reversal_of_journal_id !== $originalId) {
            throw new LogicException('Reversal PT I11/I12 atau original sidecar tidak sah.');
        }
        $changed = DB::table(self::SIDECAR)->where('id', $sidecar->id)
            ->where('status', 'POSTED')->whereNull('reversal_journal_id')
            ->update(['status' => 'REVERSED', 'reversal_journal_id' => $reversalId,
                'reversed_at' => now(), 'updated_at' => now()]);
        if ($changed !== 1) throw new LogicException('CAS reversal sidecar I11/I12 gagal.');
        if ($sidecar->module === 'I12') {
            $changed = DB::table(self::I12)->where('id', $sidecar->source_row_id)
                ->where('general_posting_id', $gp->id)->where('status', 'POSTED')
                ->whereNull('posted_journal_id')->whereNull('reversal_journal_id')
                ->update(['status' => 'REVERSED', 'updated_at' => now()]);
        } else {
            $link = DB::table(self::I11)->where('id', $sidecar->source_row_id)->first();
            if (!$link) throw new LogicException('I11 source link hilang pada reversal.');
            $changed = DB::table('finance_reconciliations')->where('id', $link->reconciliation_id)
                ->where('company_code', $gp->company_code)
                ->whereIn('status', ['DRAFT', 'POSTED'])
                ->update(['status' => 'DRAFT', 'posted_at' => null,
                    'posted_by_user_id' => null, 'updated_at' => now()]);
        }
        if ($changed !== 1) throw new LogicException('CAS reversal domain I11/I12 gagal.');
    }

    private function sourceForGp(object $gp, string $status, string $journalId): object
    {
        $source = DB::table(self::SIDECAR)->where('company_code', $gp->company_code)
            ->where('general_posting_id', $gp->id)->where('posting_version', 1)
            ->where('status', $status)->where('journal_entry_id', $journalId)
            ->whereIn('module', ['I11','I12'])->first();
        if (!$source) throw new LogicException('Sidecar original PT untuk I11/I12 tidak ditemukan.');
        return $source;
    }

    private function assertTransaction(): void
    {
        if (DB::connection()->transactionLevel() < 1) {
            throw new LogicException('HF02 callback wajib berada dalam transaksi writer PT yang sama.');
        }
    }
}
