<?php

namespace App\Services\Finance;

use App\Services\ErpV11\I17HppCategoryPostingService;
use App\Support\Finance\FinanceScopeResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * F10 only prepares V11 F03-frozen GP DRAFT; NEVER writes PT or legacy GL.
 * The legacy I17 POST callbacks are not certified for PT journals, so the
 * existing single-writer POST gate must remain LOCKED.
 */
final class FinanceF10NativeHppDraftService
{
    private const MAPS = 'finance_v11_i17_maps';
    private const EVENTS = 'finance_v11_i17_events';
    private const TYPES = ['COGS', 'VARIANCE', 'SPOIL'];
    private const ROLES = [
        'INVENTORY' => ['ASSET'],
        'COGS_EXPENSE' => ['COGS', 'EXPENSE'],
        'VARIANCE_LOSS' => ['COGS', 'EXPENSE', 'OTHER_EXPENSE'],
        'VARIANCE_GAIN' => ['OTHER_INCOME', 'REVENUE', 'COGS', 'EXPENSE'],
        'SPOIL_EXPENSE' => ['COGS', 'EXPENSE', 'OTHER_EXPENSE'],
    ];

    public function __construct(
        private readonly I17HppCategoryPostingService $sourceEngine,
        private readonly FinanceGeneralPostingService $gp,
        private readonly FinanceScopeResolver $scope,
    ) {}

    public function mappings(string $company, string $outlet): array
    {
        $this->scope->resolve($company, $outlet);
        $this->requireSchema();
        return [
            'roles' => array_keys(self::ROLES),
            'accounts' => DB::table('finance_v11_company_coas')
                ->where('company_code', $company)->where('is_active', true)
                ->where('is_postable', true)->where('is_header', false)
                ->orderBy('code')->get(['id', 'code', 'name', 'account_type', 'normal_balance']),
            'mapping' => DB::table(self::MAPS)->where('company_code', $company)
                ->where('outlet_id', $outlet)->where('is_active', true)
                ->whereIn('role', array_keys(self::ROLES))->get(['role', 'v11_coa_id']),
        ];
    }

    public function saveMapping(string $company, string $outlet, string $role, string $accountId, ?string $actor): array
    {
        $this->scope->resolve($company, $outlet);
        $this->requireSchema();
        $this->assertRole($role);
        $this->validAccount($company, $accountId, $role);
        return DB::transaction(function () use ($company, $outlet, $role, $accountId, $actor): array {
            $key = hash('sha256', implode('|', [$company, $outlet, $role]));
            $existing = DB::table(self::MAPS)->where('mapping_key', $key)->lockForUpdate()->first();
            if ($existing && (string) $existing->v11_coa_id !== $accountId
                && DB::table(self::EVENTS)->where('company_code', $company)->where('outlet_id', $outlet)
                    ->whereIn('status', ['DRAFT', 'POSTED'])->exists()) {
                throw new InvalidArgumentException('Mapping digunakan jurnal aktif; perubahan memerlukan review Finance.');
            }
            DB::table(self::MAPS)->updateOrInsert(['mapping_key' => $key], [
                'id' => $existing->id ?? (string) Str::ulid(), 'company_code' => $company,
                'outlet_id' => $outlet, 'role' => $role, 'v11_coa_id' => $accountId,
                'is_active' => true, 'updated_by_user_id' => $actor,
                'created_at' => $existing->created_at ?? now(), 'updated_at' => now(),
            ]);
            return ['role' => $role, 'v11_coa_id' => $accountId];
        }, 3);
    }

    public function preview(string $type, string $reference, bool $hf04ExistingSource = false): array
    {
        $this->requireSchema();
        $type = strtoupper($type);
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('F10 hanya mendukung HPP final, selisih stok, dan spoil tervaluasi.');
        }
        // Reuse I17's closed/quality/overlap-with-legacy/source-proof checks.
        // Do not call I17::preview() or I10::stage(), which require legacy CoA.
        $s = $this->sourceEngine->inspectNative($type, $reference);
        $company = strtoupper((string) $s['company_code']);
        if (!in_array($company, ['BKJB', 'MDMF'], true)) {
            throw new InvalidArgumentException('Snapshot GP F03 untuk APB belum didukung; tidak membuat jurnal legacy sebagai pengganti.');
        }
        $outlet = (string) $s['outlet_id'];
        $this->scope->resolve($company, $outlet);
        $active = DB::table(self::EVENTS)->where('outlet_id', $outlet)
            ->whereIn('source_type', self::TYPES)->whereIn('status', ['DRAFT', 'POSTED']);
        if ($type === 'COGS') {
            $active->whereBetween('business_date', [$s['period_from'], $s['business_date']]);
        } else {
            $active->where('business_date', $s['business_date']);
        }
        if (!$hf04ExistingSource && $active->exists()) throw new InvalidArgumentException('Periode/tanggal sudah mempunyai HPP, variance, atau spoil aktif. Audit duplikasi terlebih dahulu.');
        if (!$hf04ExistingSource && DB::table(self::EVENTS)->where('source_type', $type)->where('reference_id', $reference)->exists()) {
            throw new InvalidArgumentException('Sumber sudah mempunyai histori, termasuk yang dibatalkan. Tidak boleh membuat draft kedua.');
        }

        // ERP-FZ12:VALUATION-EVIDENCE — immutable cents-level item sold / variance proof.
        $evidence = app(Fz12CogsSourceEvidenceService::class)->inspect($type, $s);
        $rows = [];
        $push = function (string $role, int $d, int $c, string $label) use (&$rows, $company, $outlet): void {
            if ($d === 0 && $c === 0) return;
            $account = $this->mappedAccount($company, $outlet, $role);
            $rows[] = ['v11_coa_id' => (string) $account->id, 'account_code' => (string) $account->code,
                'account_name' => (string) $account->name,
                'debit' => I17HppCategoryPostingService::money($d),
                'credit' => I17HppCategoryPostingService::money($c), 'description' => $label];
        };
        if ($type === 'COGS') {
            $value = I17HppCategoryPostingService::cents($s['value']);
            $push('COGS_EXPENSE', $value, 0, 'HPP final · '.$reference);
            $push('INVENTORY', 0, $value, 'Pengurangan nilai persediaan');
        } elseif ($type === 'SPOIL') {
            $value = I17HppCategoryPostingService::cents($s['value']);
            $push('SPOIL_EXPENSE', $value, 0, 'Beban persediaan rusak');
            $push('INVENTORY', 0, $value, 'Penurunan persediaan rusak');
        } else {
            $short = I17HppCategoryPostingService::cents($s['shortage']);
            $gain = I17HppCategoryPostingService::cents($s['surplus']);
            // Never net shortage/gain through the same expense/income ledger account.
            if ($short > 0 && $gain > 0
                && $this->mappedAccount($company, $outlet, 'VARIANCE_LOSS')->id
                    === $this->mappedAccount($company, $outlet, 'VARIANCE_GAIN')->id)
                throw new InvalidArgumentException('Akun selisih kurang dan lebih wajib berbeda agar variance tidak saling menutup.');
            $push('VARIANCE_LOSS', $short, 0, 'Selisih stok kurang');
            $push('INVENTORY', 0, $short, 'Pengurangan persediaan');
            $push('INVENTORY', $gain, 0, 'Penambahan persediaan');
            $push('VARIANCE_GAIN', 0, $gain, 'Selisih stok lebih');
        }
        $debit = 0; $credit = 0; $ids = [];
        foreach ($rows as $line) {
            $debit += I17HppCategoryPostingService::cents($line['debit']);
            $credit += I17HppCategoryPostingService::cents($line['credit']);
            $ids[] = $line['v11_coa_id'];
        }
        if ($debit <= 0 || $debit !== $credit || count(array_unique($ids)) < 2
            || ($type !== 'VARIANCE' && count($ids) !== count(array_unique($ids)))) {
            throw new InvalidArgumentException('Mapping debit/kredit tidak valid atau jurnal tidak seimbang.');
        }
        $sourceSha = hash('sha256', json_encode(in_array($type, ['COGS', 'VARIANCE'], true)
            ? [$s, $evidence] : $s, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        // ERP-FZ12:FROZEN-BACKCOMPAT — retain the *exact* pre-FZ12 source hash
        // only for an already frozen V11 event whose source still matches.
        // New previews/stages always use the FZ12 evidence hash. No bypass of
        // valuation, F03 line parity, or the HF04 POST/UNPOST callback checks.
        if ($hf04ExistingSource && in_array($type, ['COGS', 'VARIANCE'], true)) {
            $previousHash = DB::table(self::EVENTS)->where('source_type', $type)
                ->where('reference_id', $reference)->whereIn('status', ['DRAFT', 'POSTED'])
                ->value('source_fingerprint');
            $legacyHash = hash('sha256', json_encode($s, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            if ($previousHash && hash_equals((string) $previousHash, $legacyHash)) {
                $sourceSha = $legacyHash;
            }
        }
        return ['ready' => true, 'source' => $s, 'evidence' => $evidence, 'lines' => $rows,
            'total_debit' => I17HppCategoryPostingService::money($debit),
            'total_credit' => I17HppCategoryPostingService::money($credit),
            'source_sha256' => $sourceSha,
            'plan_sha256' => hash('sha256', json_encode([$sourceSha, $rows], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            'posting_mode' => 'V11_NATIVE_F03_DRAFT_ONLY'];
    }

    public function stage(string $type, string $reference, string $expectedSha, string $expectedPlan, ?string $actor): array
    {
        // Locking source event inside a transaction prevents simultaneous click duplication.
        return DB::transaction(function () use ($type, $reference, $expectedSha, $expectedPlan, $actor): array {
            $event = DB::table(self::EVENTS)->where('source_type', strtoupper($type))
                ->where('reference_id', $reference)->lockForUpdate()->first();
            if ($event) throw new InvalidArgumentException('Sumber telah memiliki histori; draft duplikat ditolak.');
            $p = $this->preview($type, $reference);
            if (!hash_equals($p['source_sha256'], strtolower($expectedSha))
                || !hash_equals($p['plan_sha256'], strtolower($expectedPlan))) {
                throw new InvalidArgumentException('Sumber atau mapping akun berubah sejak preview. Muat ulang untuk review.');
            }
            $s = $p['source'];
            $identity = 'ERP_F10_I17:'.strtoupper($type).':'.strtoupper($reference);
            $key = 'ERP11:'.$s['company_code'].':'.$s['outlet_id'].':HPP:'.hash('sha256', $identity);
            $gp = $this->gp->stageNativeV11System([
                'source_key' => $key, 'source_identity' => $identity, 'source_code' => 'ERP11_HPP',
                'source_module' => 'HPP', 'company_code' => $s['company_code'], 'outlet_id' => $s['outlet_id'],
                'business_date' => $s['business_date'], 'journal_date' => $s['business_date'],
                'marking' => 'UNMARKING', 'reference_no' => $reference,
                'description' => 'HPP '.strtoupper($type).' · '.$reference,
                'metadata' => ['f10_source_sha256' => $p['source_sha256']],
            ], array_map(static fn (array $line): array => [
                'v11_coa_id' => $line['v11_coa_id'], 'debit' => $line['debit'],
                'credit' => $line['credit'], 'description' => $line['description'],
            ], $p['lines']), $actor);
            if (($gp['status'] ?? '') !== 'DRAFT' || ($gp['idempotent'] ?? false)) {
                throw new InvalidArgumentException('HPP membutuhkan GP DRAFT baru, bukan jurnal historis.');
            }
            $id = (string) Str::ulid();
            DB::table(self::EVENTS)->insert([
                'id' => $id, 'source_type' => strtoupper($type), 'reference_id' => $reference,
                'company_code' => $s['company_code'], 'outlet_id' => $s['outlet_id'],
                'business_date' => $s['business_date'], 'marking' => 'UNMARKING', 'status' => 'DRAFT',
                'source_fingerprint' => $p['source_sha256'],
                'source_snapshot' => json_encode(['source' => $s, 'posting_mode' => $p['posting_mode']], JSON_THROW_ON_ERROR),
                'general_posting_id' => $gp['general_posting_id'],
                'posted_journal_id' => null, 'reversal_journal_id' => null,
                'review_reason' => 'F10: bukti sumber dan nilai dikonfirmasi saat preview',
                'created_by_user_id' => $actor, 'created_at' => now(), 'updated_at' => now(),
            ]);
            return ['event_id' => $id, 'general_posting_id' => $gp['general_posting_id'],
                'status' => 'DRAFT', 'gl_posted' => false];
        }, 3);
    }

    private function mappedAccount(string $company, string $outlet, string $role): object
    {
        $id = DB::table(self::MAPS)->where('company_code', $company)->where('outlet_id', $outlet)
            ->where('role', $role)->where('is_active', true)->value('v11_coa_id');
        if (!$id) throw new InvalidArgumentException('Mapping CoA '.$role.' belum lengkap untuk outlet.');
        return $this->validAccount($company, (string) $id, $role);
    }

    private function validAccount(string $company, string $id, string $role): object
    {
        $this->assertRole($role);
        $account = DB::table('finance_v11_company_coas')->where('company_code', $company)
            ->where('id', $id)->where('is_active', true)->where('is_postable', true)
            ->where('is_header', false)->first(['id', 'code', 'name', 'account_type', 'normal_balance']);
        if (!$account || !in_array(strtoupper((string) $account->account_type), self::ROLES[$role], true)
            || !in_array(strtoupper((string) $account->normal_balance), ['DEBIT', 'CREDIT'], true)) {
            throw new InvalidArgumentException('Akun V11 tidak postable/beda PT atau kategori tidak sesuai '.$role.'.');
        }
        return $account;
    }

    private function assertRole(string $role): void
    {
        if (!array_key_exists($role, self::ROLES)) throw new InvalidArgumentException('Role HPP tidak valid.');
    }

    private function requireSchema(): void
    {
        foreach ([self::MAPS, self::EVENTS, 'finance_v11_company_coas', 'finance_f03_gp_v11_draft_lines'] as $table) {
            if (!Schema::hasTable($table)) throw new InvalidArgumentException('Skema F10/F03 belum tersedia: '.$table);
        }
    }
}
