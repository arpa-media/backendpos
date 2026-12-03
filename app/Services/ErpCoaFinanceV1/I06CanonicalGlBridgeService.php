<?php

namespace App\Services\ErpCoaFinanceV1;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Finance I06: auditable proposal and simulation of I03 -> legacy GL crosswalk.
 * No methods write to finance_general_postings or finance_journal_*.
 * The authoritative writer remains FinanceGeneralPostingService and is NOT armed here.
 */
final class I06CanonicalGlBridgeService
{
    public const MAP = 'finance_v1_i06_canonical_gl_crosswalks';
    public const AUDIT = 'finance_v1_i06_crosswalk_audits';
    public const PERIOD = 'finance_v1_i06_period_controls';
    public const MODULES = ['PENJUALAN', 'BIAYA', 'HPP', 'PERSEDIAAN', 'PAYROLL', 'SETTLEMENT', 'TRANSFER', 'MANUAL', 'OTHER'];

    public function __construct(private readonly I05OutletPaymentMappingService $outlets) {}

    public function ready(string $company): string
    {
        foreach ([self::MAP, self::AUDIT, self::PERIOD, 'finance_chart_of_accounts',
            'finance_v11_company_coas', 'finance_general_postings', 'finance_journal_entries',
            'finance_journal_entry_lines'] as $table) {
            if (! Schema::hasTable($table)) return 'I06_MIGRATION_REQUIRED';
        }
        return $this->outlets->readiness($company);
    }

    public function assertReady(string $company): void
    {
        $status = $this->ready($company);
        if ($status !== 'READY') throw ValidationException::withMessages([
            'setup' => ["CoA bridge {$company}: {$status}. Selesaikan I03, I05 dan I06 migration sebelum review."],
        ]);
    }

    /** @return array<int, string> */
    public function allowed(Request $request, string $company): array
    {
        return $this->outlets->allowedOutlets($request, $company);
    }

    public function catalog(string $company, array $allowed): array
    {
        $status = $this->ready($company);
        $base = [
            'company_code' => $company, 'status' => $status,
            'posting_gate' => 'BLOCKED_PENDING_FINANCE_AND_LIVE_DB_SIGNOFF',
            'read_only_gl' => true, 'modules' => self::MODULES,
            'canonical_coas' => [], 'legacy_coas' => [], 'v11_coas' => [],
            'crosswalks' => [], 'outlets' => [], 'history_sample' => [],
            'count_snapshot' => ['crosswalk_proposals' => 0, 'crosswalk_active' => 0],
        ];
        if ($status !== 'READY') return $base;
        $base['outlets'] = DB::table('outlets')->whereIn('id', $allowed)
            ->where('is_active', true)->orderBy('name')->get(['id', 'name'])->all();
        $base['canonical_coas'] = DB::table(I03CanonicalCoaService::MASTER)
            ->where('company_code', $company)->where('is_header', false)->where('is_postable', true)
            ->where('is_active', true)->where('workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
            ->orderBy('code')->get(['id', 'code', 'name', 'account_type'])->all();
        $base['legacy_coas'] = DB::table('finance_chart_of_accounts')
            ->where('is_active', true)->where('is_postable', true)->orderBy('code')
            ->get(['id', 'code', 'name', 'account_type'])->all();
        $base['v11_coas'] = DB::table('finance_v11_company_coas')
            ->where('company_code', $company)->where('is_active', true)->where('is_postable', true)
            ->where('is_header', false)->orderBy('code')->get(['id', 'code', 'name', 'account_type'])->all();
        $base['crosswalks'] = DB::table(self::MAP.' as m')
            ->join(I03CanonicalCoaService::MASTER.' as c', 'c.id', '=', 'm.canonical_coa_id')
            ->join('finance_chart_of_accounts as l', 'l.id', '=', 'm.legacy_coa_id')
            ->where('m.company_code', $company)->orderBy('c.code')
            ->get(['m.id', 'm.canonical_coa_id', 'm.legacy_coa_id', 'm.v11_coa_id',
                'm.status', 'm.is_active', 'm.code_mismatch', 'm.review_note', 'm.updated_at',
                'c.code as canonical_code', 'c.name as canonical_name',
                'l.code as legacy_code', 'l.name as legacy_name'])->all();
        $base['count_snapshot'] = [
            'crosswalk_proposals' => count($base['crosswalks']),
            'crosswalk_active' => collect($base['crosswalks'])->where('is_active', true)->count(),
        ];
        return $base;
    }

    public function propose(array $data, string $actor): array
    {
        $company = $data['company_code'];
        $this->assertReady($company);
        $canonical = DB::table(I03CanonicalCoaService::MASTER)
            ->where('id', $data['canonical_coa_id'])->where('company_code', $company)
            ->where('workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
            ->where('is_active', true)->where('is_postable', true)->where('is_header', false)
            ->first(['id', 'code', 'name', 'account_type']);
        $legacy = DB::table('finance_chart_of_accounts')
            ->where('id', $data['legacy_coa_id'])->where('is_active', true)->where('is_postable', true)
            ->first(['id', 'code', 'name', 'account_type']);
        if (! $canonical || ! $legacy) throw ValidationException::withMessages([
            'canonical_coa_id' => ['Akun canonical/legacy harus detail postable aktif dan sesuai PT.'],
        ]);
        if ((string) $canonical->account_type !== (string) $legacy->account_type) {
            throw ValidationException::withMessages(['legacy_coa_id' => ['Account type canonical dan legacy berbeda; crosswalk ini tidak boleh otomatis disamakan.']]);
        }
        $v11 = null;
        if (! empty($data['v11_coa_id'])) {
            $v11 = DB::table('finance_v11_company_coas')->where('id', $data['v11_coa_id'])
                ->where('company_code', $company)->where('is_active', true)
                ->where('is_header', false)->where('is_postable', true)
                ->first(['id', 'code', 'account_type']);
            if (! $v11 || (string) $v11->account_type !== (string) $canonical->account_type) {
                throw ValidationException::withMessages(['v11_coa_id' => ['Akun V11 bukan detail postable aktif milik PT yang sama.']]);
            }
        }
        $mismatch = (string) $canonical->code !== (string) $legacy->code
            || ($v11 && (string) $v11->code !== (string) $canonical->code);
        if ($mismatch && ! ($data['acknowledge_code_difference'] ?? false)) {
            throw ValidationException::withMessages(['acknowledge_code_difference' => ['Kode berbeda. Wajib acknowledge dan tulis bukti review Finance/crosswalk 9 Pelengkap.']]);
        }
        $note = trim((string) $data['review_note']);
        if (mb_strlen($note) < 15) throw ValidationException::withMessages([
            'review_note' => ['Catatan sumber keputusan Finance minimum 15 karakter.'],
        ]);
        return DB::transaction(function () use ($company, $canonical, $legacy, $v11, $mismatch, $note, $actor): array {
            $old = DB::table(self::MAP)->where('company_code', $company)
                ->where('canonical_coa_id', $canonical->id)->lockForUpdate()->first();
            if ($old && ($old->status !== 'PROPOSED' || (bool) $old->is_active)) {
                throw ValidationException::withMessages(['canonical_coa_id' => ['Crosswalk sudah melewati PROPOSED. Gunakan prosedur Finance forward-fix terpisah.']]);
            }
            $claimed = DB::table(self::MAP)->where('company_code', $company)
                ->where('legacy_coa_id', $legacy->id)
                ->where('canonical_coa_id', '<>', $canonical->id)->exists();
            if ($claimed) throw ValidationException::withMessages([
                'legacy_coa_id' => ['Akun legacy sudah dipakai crosswalk lain dalam PT ini.'],
            ]);
            $record = ['company_code' => $company, 'canonical_coa_id' => $canonical->id,
                'legacy_coa_id' => $legacy->id, 'v11_coa_id' => $v11?->id,
                'status' => 'PROPOSED', 'is_active' => false, 'code_mismatch' => $mismatch,
                'review_note' => $note, 'updated_by_user_id' => $actor, 'updated_at' => now()];
            if ($old && (string) $old->legacy_coa_id === (string) $legacy->id
                && (string) ($old->v11_coa_id ?? '') === (string) ($v11?->id ?? '')
                && (string) $old->review_note === $note && (bool) $old->code_mismatch === $mismatch) {
                return ['status' => 'UNCHANGED', 'id' => $old->id, 'posting_armed' => false];
            }
            $id = $old?->id ?? (string) Str::ulid();
            if ($old) DB::table(self::MAP)->where('id', $id)->update($record);
            else DB::table(self::MAP)->insert([...$record, 'id' => $id, 'created_at' => now()]);
            DB::table(self::AUDIT)->insert(['id' => (string) Str::ulid(), 'crosswalk_id' => $id,
                'action' => $old ? 'UPDATED' : 'PROPOSED',
                'before_value' => $old ? json_encode((array) $old, JSON_UNESCAPED_UNICODE) : null,
                'after_value' => json_encode($record, JSON_UNESCAPED_UNICODE),
                'actor_user_id' => $actor, 'created_at' => now()]);
            return ['status' => $old ? 'UPDATED' : 'PROPOSED', 'id' => $id, 'posting_armed' => false];
        }, 3);
    }

    public static function cents(mixed $value): int
    {
        $input = trim((string) $value);
        if (! preg_match('/^(?:0|[1-9][0-9]{0,10})(?:\.[0-9]{1,2})?$/', $input)) {
            throw ValidationException::withMessages(['lines' => ['Nominal wajib positif/0, maksimal 11 digit bulat dan 2 desimal, tanpa exponent.']]);
        }
        $parts = explode('.', $input, 2);
        return (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '0', 2, '0');
    }

    public function periodGate(string $company, string $date): array
    {
        $period = substr($date, 0, 7);
        $row = DB::table(self::PERIOD)->where('company_code', $company)->where('period_ym', $period)->first();
        $status = ! $row ? 'MISSING_LOCK_RECORD'
            : ((bool) $row->is_locked ? 'PERIOD_LOCKED'
                : ((string) ($row->approval_reference ?? '') === '' ? 'APPROVAL_REFERENCE_MISSING' : 'OPEN_WITH_REVIEW'));
        return ['period_ym' => $period, 'status' => $status, 'posting_permitted' => false];
    }

    public function preview(array $data, array $allowed, bool $corporate): array
    {
        $company = $data['company_code'];
        $this->assertReady($company);
        $outlet = $data['outlet_id'] ?? null;
        if ($outlet) {
            $this->outlets->requireOutlet($company, $outlet, $allowed);
            $hasAlias = DB::table(I05OutletPaymentMappingService::ALIAS_TABLE)
                ->where('company_code', $company)->where('outlet_id', $outlet)->where('is_active', true)->exists();
            if (! $hasAlias) throw ValidationException::withMessages(['outlet_id' => ['Alias I05 untuk outlet ini belum diverifikasi.']]);
        } elseif (! $corporate) {
            abort(403, 'Preview PT-wide memerlukan corporate scope tanpa outlet lock.');
        }
        $lines = $data['lines'];
        if (count($lines) < 2 || count($lines) > 100) throw ValidationException::withMessages(['lines' => ['Jurnal membutuhkan 2–100 baris.']]);
        $ids = array_map(static fn ($l) => (string) $l['canonical_coa_id'], $lines);
        if (count(array_unique($ids)) < 2) throw ValidationException::withMessages(['lines' => ['Gunakan minimal dua akun canonical yang berbeda.']]);
        $coas = DB::table(I03CanonicalCoaService::MASTER)->where('company_code', $company)
            ->where('is_active', true)->where('is_postable', true)->where('is_header', false)
            ->where('workbook_sha256', I03CanonicalCoaService::WORKBOOK_SHA256)
            ->whereIn('id', $ids)->get(['id', 'code', 'name', 'account_type'])->keyBy('id');
        $bridges = DB::table(self::MAP.' as m')
            ->join('finance_chart_of_accounts as l', 'l.id', '=', 'm.legacy_coa_id')
            ->where('m.company_code', $company)->whereIn('m.canonical_coa_id', $ids)
            ->get(['m.canonical_coa_id', 'm.status', 'm.is_active', 'm.code_mismatch',
                'l.id as legacy_coa_id', 'l.code as legacy_code', 'l.name as legacy_name'])
            ->keyBy('canonical_coa_id');
        $debit = 0; $credit = 0; $preview = [];
        foreach ($lines as $index => $line) {
            $id = (string) $line['canonical_coa_id'];
            $coa = $coas->get($id);
            if (! $coa) throw ValidationException::withMessages(['lines' => ['Baris '.($index + 1).' bukan akun postable aktif PT.']]);
            $d = self::cents($line['debit'] ?? '0');
            $c = self::cents($line['credit'] ?? '0');
            if (($d > 0 && $c > 0) || ($d === 0 && $c === 0)) {
                throw ValidationException::withMessages(['lines' => ['Baris '.($index + 1).' wajib tepat salah satu debit atau kredit.']]);
            }
            $bridge = $bridges->get($id);
            $debit += $d; $credit += $c;
            $preview[] = ['canonical_coa_id' => $id, 'canonical_code' => $coa->code, 'canonical_name' => $coa->name,
                'legacy_coa_id' => $bridge?->legacy_coa_id, 'legacy_code' => $bridge?->legacy_code,
                'crosswalk_status' => $bridge?->status ?? 'MISSING', 'crosswalk_active' => (bool) ($bridge?->is_active ?? false),
                'code_mismatch' => (bool) ($bridge?->code_mismatch ?? false),
                'debit_cents' => $d, 'credit_cents' => $c,
                'description' => (string) ($line['description'] ?? '')];
        }
        if ($debit <= 0 || $debit !== $credit) throw ValidationException::withMessages([
            'lines' => ['Jurnal tidak balance presisi sen. Total debit dan kredit wajib sama dan lebih besar dari 0.'],
        ]);
        $key = 'ERPFIN6:'.$company.':'.($outlet ?: 'PT').':'.$data['source_module'].':'.hash('sha256', $data['source_identity']);
        $v11Key = 'ERP11:'.$company.':'.($outlet ?: 'PT').':'.$data['source_module'].':'.hash('sha256', $data['source_identity']);
        $duplicate = DB::table('finance_general_postings')->whereIn('source_key', [$key, $v11Key])->exists();
        $gate = $this->periodGate($company, $data['business_date']);
        $fingerprint = hash('sha256', json_encode([
            'company' => $company, 'outlet' => $outlet, 'source' => $key,
            'business_date' => $data['business_date'], 'journal_date' => $data['journal_date'],
            'marking' => $data['marking'], 'lines' => $preview,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return [
            'company_code' => $company, 'outlet_id' => $outlet, 'business_date' => $data['business_date'],
            'journal_date' => $data['journal_date'], 'marking' => $data['marking'],
            'source_key' => $key, 'source_fingerprint' => $fingerprint,
            'total_debit_cents' => $debit, 'total_credit_cents' => $credit, 'balanced' => true,
            'source_duplicate_known' => $duplicate, 'period_gate' => $gate,
            'crosswalk_unresolved' => collect($preview)->where('crosswalk_status', 'MISSING')->count(),
            'crosswalk_proposed_only' => collect($preview)->where('crosswalk_status', 'PROPOSED')->count(),
            'forward_lines' => $preview,
            'reversal_preview' => array_map(static fn ($line): array => [
                'canonical_code' => $line['canonical_code'],
                'debit_cents' => $line['credit_cents'], 'credit_cents' => $line['debit_cents'],
            ], $preview),
            'posting_gate' => 'BLOCKED_PENDING_FINANCE_AND_LIVE_DB_SIGNOFF',
            'posting_armed' => false, 'database_writes' => 0,
            'note' => 'Reversal is a preview only; real GL reversals stay in FinanceGeneralPostingService.',
        ];
    }

    public function historySample(string $company, array $allowed, ?string $from, ?string $to): array
    {
        $this->assertReady($company);
        $start = $from ?: CarbonImmutable::now('Asia/Makassar')->subDays(30)->toDateString();
        $end = $to ?: CarbonImmutable::now('Asia/Makassar')->toDateString();
        if ($start > $end || CarbonImmutable::parse($start)->diffInDays(CarbonImmutable::parse($end)) > 31) {
            throw ValidationException::withMessages(['date_from' => ['Audit histori dibatasi maksimum 31 hari per request.']]);
        }
        $journals = DB::table('finance_journal_entries')->where('company_code', $company)
            ->whereIn('outlet_id', $allowed)->where('status', 'POSTED')
            ->whereBetween('business_date', [$start, $end])
            ->whereNull('reversal_of_journal_id')
            ->orderByDesc('business_date')->orderByDesc('id')->limit(20)
            ->get(['id', 'journal_no', 'business_date', 'journal_date', 'outlet_id',
                'marking', 'source_type', 'total_debit', 'total_credit']);
        $ids = $journals->pluck('id')->all();
        $lines = $ids === [] ? collect() : DB::table('finance_journal_entry_lines')
            ->whereIn('journal_entry_id', $ids)->orderBy('line_no')
            ->get(['journal_entry_id', 'account_id', 'account_code', 'debit', 'credit']);
        $usedIds = $lines->pluck('account_id')->unique()->all();
        $mapped = $usedIds === [] ? [] : DB::table(self::MAP)
            ->where('company_code', $company)->whereIn('legacy_coa_id', $usedIds)
            ->pluck('status', 'legacy_coa_id')->all();
        $grouped = $lines->groupBy('journal_entry_id');
        return [
            'company_code' => $company, 'date_from' => $start, 'date_to' => $end,
            'sample_limit' => 20, 'complete_fk_inventory' => false, 'read_only' => true,
            'items' => $journals->map(function ($j) use ($grouped, $mapped): array {
                $journalLines = $grouped->get($j->id, collect());
                return [...(array) $j, 'sampled_line_count' => $journalLines->count(),
                    'unmapped_legacy_lines' => $journalLines->filter(fn ($l) => ! isset($mapped[(string) $l->account_id]))->count(),
                    'account_codes' => $journalLines->pluck('account_code')->unique()->take(12)->values()->all()];
            })->all(),
        ];
    }
}
