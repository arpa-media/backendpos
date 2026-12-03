<?php

namespace App\Services\Finance;

use App\Support\Finance\FinanceScopeResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** FZ10: one treasury event, one GP DRAFT, four V11 lines, two clearing legs. */
final class Fz10BookTransferClearingService
{
    private const MAP = 'finance_fz10_book_transfer_clearing_maps';
    private const AUDIT = 'finance_fz10_book_transfer_map_audits';
    private const EVIDENCE = 'finance_fz10_book_transfer_evidence';

    public function __construct(
        private readonly FinanceF12BNativeCoaService $nativeCoa,
        private readonly FinanceScopeResolver $scope,
    ) {}

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['book_transfer' => [$message]]);
    }

    private function ready(): void
    {
        foreach ([self::MAP, self::AUDIT, self::EVIDENCE, 'finance_v11_company_coas',
            'finance_treasury_transactions', 'finance_general_postings'] as $table) {
            if (! Schema::hasTable($table)) $this->fail('Migrasi FZ10 belum tersedia: '.$table);
        }
    }

    private function company(string $value): string
    {
        $company = strtoupper(trim($value));
        $this->scope->resolve($company, null);
        if (! in_array($company, ['BKJB', 'MDMF'], true)) {
            $this->fail('Writer GP V11 Book Transfer baru disertifikasi untuk BKJB/MDMF. APB ditahan.');
        }
        return $company;
    }

    private function candidates(string $company): array
    {
        return DB::table('finance_v11_company_coas')
            ->where('company_code', $company)->where('is_active', true)
            ->where('is_header', false)->where('is_postable', true)
            ->where('account_type', 'ASSET')
            ->where('name', 'like', '%Ayat Silang%')
            ->orderBy('code')->limit(31)->get(['id', 'code', 'name'])
            ->filter(fn ($row) => preg_match('/AYAT\s+SILANG/ui', (string) $row->name) === 1)
            ->values()->map(fn ($row) => (array) $row)->all();
    }

    public function mapping(string $company): array
    {
        $this->ready();
        $company = $this->company($company);
        $current = DB::table(self::MAP)->where('company_code', $company)->first(['clearing_coa_id']);
        $choices = $this->candidates($company);
        return ['company_code' => $company, 'clearing_coa_id' => $current?->clearing_coa_id,
            'candidates' => $choices, 'ready' => $current !== null
                && collect($choices)->contains(fn ($x) => (string) $x['id'] === (string) $current->clearing_coa_id)];
    }

    public function save(string $company, string $coaId, ?string $actor): array
    {
        $this->ready();
        $company = $this->company($company);
        return DB::transaction(function () use ($company, $coaId, $actor): array {
            $candidate = collect($this->candidates($company))
                ->first(fn ($c) => (string) $c['id'] === $coaId);
            if (! $candidate) $this->fail('Pilih CoA V11 Ayat Silang ASSET aktif, detail dan postable sesuai PT.');
            $this->nativeCoa->account($company, $coaId, ['ASSET']);
            $previous = DB::table(self::MAP)->where('company_code', $company)->lockForUpdate()->first();
            if ($previous && (string) $previous->clearing_coa_id === $coaId) {
                return $this->mapping($company);
            }
            DB::table(self::MAP)->updateOrInsert(['company_code' => $company], [
                'clearing_coa_id' => $coaId, 'updated_by_user_id' => $actor,
                'created_at' => $previous?->created_at ?? now(), 'updated_at' => now(),
            ]);
            DB::table(self::AUDIT)->insert([
                'id' => (string) Str::ulid(), 'company_code' => $company,
                'old_coa_id' => $previous?->clearing_coa_id, 'new_coa_id' => $coaId,
                'actor_user_id' => $actor, 'created_at' => now(),
            ]);
            return $this->mapping($company);
        }, 3);
    }

    /** Called only inside FinanceTreasuryService::approve() after locking source. */
    public function plan(object $source): array
    {
        $this->ready();
        if ((string) $source->transaction_type !== 'book_transfer'
            || (string) $source->status !== 'SUBMITTED') $this->fail('Book Transfer belum SUBMITTED.');
        $company = $this->company((string) $source->company_code);
        $fromId = (string) $source->from_treasury_account_id;
        $toId = (string) $source->to_treasury_account_id;
        if ($fromId === '' || $toId === '' || $fromId === $toId)
            $this->fail('Rekening asal dan tujuan wajib berbeda dan sama-sama valid.');
        $from = $this->nativeCoa->treasury($company, $fromId, 'BANK');
        $to = $this->nativeCoa->treasury($company, $toId, 'BANK');
        if ((string) $from->id === (string) $to->id) $this->fail('CoA V11 kedua rekening BANK harus berbeda.');
        // Lock PT-level mapping: approvals sharing the same funding bank serialize here.
        $map = DB::table(self::MAP)->where('company_code', $company)->lockForUpdate()->first();
        if (! $map) $this->fail('Mapping CoA Ayat Silang belum disimpan pada PT ini.');
        $clearing = $this->nativeCoa->account($company, (string) $map->clearing_coa_id, ['ASSET']);
        if (! collect($this->candidates($company))->contains(
            fn ($x) => (string) $x['id'] === (string) $clearing->id)) {
            $this->fail('CoA Ayat Silang bukan akun V11 aktif yang diizinkan.');
        }
        if (in_array((string) $clearing->id, [(string) $from->id, (string) $to->id], true))
            $this->fail('Akun Ayat Silang tidak boleh sama dengan rekening bank.');
        $reference = trim((string) $source->reference_number);
        if (mb_strlen($reference) < 8) $this->fail('Referensi bank minimal 8 karakter sebelum approval.');
        if (DB::table('finance_treasury_transactions')
            ->where('company_code', $company)->where('transaction_type', 'book_transfer')
            ->where('from_treasury_account_id', $fromId)->where('reference_number', $reference)
            ->where('id', '<>', $source->id)->where('status', 'APPROVED')->exists()) {
            $this->fail('Referensi bank sudah disetujui untuk rekening asal ini; periksa duplikasi.');
        }
        if (DB::table(self::EVIDENCE)->where('treasury_transaction_id', $source->id)->exists())
            $this->fail('Evidence transfer telah dipakai oleh General Posting lain.');

        $cents = \App\Services\ErpV11\I18PettyCashPostingService::cents((string) $source->amount);
        if ($cents <= 0) $this->fail('Nominal transfer harus positif.');
        $amount = \App\Services\ErpV11\I18PettyCashPostingService::money($cents);
        $label = 'BT '.$source->treasury_number;
        $lines = [
            ['v11_coa_id' => (string) $clearing->id, 'debit' => $amount, 'credit' => '0.00', 'description' => $label.' · asal ke ayat silang'],
            ['v11_coa_id' => (string) $from->id, 'debit' => '0.00', 'credit' => $amount, 'description' => $label.' · bank asal keluar'],
            ['v11_coa_id' => (string) $to->id, 'debit' => $amount, 'credit' => '0.00', 'description' => $label.' · bank tujuan masuk'],
            ['v11_coa_id' => (string) $clearing->id, 'debit' => '0.00', 'credit' => $amount, 'description' => $label.' · ayat silang ke tujuan'],
        ];
        $snapshot = ['pair_id' => (string) $source->id, 'company_code' => $company,
            'bank_reference' => $reference, 'amount' => $amount,
            'from_bank_coa_id' => (string) $from->id,
            'to_bank_coa_id' => (string) $to->id,
            'clearing_coa_id' => (string) $clearing->id, 'lines' => $lines];
        return $snapshot + ['snapshot_sha256' => hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))];
    }

    /** Atomic DB evidence; actual private file is removed by caller upon rollback. */
    public function record(object $source, array $plan, string $gpId,
        UploadedFile $proof, string $path, ?string $actor): void
    {
        if (! str_starts_with($path, 'erp-v11/fz10/')) $this->fail('Storage bukti tidak valid.');
        if (DB::table(self::EVIDENCE)->where('treasury_transaction_id', $source->id)->exists())
            $this->fail('Histori transfer sudah tercatat; tidak boleh membuat GP kedua.');
        DB::table(self::EVIDENCE)->insert([
            'id' => (string) Str::ulid(), 'treasury_transaction_id' => (string) $source->id,
            'general_posting_id' => $gpId, 'company_code' => $plan['company_code'],
            'pair_id' => $plan['pair_id'], 'bank_reference' => $plan['bank_reference'],
            'from_bank_coa_id' => $plan['from_bank_coa_id'], 'to_bank_coa_id' => $plan['to_bank_coa_id'],
            'clearing_coa_id' => $plan['clearing_coa_id'], 'amount' => $plan['amount'],
            'snapshot_sha256' => $plan['snapshot_sha256'],
            'evidence_path' => $path, 'evidence_sha256' => hash_file('sha256', $proof->getRealPath()),
            'created_by_user_id' => $actor, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function summary(string $transactionId): ?array
    {
        if (! Schema::hasTable(self::EVIDENCE)) return null;
        $e = DB::table(self::EVIDENCE)->where('treasury_transaction_id', $transactionId)->first();
        if (! $e) return null;
        return ['pair_id' => (string) $e->pair_id,
            'bank_reference' => (string) $e->bank_reference,
            'clearing_coa_id' => (string) $e->clearing_coa_id,
            'snapshot_sha256' => (string) $e->snapshot_sha256,
            'has_proof' => trim((string) $e->evidence_path) !== '',
            'gp_status' => (string) (DB::table('finance_general_postings')->where('id', $e->general_posting_id)->value('status') ?? 'MISSING'),
        ];
    }

    public function proof(string $transactionId): array
    {
        $this->ready();
        $e = DB::table(self::EVIDENCE)->where('treasury_transaction_id', $transactionId)->first();
        if (! $e || ! str_starts_with((string) $e->evidence_path, 'erp-v11/fz10/')
            || ! Storage::disk('local')->exists((string) $e->evidence_path)) $this->fail('Bukti transfer tidak ditemukan.');
        if (! hash_equals((string) $e->evidence_sha256,
            hash('sha256', Storage::disk('local')->get((string) $e->evidence_path)))) {
            $this->fail('Checksum bukti berubah; akses ditahan.');
        }
        return ['disk' => 'local', 'path' => (string) $e->evidence_path,
            'filename' => 'BT-'.(string) $e->pair_id.'.'.pathinfo((string) $e->evidence_path, PATHINFO_EXTENSION)];
    }
}
