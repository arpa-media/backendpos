<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** I14-B: opt-in, parity-only CoA reader cutover. Never stages/POSTs GP/GL. */
final class I14bControlledConsumerCoaService
{
    private const TABLE = 'erp_ra_i14b_consumer_cutovers';
    private const ALIASES = [
        'PAYROLL' => [
            'SALARY_EXPENSE' => 'PAY_SAL_EXPENSE', 'SALARY_PAYABLE' => 'PAY_SAL_PAYABLE',
            'PPH21_PAYABLE' => 'PAY_PPH21', 'BPJS_EMPLOYEE_PAYABLE' => 'PAY_BPJS_EMP',
            'CASHBON_RECEIVABLE' => 'PAY_CASHBON_REC',
            'OTHER_DEDUCTION_CLEARING' => 'PAY_DEDUCTION_CLEAR', 'BANK_PAYMENT' => 'PAY_BANK',
        ],
        'COGS' => [
            'INVENTORY' => 'HPP_INVENTORY', 'COGS_EXPENSE' => 'HPP_COST',
            'VARIANCE_LOSS' => 'HPP_VARIANCE_LOSS', 'VARIANCE_GAIN' => 'HPP_VARIANCE_GAIN',
            'SPOIL_EXPENSE' => 'HPP_SPOIL',
        ],
    ];

    public function __construct(
        private readonly I14aFinanceConsumerAdapterService $adapter,
        private readonly I12I13R02UniversalTemplateService $templates,
        private readonly I12I13FinanceAuthority $rights,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('erp_ra_i14b.consumer_cutover_enabled', false);
    }

    private static function scope(array $input): array
    {
        $company = strtoupper((string) ($input['company_code'] ?? ''));
        $process = strtoupper((string) ($input['process_code'] ?? ''));
        $outlet = (string) ($input['outlet_id'] ?? '');
        if (!in_array($company, ['BKJB', 'MDMF'], true)
            || !array_key_exists($process, self::ALIASES)
            || !preg_match('/^(?:[0-9A-HJKMNP-TV-Z]{26})?$/D', $outlet)
            || strtoupper((string) ($input['category_code'] ?? 'ALL')) !== 'ALL'
            || (string) ($input['payment_method_id'] ?? '') !== ''
            || (string) ($input['treasury_account_id'] ?? '') !== '') {
            throw ValidationException::withMessages(['scope' => [
                'Cutover bertahap hanya PAYROLL atau COGS, kategori ALL, scope PT/outlet tanpa rekening/metode pembayaran.',
            ]]);
        }
        return ['company_code' => $company, 'process_code' => $process,
            'category_code' => 'ALL', 'outlet_id' => $outlet,
            'payment_method_id' => '', 'treasury_account_id' => ''];
    }

    private static function key(array $scope): string
    {
        return hash('sha256', implode('|', [$scope['company_code'], $scope['process_code'], $scope['outlet_id'], 'ALL']));
    }

    private static function assertTable(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            throw ValidationException::withMessages(['setup' => ['Jalankan migrasi I14-B terlebih dahulu.']]);
        }
    }

    private function readiness(Request $request, array $scope): array
    {
        $audit = $this->adapter->inspect($request, $scope);
        $required = array_flip(array_values(self::ALIASES[$scope['process_code']]));
        $snapshot = [];
        $blocked = [];
        foreach ($audit['roles'] as $row) {
            if (!isset($required[$row['role']])) continue; // RECLASS revenues remain on I17/I09.
            if ($row['status'] !== 'PARITY' || !$row['company_coa_id']) $blocked[] = $row['role'].':'.$row['status'];
            else $snapshot[$row['role']] = (string) $row['company_coa_id'];
        }
        foreach (array_keys($required) as $role) {
            if (!array_key_exists($role, $snapshot) && !array_filter($blocked, static fn ($x) => str_starts_with($x, $role.':'))) {
                $blocked[] = $role.':MISSING';
            }
        }
        if ($audit['holds']) $blocked[] = 'SOURCE_SCOPE_HOLD';
        ksort($snapshot);
        return ['audit' => $audit, 'snapshot' => $snapshot, 'blockers' => $blocked];
    }

    public function status(Request $request, array $input): array
    {
        $this->rights->actor($request, false);
        $scope = self::scope($input);
        self::assertTable();
        // Run source PT/outlet validation even if no cutover row exists.
        $this->templates->resolveDefaults($request, $scope['company_code'],
            $scope['process_code'], 'ALL', '', $scope['outlet_id']);
        $row = DB::table(self::TABLE)->where('scope_hash', self::key($scope))->first();
        return ['contract' => 'ERP-RA-V1-I14-B', 'scope' => $scope,
            'status' => $row?->status ?? 'DISABLED', 'feature_enabled' => self::enabled(),
            'prepared_by' => $row?->prepared_by_user_id, 'approved_by' => $row?->approved_by_user_id,
            'evidence_reference' => $row?->evidence_reference,
            'gl_posting_changed' => false, 'runtime_uat_required' => true];
    }

    /** First Finance CoA editor attests real UAT; no posting action. */
    public function prepare(Request $request, array $input): array
    {
        $actor = $this->rights->actor($request, true);
        $scope = self::scope($input);
        self::assertTable();
        if (($input['acceptance_verified'] ?? null) !== true
            || trim((string) ($input['evidence_reference'] ?? '')) === '') {
            throw ValidationException::withMessages(['evidence' => ['Bukti UAT dan konfirmasi operator wajib diisi.']]);
        }
        $check = $this->readiness($request, $scope);
        if ($check['blockers']) {
            throw ValidationException::withMessages(['mapping' => ['Mapping belum setara: '.implode(', ', $check['blockers'])]]);
        }
        $hash = self::key($scope);
        DB::transaction(static function () use ($hash, $scope, $actor, $input, $check): void {
            $row = DB::table(self::TABLE)->where('scope_hash', $hash)->lockForUpdate()->first();
            if ($row && $row->status !== 'DISABLED') {
                throw ValidationException::withMessages(['cutover' => ['Scope sudah diajukan/aktif. Nonaktifkan sebelum mengajukan ulang.']]);
            }
            $now = now();
            $payload = [
                'company_code' => $scope['company_code'], 'process_code' => $scope['process_code'],
                'outlet_id' => $scope['outlet_id'] ?: null, 'status' => 'PREPARED',
                'scope_snapshot_sha256' => $check['audit']['fingerprint'],
                'role_snapshot' => json_encode($check['snapshot'], JSON_THROW_ON_ERROR),
                'evidence_reference' => trim((string) $input['evidence_reference']),
                'prepared_by_user_id' => (string) $actor->getKey(), 'approved_by_user_id' => null,
                'prepared_at' => $now, 'approved_at' => null, 'disabled_at' => null,
                'updated_at' => $now,
            ];
            if ($row) DB::table(self::TABLE)->where('scope_hash', $hash)->update($payload);
            else DB::table(self::TABLE)->insert(['id' => (string) Str::ulid(), 'scope_hash' => $hash,
                'created_at' => $now] + $payload);
        }, 3);
        return $this->status($request, $scope);
    }

    /** Second independent Finance editor activates only an unchanged, fully paritied scope. */
    public function activate(Request $request, array $input): array
    {
        $actor = $this->rights->actor($request, true);
        $scope = self::scope($input);
        self::assertTable();
        if (!self::enabled()) throw ValidationException::withMessages(['config' => [
            'Cutover masih nonaktif. Set ERP_RA_I14B_CONSUMER_ENABLED=true hanya setelah UAT dan persetujuan deployment.',
        ]]);
        DB::transaction(function () use ($scope, $actor, $request): void {
            $row = DB::table(self::TABLE)->where('scope_hash', self::key($scope))->lockForUpdate()->first();
            if (!$row || $row->status !== 'PREPARED'
                || (string) $row->prepared_by_user_id === (string) $actor->getKey()) {
                throw ValidationException::withMessages(['cutover' => ['Wajib PREPARED dan disetujui Finance pengguna berbeda.']]);
            }
            $check = $this->readiness($request, $scope);
            $approvedSnapshot = json_decode((string) $row->role_snapshot, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($approvedSnapshot)) $approvedSnapshot = [];
            ksort($approvedSnapshot);
            if ($check['blockers'] || !hash_equals((string) $row->scope_snapshot_sha256,
                (string) $check['audit']['fingerprint'])
                || $approvedSnapshot !== $check['snapshot']) {
                throw ValidationException::withMessages(['cutover' => ['Mapping berubah sejak pengajuan; ulangi audit dan persetujuan.']]);
            }
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'status' => 'ACTIVE', 'approved_by_user_id' => (string) $actor->getKey(),
                'approved_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);
        return $this->status($request, $scope);
    }

    public function disable(Request $request, array $input): array
    {
        $this->rights->actor($request, true);
        $scope = self::scope($input);
        self::assertTable();
        DB::table(self::TABLE)->where('scope_hash', self::key($scope))
            ->whereIn('status', ['ACTIVE', 'PREPARED'])->update([
                'status' => 'DISABLED', 'disabled_at' => now(), 'updated_at' => now(),
            ]);
        return $this->status($request, $scope);
    }

    /** Called only at existing I13/I17 account lookup. The original GL writer is untouched. */
    public function resolve(string $company, string $process, string $outlet, string $consumerRole,
        string $originalV11CoaId): string
    {
        if (!self::enabled() || !Schema::hasTable(self::TABLE)) return $originalV11CoaId;
        $role = self::ALIASES[$process][$consumerRole] ?? null;
        if ($role === null) return $originalV11CoaId; // payroll bonus and COGS revenue reclass not switched
        $scope = self::scope(['company_code' => $company, 'process_code' => $process, 'outlet_id' => $outlet]);
        $record = DB::table(self::TABLE)->where('scope_hash', self::key($scope))
            ->where('status', 'ACTIVE')->first(['role_snapshot']);
        if (!$record) return $originalV11CoaId;
        $approved = json_decode((string) $record->role_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $expected = (string) ($approved[$role] ?? '');
        $actual = $this->templates->effectiveForConsumer($company, $process, $role, $outlet);
        if ($expected === '' || !$actual || !hash_equals($expected, $actual)
            || !hash_equals($expected, $originalV11CoaId)) {
            throw new InvalidArgumentException('CoA template/consumer berubah setelah cutover. Posting ditahan; audit mapping I14-B.');
        }
        $bridgeCount = DB::table('finance_v11_i10_coa_gl_bridges as b')
            ->join('finance_v11_company_coas as c', 'c.id', '=', 'b.v11_coa_id')
            ->join('finance_chart_of_accounts as l', 'l.id', '=', 'b.legacy_coa_id')
            ->where('b.company_code', $company)->where('b.v11_coa_id', $actual)->where('b.is_active', true)
            ->where('c.company_code', $company)->where('c.is_active', true)
            ->where('c.is_postable', true)->where('c.is_header', false)
            ->whereColumn('c.code', 'l.code')->where('l.is_active', true)
            ->where('l.is_postable', true)->limit(2)->count();
        if ($bridgeCount !== 1) throw new InvalidArgumentException('Bridge CoA GL tidak lagi 1:1. Posting ditahan.');
        return $actual;
    }
}
