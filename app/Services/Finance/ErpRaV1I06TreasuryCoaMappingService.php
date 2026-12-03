<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Services\PurchasingV2\FundRequestV2I11BankCoaCatalogService;
use App\Services\PurchasingV2\FundRequestV2I12BankGateService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ERP-RA-V1-I06: a strict, auditable maker-checker mapping contract.
 * An approval may create ONLY the one canonical BANK crosswalk needed by an
 * existing Treasury bank. Never edits account identity, GL or PO history.
 */
final class ErpRaV1I06TreasuryCoaMappingService
{
    private const MAP = 'erp_ra_v1_i06_treasury_bank_mappings';
    private const EVENTS = 'erp_ra_v1_i06_treasury_bank_mapping_events';
    private const LIMIT = 200;

    public function catalog(string $company, string $actorId): array
    {
        $this->assertTables();
        $coas = app(FundRequestV2I11BankCoaCatalogService::class)->forCompany($company);
        $rows = DB::table('finance_treasury_accounts as ta')
            ->leftJoin('finance_chart_of_accounts as legacy', 'legacy.id', '=', 'ta.finance_coa_id')
            ->where('ta.company_code', $company)->orderBy('ta.code')
            ->limit(self::LIMIT + 1)->get([
                'ta.id', 'ta.code', 'ta.name', 'ta.account_type', 'ta.is_active',
                'ta.bank_name', 'ta.account_number', 'ta.finance_coa_id',
                'legacy.code as legacy_code', 'legacy.is_active as legacy_active',
                'legacy.is_postable as legacy_postable', 'legacy.is_header as legacy_header',
                'legacy.account_type as legacy_type',
            ]);
        $partial = $rows->count() > self::LIMIT;
        $bankCounts = DB::table('finance_treasury_accounts')->where('company_code', $company)
            ->where('account_type', 'BANK')->where('is_active', true)
            ->selectRaw('finance_coa_id, COUNT(*) as total')->groupBy('finance_coa_id')
            ->pluck('total', 'finance_coa_id')->all();
        $accounts = [];
        foreach ($rows->take(self::LIMIT) as $row) {
            if ((string) $row->account_type !== 'BANK') continue;
            $digits = preg_replace('/\D/u', '', trim((string) $row->account_number)) ?? '';
            $identity = trim((string) $row->bank_name) !== ''
                && trim((string) $row->account_number) !== '';
            $eligible = (bool) $row->is_active && $identity
                && (bool) $row->legacy_active && (bool) $row->legacy_postable
                && !(bool) $row->legacy_header && (string) $row->legacy_type === 'ASSET'
                && (int) ($bankCounts[(string) $row->finance_coa_id] ?? 0) === 1;
            $accounts[] = [
                'id' => (string) $row->id, 'code' => (string) $row->code,
                'name' => (string) $row->name, 'bank_name' => (string) $row->bank_name,
                'account_masked' => $digits === '' ? null : '••••' . substr($digits, -4),
                'legacy_coa_code' => (string) ($row->legacy_code ?? ''),
                'eligible' => $eligible,
                'reason' => $eligible ? null : 'Rekening tidak aktif, identitas bank tidak lengkap, legacy CoA tidak postable ASSET atau Treasury ganda untuk CoA legacy.',
            ];
        }
        $mappings = DB::table(self::MAP)->where('company_code', $company)
            ->orderByDesc('updated_at')->limit(self::LIMIT + 1)->get();
        return [
            'company_code' => $company,
            'status' => $partial || $mappings->count() > self::LIMIT
                ? 'PARTIAL_REVIEW_REQUIRED' : (string) $coas['status'],
            'coa_source' => $coas['source'],
            'bank_coas' => array_map(static fn (array $coa): array => [
                'id' => (string) $coa['id'], 'code' => (string) $coa['code'],
                'name' => (string) $coa['name'],
                'treasury_mapping' => (string) $coa['treasury_mapping'],
                'linked_treasury_count' => (int) $coa['linked_treasury_count'],
            ], (array) $coas['items']),
            'treasury_accounts' => $accounts,
            'mappings' => $mappings->take(self::LIMIT)->map(static fn ($row): array => [
                'id' => (string) $row->id,
                'treasury_account_id' => (string) $row->treasury_account_id,
                'canonical_coa_id' => (string) $row->canonical_coa_id,
                'status' => (string) $row->status,
                'is_active' => (bool) $row->is_active,
                'revision' => (int) $row->revision,
                'evidence_reference' => (string) $row->evidence_reference,
                'proposal_note' => (string) $row->proposal_note,
                'decision_note' => (string) ($row->decision_note ?? ''),
                'maker_is_self' => (string) $row->proposed_by_user_id === $actorId,
                'updated_at' => (string) $row->updated_at,
            ])->all(),
            'partial' => $partial || $mappings->count() > self::LIMIT,
            'database_writes' => 0,
        ];
    }

    public function propose(array $data, string $actorId): array
    {
        $this->assertTables();
        $this->assertSafeReference('evidence_reference', (string) $data['evidence_reference']);
        $this->assertSafeReference('proposal_note', (string) $data['proposal_note']);
        return DB::transaction(function () use ($data, $actorId): array {
            $company = $data['company_code'];
            [$bank, $coa, $source] = $this->assertPair($company,
                $data['treasury_account_id'], $data['canonical_coa_id']);
            $this->assertBridgeUnclaimed($company, $source, $coa['id'], $bank->finance_coa_id);
            $byBank = DB::table(self::MAP)->where('company_code', $company)
                ->where('treasury_account_id', $bank->id)->lockForUpdate()->first();
            $byCoa = DB::table(self::MAP)->where('company_code', $company)
                ->where('coa_source', $source)->where('canonical_coa_id', $coa['id'])
                ->lockForUpdate()->first();
            if ($byCoa && (!$byBank || (string) $byCoa->id !== (string) $byBank->id)) {
                $this->fail('canonical_coa_id', 'CoA BANK telah diklaim proposal/review mapping lain.');
            }
            if ($byBank && ((string) $byBank->canonical_coa_id !== (string) $coa['id']
                || (string) $byBank->legacy_coa_id !== (string) $bank->finance_coa_id
                || (string) $byBank->coa_source !== $source
                || (string) $byBank->status !== 'REJECTED')) {
                $this->fail('treasury_account_id', 'Rekening sudah punya proposal/approval; hanya proposal REJECTED identik boleh diajukan ulang.');
            }
            $revision = $byBank ? (int) $byBank->revision + 1 : 1;
            $id = $byBank?->id ?? (string) Str::ulid();
            $fields = [
                'company_code' => $company, 'treasury_account_id' => (string) $bank->id,
                'canonical_coa_id' => (string) $coa['id'], 'legacy_coa_id' => (string) $bank->finance_coa_id,
                'coa_source' => $source, 'status' => 'PROPOSED', 'is_active' => false,
                'revision' => $revision,
                'bank_identity_digest' => $this->identityDigest($company, $bank),
                'bank_identity_attested_at' => now(),
                'evidence_reference' => trim($data['evidence_reference']),
                'proposal_note' => trim($data['proposal_note']), 'decision_note' => null,
                'proposed_by_user_id' => $actorId, 'decided_by_user_id' => null,
                'decided_at' => null, 'updated_at' => now(),
            ];
            if ($byBank) DB::table(self::MAP)->where('id', $id)->update($fields);
            else DB::table(self::MAP)->insert(['id' => $id, ...$fields, 'created_at' => now()]);
            $this->event($id, $byBank ? 'REPROPOSED' : 'PROPOSED', $revision, $actorId, $fields);
            return ['status' => 'PROPOSED', 'id' => (string) $id,
                'revision' => $revision, 'crosswalk_approved' => false, 'database_writes' => 2];
        }, 3);
    }

    public function decide(string $company, string $mappingId, array $data, string $actorId): array
    {
        $this->assertTables();
        $this->assertSafeReference('decision_note', (string) $data['decision_note']);
        return DB::transaction(function () use ($company, $mappingId, $data, $actorId): array {
            $row = DB::table(self::MAP)->where('company_code', $company)
                ->where('id', $mappingId)->lockForUpdate()->first();
            if (!$row || (string) $row->status !== 'PROPOSED'
                || (int) $row->revision !== (int) $data['expected_revision']) {
                $this->fail('expected_revision', 'Proposal berubah atau bukan PENDING; refresh sebelum memutuskan.');
            }
            if ((string) $row->proposed_by_user_id === $actorId) {
                $this->fail('decision', 'Maker dan checker harus pengguna berbeda.');
            }
            $approve = $data['decision'] === 'APPROVE';
            if ($approve) {
                [$bank, $coa, $source] = $this->assertPair($company,
                    (string) $row->treasury_account_id, (string) $row->canonical_coa_id);
                if ($source !== (string) $row->coa_source
                    || (string) $bank->finance_coa_id !== (string) $row->legacy_coa_id) {
                    $this->fail('mapping', 'Master CoA/Treasury berubah sejak proposal; keputusan dibatalkan.');
                }
                if (!hash_equals((string) $row->bank_identity_digest,
                    $this->identityDigest($company, $bank))) {
                    $this->fail('treasury_account_id',
                        'Identitas bank/nomor sumber berubah sejak attestation maker. Buat proposal baru setelah verifikasi.');
                }
                $this->activateApprovedBridge($company, $source,
                    (string) $coa['id'], (string) $bank->finance_coa_id, $row, $actorId);
            }
            $revision = (int) $row->revision + 1;
            $fields = [
                'status' => $approve ? 'APPROVED' : 'REJECTED',
                'is_active' => $approve, 'revision' => $revision,
                'decision_note' => trim($data['decision_note']),
                'decided_by_user_id' => $actorId, 'decided_at' => now(), 'updated_at' => now(),
            ];
            DB::table(self::MAP)->where('id', $row->id)->update($fields);
            $this->event((string) $row->id, $approve ? 'APPROVED' : 'REJECTED',
                $revision, $actorId, [
                    'company_code' => $company, 'treasury_account_id' => (string) $row->treasury_account_id,
                    'canonical_coa_id' => (string) $row->canonical_coa_id,
                    'legacy_coa_id' => (string) $row->legacy_coa_id,
                    'coa_source' => (string) $row->coa_source, ...$fields,
                ]);
            if ($approve) {
                // Final authority remains unchanged: if I12 refuses this bank,
                // the entire transaction (crosswalk + mapping + audits) rolls back.
                $gate = app(FundRequestV2I12BankGateService::class)->inspect(
                    $company, (string) $row->treasury_account_id);
                if (!(bool) $gate['ready']) {
                    $this->fail('mapping', 'Gate I12 masih menolak rekening: ' . (string) $gate['reason']);
                }
            }
            return ['status' => $fields['status'], 'id' => (string) $row->id,
                'revision' => $revision, 'crosswalk_approved' => $approve,
                'database_writes' => $approve ? 'MAPPING_AND_APPROVED_CROSSWALK' : 'MAPPING_ONLY'];
        }, 3);
    }

    private function assertTables(): void
    {
        foreach ([self::MAP, self::EVENTS, 'finance_treasury_accounts',
            'finance_chart_of_accounts'] as $table) {
            if (!Schema::hasTable($table)) {
                $this->fail('setup', 'Migration Treasury CoA I06 atau master Finance belum tersedia.');
            }
        }
    }

    /** @return array{0:object,1:array<string,mixed>,2:string} */
    private function assertPair(string $company, string $treasuryId, string $canonicalId): array
    {
        $catalog = app(FundRequestV2I11BankCoaCatalogService::class)->forCompany($company);
        if (($catalog['status'] ?? '') !== 'READY') {
            $this->fail('canonical_coa_id', 'Katalog CoA BANK postable PT belum siap.');
        }
        $source = (string) $catalog['source'];
        $coa = collect($catalog['items'])->first(static fn (array $row): bool =>
            (string) $row['id'] === $canonicalId && (string) $row['company_code'] === $company);
        if (!$coa) $this->fail('canonical_coa_id', 'Pilih CoA BANK detail aktif dari PT yang sama.');
        $bank = DB::table('finance_treasury_accounts as ta')
            ->join('finance_chart_of_accounts as legacy', 'legacy.id', '=', 'ta.finance_coa_id')
            ->where('ta.id', $treasuryId)->where('ta.company_code', $company)
            ->where('ta.account_type', 'BANK')->where('ta.is_active', true)
            ->where('legacy.is_active', true)->where('legacy.is_postable', true)
            ->where('legacy.is_header', false)->where('legacy.account_type', 'ASSET')
            ->lockForUpdate()->first(['ta.id', 'ta.bank_name', 'ta.account_number', 'ta.finance_coa_id']);
        if (!$bank || trim((string) $bank->bank_name) === ''
            || trim((string) $bank->account_number) === '') {
            $this->fail('treasury_account_id', 'Treasury BANK PT harus aktif, legacy ASSET detail, serta nama bank/nomor sumber lengkap.');
        }
        $activeBankCount = DB::table('finance_treasury_accounts')->where('company_code', $company)
            ->where('account_type', 'BANK')->where('is_active', true)
            ->where('finance_coa_id', $bank->finance_coa_id)->count();
        if ($activeBankCount !== 1) {
            $this->fail('treasury_account_id', 'Satu legacy CoA aktif tidak boleh memiliki lebih dari satu Treasury BANK dalam PT ini.');
        }
        return [$bank, $coa, $source];
    }

    private function bridgeSpec(string $source): array
    {
        if ($source === 'finance_v1_i03_company_coas') {
            return ['finance_v1_i06_canonical_gl_crosswalks', 'canonical_coa_id',
                'finance_v1_i06_crosswalk_audits'];
        }
        if ($source === 'finance_v11_company_coas') {
            return ['finance_v11_i10_coa_gl_bridges', 'v11_coa_id',
                'finance_v11_i10_bridge_audits'];
        }
        $this->fail('setup', 'Sumber master CoA tidak dikenal oleh BankGate I12.');
    }

    private function assertBridgeUnclaimed(string $company, string $source,
        string $coaId, string $legacyId): void
    {
        [$table, $key, $audit] = $this->bridgeSpec($source);
        if (!Schema::hasTable($table) || !Schema::hasTable($audit)) {
            $this->fail('setup', 'Bridge canonical atau tabel audit existing belum tersedia.');
        }
        $rows = DB::table($table)->where('company_code', $company)
            ->where(static fn ($q) => $q->where($key, $coaId)->orWhere('legacy_coa_id', $legacyId))
            ->lockForUpdate()->get();
        if ($rows->count() > 1) {
            $this->fail('canonical_coa_id', 'Konflik crosswalk ganda; perlu review Finance GL.');
        }
        $existing = $rows->first();
        if ($existing && ((string) $existing->{$key} !== $coaId
            || (string) $existing->legacy_coa_id !== $legacyId
            || !(bool) $existing->is_active
            || ($source === 'finance_v1_i03_company_coas'
                && (string) $existing->status !== 'APPROVED'))) {
            $this->fail('canonical_coa_id', 'Crosswalk sudah diklaim atau masih proposed. Selesaikan secara terpisah pada Finance CoA.');
        }
    }

    private function activateApprovedBridge(string $company, string $source, string $coaId,
        string $legacyId, object $proposal, string $actorId): void
    {
        $this->assertBridgeUnclaimed($company, $source, $coaId, $legacyId);
        [$table, $key, $audit] = $this->bridgeSpec($source);
        $already = DB::table($table)->where('company_code', $company)
            ->where($key, $coaId)->lockForUpdate()->first();
        if ($already) return; // Validated approved/active exact pair above.
        $id = (string) Str::ulid();
        $reason = mb_substr('I06 Treasury BANK: ' . (string) $proposal->evidence_reference
            . ' | ' . (string) $proposal->proposal_note, 0, 500);
        if ($source === 'finance_v1_i03_company_coas') {
            $canonical = DB::table($source)->where('id', $coaId)->where('company_code', $company)
                ->first(['code']);
            $legacy = DB::table('finance_chart_of_accounts')->where('id', $legacyId)->first(['code']);
            $values = [
                'id' => $id, 'company_code' => $company, 'canonical_coa_id' => $coaId,
                'legacy_coa_id' => $legacyId, 'v11_coa_id' => null,
                'status' => 'APPROVED', 'is_active' => true,
                'code_mismatch' => (string) $canonical?->code !== (string) $legacy?->code,
                'review_note' => $reason, 'updated_by_user_id' => $actorId,
                'created_at' => now(), 'updated_at' => now(),
            ];
            DB::table($table)->insert($values);
            DB::table($audit)->insert([
                'id' => (string) Str::ulid(), 'crosswalk_id' => $id,
                'action' => 'APPROVED', 'before_value' => null,
                'after_value' => json_encode($values, JSON_UNESCAPED_UNICODE),
                'actor_user_id' => $actorId, 'created_at' => now(),
            ]);
        } else {
            $values = [
                'id' => $id, 'company_code' => $company,
                'v11_coa_id' => $coaId, 'legacy_coa_id' => $legacyId,
                'is_active' => true, 'approval_reason' => $reason,
                'approved_by_user_id' => $actorId,
                'created_at' => now(), 'updated_at' => now(),
            ];
            DB::table($table)->insert($values);
            DB::table($audit)->insert([
                'id' => (string) Str::ulid(), 'bridge_id' => $id,
                'action' => 'APPROVED', 'before_value' => null,
                'after_value' => json_encode($values, JSON_UNESCAPED_UNICODE),
                'actor_user_id' => $actorId, 'created_at' => now(),
            ]);
        }
    }

    private function event(string $mappingId, string $action, int $revision,
        string $actorId, array $snapshot): void
    {
        // Financial identity is NEVER copied to events.
        DB::table(self::EVENTS)->insert([
            'id' => (string) Str::ulid(), 'mapping_id' => $mappingId,
            'action' => $action, 'revision' => $revision,
            'safe_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'actor_user_id' => $actorId, 'created_at' => now(),
        ]);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }

    private function assertSafeReference(string $field, string $value): void
    {
        // Notes and audits must not become a second storage location for full
        // source bank account numbers (including digits separated by dashes).
        if (preg_match('/(?:\d[\s\-]*){10,}/u', $value)) {
            $this->fail($field, 'Jangan masukkan nomor rekening lengkap atau deret angka panjang ke catatan/evidensi.');
        }
    }

    private function identityDigest(string $company, object $bank): string
    {
        $key = (string) config('app.key');
        if ($key === '') $this->fail('setup', 'APP_KEY wajib ada untuk fingerprint identitas bank.');
        return hash_hmac('sha256', implode('|', [
            $company, (string) $bank->id, trim((string) $bank->bank_name),
            trim((string) $bank->account_number), (string) $bank->finance_coa_id,
        ]), $key);
    }
}
