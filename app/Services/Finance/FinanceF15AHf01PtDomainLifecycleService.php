<?php

namespace App\Services\Finance;

use App\Services\ErpV11\I18PettyCashPostingService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * F15-A-HF01: the first certified-shape local domain callback (I18).
 * PT journal IDs are stored ONLY in HF03's PT FK sidecar, never in the
 * legacy journal FK columns of domain records.
 *
 * I11-I17 intentionally remain unsupported until their upstream/downstream
 * consumers and accounting state transitions are migrated in later patches.
 */
final class FinanceF15AHf01PtDomainLifecycleService
{
    private const TABLE = 'finance_f03_hf03_pt_domain_journal_refs';
    private const EVENTS = 'finance_v11_i18_events';

    public function enabled(): bool
    {
        return config('finance_f15a_hf01.petty_cash_enabled', false) === true
            && app(FinanceF15ALocalGpWriterService::class)->isActive();
    }

    /** Read-only, deterministic source/evidence check for the HF06 plan SHA. */
    public function preview(object $gp, array $domain, string $action): array
    {
        if (!$this->enabled()) throw new LogicException('F15-A-HF01 I18 callback opt-in belum aktif pada database lokal.');
        if (!in_array($action, ['post','reverse'], true)) throw new InvalidArgumentException('Tindakan callback tidak dikenal.');
        if (strtoupper((string) $gp->source_code) !== 'ERP11_PETTY_CASH') {
            throw new InvalidArgumentException('HF01 domain lane hanya untuk I18 Petty Cash V11 native.');
        }
        $meta = json_decode((string) $gp->metadata, true);
        if (!is_array($meta) || ($meta['posting_mode'] ?? '') !== 'V11_NATIVE_SNAPSHOT'
            || ($meta['source_module'] ?? '') !== 'PETTY_CASH'
            || !str_starts_with((string) $gp->source_key, 'ERP11:')) {
            throw new LogicException('HF01 membutuhkan frozen native V11 I18.');
        }
        $sources = $domain['domain_sources'];
        if (count($sources) !== 1 || $sources[0]['module'] !== 'I18'
            || $sources[0]['source_table'] !== self::EVENTS
            || !$sources[0]['company_verified']
            || $sources[0]['legacy_posted_journal_id'] !== null
            || $sources[0]['legacy_reversal_journal_id'] !== null) {
            throw new LogicException('I18 harus memiliki tepat satu sumber tanpa referensi jurnal legacy.');
        }
        $source = $sources[0];
        $expectedStatus = $action === 'post' ? 'DRAFT' : 'POSTED';
        if ($source['status'] !== $expectedStatus) throw new LogicException('Status domain I18 bukan '.$expectedStatus.'.');
        $event = DB::table(self::EVENTS)->where('id', $source['source_row_id'])
            ->where('general_posting_id', $gp->id)->first();
        if (!$event || (string) $event->company_code !== (string) $gp->company_code
            || (string) $event->outlet_id !== (string) $gp->outlet_id
            || (string) $event->business_date !== (string) $gp->business_date
            || (string) $event->marking !== (string) $gp->marking
            || (string) $event->id !== (string) ($meta['i18_event_id'] ?? ($meta['metadata']['i18_event_id'] ?? ''))
            || !hash_equals((string) $event->source_fingerprint,
                (string) ($meta['source_fingerprint'] ?? ($meta['metadata']['source_fingerprint'] ?? '')))) {
            throw new LogicException('Identitas I18, PT/outlet/marking/tanggal atau hash sumber berubah.');
        }
        if ($action === 'post') {
            app(I18PettyCashPostingService::class)->assertNativePtSnapshotUnchanged($gp, $event);
            if ((int) $gp->posting_version !== 0 || $gp->status !== 'DRAFT') {
                throw new LogicException('HF01 hanya menerima POST pertama dari DRAFT.');
            }
        } else {
            if ((int) $gp->posting_version !== 1 || $gp->status !== 'POSTED') {
                throw new LogicException('HF01 hanya membalik POST pertama.');
            }
            $sidecar = DB::table(self::TABLE)->where('company_code', $gp->company_code)
                ->where('general_posting_id', $gp->id)->where('module', 'I18')
                ->where('posting_version', 1)->where('status', 'POSTED')->first();
            if (!$sidecar || (string) $sidecar->source_row_id !== (string) $event->id
                || $sidecar->reversal_journal_id !== null) {
                throw new LogicException('Reversal I18 membutuhkan link PT POSTED yang belum dibalik.');
            }
        }
        return ['module' => 'I18', 'source_row_id' => (string) $event->id,
            'status' => (string) $event->status,
            'source_fingerprint' => (string) $event->source_fingerprint,
            'evidence_sha256' => (string) $event->evidence_sha256,
            'gp_fingerprint' => (string) $gp->source_fingerprint,
            'event_updated_at' => (string) $event->updated_at];
    }

    public function afterPost(object $gp, string $journalId): void
    {
        $this->assertTransaction();
        $domain = app(FinanceF03Hf03PtDomainJournalAdapter::class)
            ->inspect((string) $gp->company_code, (string) $gp->id);
        $source = $domain['domain_sources'][0] ?? null;
        if (count($domain['domain_sources']) !== 1 || ($source['module'] ?? '') !== 'I18') {
            throw new LogicException('Sumber I18 hilang dalam transaksi POST.');
        }
        $link = DB::table(self::TABLE)->where('company_code', $gp->company_code)
            ->where('general_posting_id', $gp->id)->where('posting_version', 1)
            ->where('module', 'I18')->where('status', 'POSTED')->first();
        if (!$link || $link->journal_entry_id !== $journalId
            || $link->source_row_id !== $source['source_row_id']) {
            throw new LogicException('Link jurnal PT I18 tidak sama dengan transaksi GP.');
        }
        // IMPORTANT: posted_journal_id remains NULL: it is a legacy namespace.
        $affected = DB::table(self::EVENTS)->where('id', $source['source_row_id'])
            ->where('general_posting_id', $gp->id)->where('status', 'DRAFT')
            ->whereNull('posted_journal_id')->whereNull('reversal_journal_id')
            ->update(['status' => 'POSTED', 'updated_at' => now()]);
        if ($affected !== 1) throw new LogicException('CAS status domain I18 gagal; jurnal PT di-rollback.');
    }

    public function afterReverse(object $gp, string $originalId, string $reversalId): void
    {
        $this->assertTransaction();
        $link = DB::table(self::TABLE)->where('company_code', $gp->company_code)
            ->where('general_posting_id', $gp->id)->where('posting_version', 1)
            ->where('module', 'I18')->where('journal_entry_id', $originalId)
            ->where('status', 'POSTED')->whereNull('reversal_journal_id')->lockForUpdate()->first();
        if (!$link) throw new LogicException('Sidecar I18 original tidak tersedia untuk reversal.');
        $journal = DB::table('finance_pt_journal_entries')->where('company_code', $gp->company_code)
            ->where('id', $reversalId)->first(['status','reversal_of_journal_id']);
        if (!$journal || $journal->status !== 'POSTED'
            || $journal->reversal_of_journal_id !== $originalId) {
            throw new LogicException('Reversal PT tidak menunjuk original I18 yang tepat.');
        }
        $affected = DB::table(self::TABLE)->where('id', $link->id)->where('status', 'POSTED')
            ->whereNull('reversal_journal_id')->update(['status' => 'REVERSED',
                'reversal_journal_id' => $reversalId, 'reversed_at' => now(), 'updated_at' => now()]);
        if ($affected !== 1) throw new LogicException('CAS reversal sidecar I18 gagal.');
        // Never put a PT journal ULID in reversal_journal_id of I18 legacy domain.
        $affected = DB::table(self::EVENTS)->where('id', $link->source_row_id)
            ->where('general_posting_id', $gp->id)->where('status', 'POSTED')
            ->whereNull('posted_journal_id')->whereNull('reversal_journal_id')
            ->update(['status' => 'REVERSED', 'updated_at' => now()]);
        if ($affected !== 1) throw new LogicException('CAS reversal status domain I18 gagal.');
    }

    private function assertTransaction(): void
    {
        if (DB::connection()->transactionLevel() < 1) {
            throw new LogicException('HF01 callback wajib berada dalam transaksi jurnal atomik.');
        }
    }
}
