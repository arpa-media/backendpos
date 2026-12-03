<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** This switch exposes a separate pilot endpoint. Existing production report readers are never replaced. */
final class I17ReaderCutoverService
{
    public const CHECKLIST = [
        'PL_BS_CF_PARITY', 'EXPORT_XLSX_PARITY', 'GL_TRIAL_BALANCE',
        'HISTORICAL_OPENING_CUTOFF', 'OUTLET_MARKING_SCOPE',
        'HTTP_NEGATIVE_PERMISSIONS', 'DUPLICATE_REPLAY_DRIFT',
        'INVOICE_TAX_REVERSAL_RECONCILIATION',
    ];

    public function __construct(
        private readonly I17AccountingGateService $gate,
        private readonly I16FinanceReportParityService $i16,
    ) {}

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['cutover' => [$message]]);
    }

    public function status(string $company): array
    {
        $row = DB::table('erp_ra_i17_reader_decisions')->where('company_code', $company)->first();
        $enabled = (bool) config('erp_ra_i17.reader_pilot_enabled', false);
        $withinTtl = $row && $row->expires_at && now()->lessThan($row->expires_at);
        $candidate = $row && $row->status === 'ACTIVE_PILOT' && $withinTtl && $enabled;
        return ['contract' => 'ERP-RA-V1-I17', 'company_code' => $company,
            'pilot_feature_enabled' => $enabled, 'state' => $row?->status ?? 'NOT_PREPARED',
            'pilot_candidate_active' => (bool) $candidate,
            'snapshot_verification' => $candidate ? 'VERIFIED_ON_EACH_PREVIEW' : 'INACTIVE',
            'date_from' => $row?->date_from, 'date_to' => $row?->date_to,
            'marking' => $row?->marking, 'expires_at' => $row?->expires_at,
            'preparer_approved' => (bool) ($row?->prepared_by_user_id),
            'second_approver_signed' => (bool) ($row?->approved_by_user_id),
            'production_reader_changed' => false,
            'gate' => 'NO_GO_PROD', 'auto_post_gl' => false];
    }

    private function event(string $decision, string $company, string $action, string $user, ?string $sha): void
    {
        DB::table('erp_ra_i17_reader_events')->insert([
            'id' => (string) Str::ulid(), 'decision_id' => $decision,
            'company_code' => $company, 'action' => $action,
            'actor_user_id' => $user, 'evidence_sha256' => $sha,
            'created_at' => now(),
        ]);
    }

    public function prepare(array $data, array $actor): array
    {
        $company = $data['company_code'];
        $checklist = array_values(array_unique($data['uat_checklist']));
        sort($checklist);
        $required = self::CHECKLIST;
        sort($required);
        if ($required !== $checklist) self::fail('Checklist UAT wajib diselesaikan seluruhnya.');
        $result = $this->gate->audit($company, $data['date_from'], $data['date_to'],
            $data['marking'], $actor['outlet_ids'], true);
        if ($result['status'] !== 'PARITY_CANDIDATE') self::fail('Parity belum cocok. Selesaikan temuan audit sebelum persiapan.');
        DB::transaction(function () use ($data, $actor, $company, $result, $checklist): void {
            $old = DB::table('erp_ra_i17_reader_decisions')->where('company_code', $company)
                ->lockForUpdate()->first();
            if ($old && $old->status === 'ACTIVE_PILOT') {
                self::fail('Nonaktifkan pilot sebelum menyiapkan keputusan baru.');
            }
            $id = $old?->id ?? (string) Str::ulid();
            $record = [
                'date_from' => $data['date_from'], 'date_to' => $data['date_to'],
                'marking' => $data['marking'], 'status' => 'PREPARED',
                'parity_fingerprint' => $result['parity_fingerprint'],
                'source_fingerprint' => $result['source_fingerprint'],
                'backup_sha256' => strtolower($data['backup_sha256']),
                'uat_sha256' => strtolower($data['uat_sha256']),
                'uat_checklist' => json_encode($checklist, JSON_THROW_ON_ERROR),
                'evidence_reference' => $data['evidence_reference'],
                'prepared_by_user_id' => $actor['user_id'],
                'prepared_by_access_role_id' => $actor['role_id'],
                'prepared_at' => now(), 'approved_by_user_id' => null,
                'approved_by_access_role_id' => null,
                'deployment_reference' => null, 'approved_at' => null,
                'expires_at' => null, 'disabled_by_user_id' => null,
                'disable_reason' => null, 'disabled_at' => null,
                'updated_at' => now(),
            ];
            if ($old) DB::table('erp_ra_i17_reader_decisions')->where('id', $id)->update($record);
            else DB::table('erp_ra_i17_reader_decisions')->insert($record + [
                'id' => $id, 'company_code' => $company, 'created_at' => now(),
            ]);
            $this->event($id, $company, 'PREPARED', $actor['user_id'], $data['uat_sha256']);
        });
        return $this->status($company);
    }

    public function activate(string $company, string $deploymentReference, array $actor): array
    {
        if (!(bool) config('erp_ra_i17.reader_pilot_enabled', false)) {
            self::fail('Pilot dimatikan oleh konfigurasi. ERP_RA_I17_READER_PILOT_ENABLED belum true.');
        }
        $current = DB::table('erp_ra_i17_reader_decisions')->where('company_code', $company)->first();
        if (!$current || $current->status !== 'PREPARED') self::fail('Belum ada persiapan aktif untuk PT ini.');
        if ((string) $current->prepared_by_user_id === $actor['user_id']
            || (string) $current->prepared_by_access_role_id === $actor['role_id']) {
            self::fail('Persetujuan harus dari user dan Access Matrix role berbeda.');
        }
        $result = $this->gate->audit($company, $current->date_from, $current->date_to,
            $current->marking, $actor['outlet_ids'], true);
        if ($result['status'] !== 'PARITY_CANDIDATE'
            || !hash_equals((string) $current->parity_fingerprint, $result['parity_fingerprint'])
            || !hash_equals((string) $current->source_fingerprint, $result['source_fingerprint'])) {
            self::fail('Ledger, mapping, atau parity berubah. Siapkan ulang dengan bukti UAT baru.');
        }
        DB::transaction(function () use ($company, $actor, $deploymentReference, $current): void {
            $row = DB::table('erp_ra_i17_reader_decisions')->where('company_code', $company)
                ->lockForUpdate()->first();
            if (!$row || $row->status !== 'PREPARED'
                || $row->parity_fingerprint !== $current->parity_fingerprint
                || $row->prepared_by_user_id !== $current->prepared_by_user_id) {
                self::fail('Keputusan berubah selama approval. Ulangi audit.');
            }
            DB::table('erp_ra_i17_reader_decisions')->where('id', $row->id)->update([
                'status' => 'ACTIVE_PILOT', 'approved_by_user_id' => $actor['user_id'],
                'approved_by_access_role_id' => $actor['role_id'],
                'deployment_reference' => $deploymentReference,
                'approved_at' => now(), 'expires_at' => now()->addHours(
                    (int) config('erp_ra_i17.reader_pilot_ttl_hours', 4)),
                'updated_at' => now(),
            ]);
            $this->event($row->id, $company, 'ACTIVATED_PILOT', $actor['user_id'], $row->uat_sha256);
        });
        return $this->status($company);
    }

    public function disable(string $company, string $reason, array $actor): array
    {
        DB::transaction(function () use ($company, $reason, $actor): void {
            $row = DB::table('erp_ra_i17_reader_decisions')->where('company_code', $company)
                ->lockForUpdate()->first();
            if (!$row || !in_array($row->status, ['PREPARED', 'ACTIVE_PILOT'], true)) {
                self::fail('Tidak ada pilot yang dapat dinonaktifkan.');
            }
            DB::table('erp_ra_i17_reader_decisions')->where('id', $row->id)->update([
                'status' => 'DISABLED', 'disabled_by_user_id' => $actor['user_id'],
                'disable_reason' => $reason, 'disabled_at' => now(), 'updated_at' => now(),
            ]);
            $this->event($row->id, $company, 'DISABLED', $actor['user_id'], null);
        });
        return $this->status($company);
    }

    /** Exact PT, marking, period, TTL and rechecked parity; no production endpoint modification. */
    public function pilotPreview(string $company, string $report, string $from, string $to,
        string $marking, array $actor): array
    {
        if (!(bool) config('erp_ra_i17.reader_pilot_enabled', false)) self::fail('Pilot sedang nonaktif.');
        return DB::transaction(function () use ($company, $report, $from, $to, $marking, $actor): array {
            $row = DB::table('erp_ra_i17_reader_decisions')->where('company_code', $company)
                ->lockForUpdate()->first();
            if (!$row || $row->status !== 'ACTIVE_PILOT' || !$row->expires_at
                || now()->greaterThanOrEqualTo($row->expires_at)
                || $row->date_from !== $from || $row->date_to !== $to || $row->marking !== $marking) {
                self::fail('Pilot tidak berlaku pada PT, periode, atau marking ini.');
            }
            $gate = $this->gate->audit($company, $from, $to, $marking, $actor['outlet_ids'], true);
            if ($gate['status'] !== 'PARITY_CANDIDATE'
                || !hash_equals((string) $row->parity_fingerprint, $gate['parity_fingerprint'])
                || !hash_equals((string) $row->source_fingerprint, $gate['source_fingerprint'])) {
                self::fail('Pilot ditahan: GL/CoA/parity telah berubah. Nonaktifkan dan audit ulang.');
            }
            $data = $this->i16->preview($company, $report, $from, $to, $marking, $actor['outlet_ids'], true);
            if ($data['unmapped_accounts'] !== 0) self::fail('Masih ada CoA PT tanpa mapping.');
            $data['contract'] = 'ERP-RA-V1-I17';
            $data['mode'] = 'CONTROLLED_PILOT_READ_ONLY';
            $data['reader_cutover_enabled'] = true;
            $data['production_reader_changed'] = false;
            $data['gate'] = 'PILOT_APPROVED_PRODUCTION_NO_GO';
            return $data;
        }, 1);
    }
}
