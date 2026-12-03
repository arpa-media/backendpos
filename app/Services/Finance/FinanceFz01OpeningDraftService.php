<?php

namespace App\Services\Finance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

/**
 * Opening balances are a reviewed, balanced GP draft; never a direct GL write.
 * One source identity per PT/outlet/opening period prevents duplicated imports.
 */
final class FinanceFz01OpeningDraftService
{
    public function options(string $company): array
    {
        $this->schemaReady();
        $this->assertCompany($company);
        $accounts = DB::table('finance_v11_company_coas')
            ->where('company_code', $company)->where('is_active', true)
            ->where('is_postable', true)->where('is_header', false)
            ->orderBy('code')->get(['id','code','name','account_type','normal_balance']);
        return ['company_code' => $company, 'accounts' => $accounts->all(),
            'account_count' => $accounts->count(), 'mode' => 'GENERAL_POSTING_DRAFT_ONLY'];
    }

    public function stage(array $data, ?string $actor): array
    {
        $this->schemaReady();
        $company = strtoupper(trim((string) $data['company_code']));
        $this->assertCompany($company);
        $period = (string) $data['period_ym'];
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $period.'-01');
        if (!$start || $start->format('Y-m') !== $period) throw new InvalidArgumentException('Periode pembukaan harus YYYY-MM valid.');
        $date = $start->subDay()->toDateString();
        $outlet = trim((string) ($data['outlet_id'] ?? '')) ?: null;
        if ($outlet !== null) {
            $mapped = DB::table('finance_outlet_company_mappings')->where('outlet_id', $outlet)
                ->where('company_code', $company)->where('is_active', true)->exists();
            if (!$mapped) throw new InvalidArgumentException('Outlet tidak dipetakan aktif ke PT ini.');
        }

        $rows = (array) ($data['lines'] ?? []);
        if (count($rows) < 2 || count($rows) > 100) throw new InvalidArgumentException('Saldo awal memerlukan 2–100 baris.');
        $seen = []; $debit = 0; $credit = 0; $lines = [];
        foreach ($rows as $index => $row) {
            $id = strtoupper(trim((string) ($row['v11_coa_id'] ?? '')));
            if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $id)) throw new InvalidArgumentException('ID akun V11 salah pada baris '.($index+1));
            if (isset($seen[$id])) throw new InvalidArgumentException('Satu akun hanya boleh satu baris saldo awal.');
            $seen[$id] = true;
            $dr = self::cents($row['debit'] ?? null);
            $cr = self::cents($row['credit'] ?? null);
            if (($dr <= 0 && $cr <= 0) || ($dr > 0 && $cr > 0)) throw new InvalidArgumentException('Setiap baris harus debit ATAU kredit positif.');
            $debit += $dr; $credit += $cr;
            $lines[] = ['v11_coa_id' => $id, 'debit' => self::decimal($dr),
                'credit' => self::decimal($cr), 'description' => 'Saldo awal '.$period];
        }
        if ($debit <= 0 || $debit !== $credit) throw new InvalidArgumentException('Total debit dan kredit saldo awal wajib balance sampai sen.');
        $accounts = DB::table('finance_v11_company_coas')->where('company_code', $company)
            ->whereIn('id', array_keys($seen))->where('is_active', true)
            ->where('is_postable', true)->where('is_header', false)->pluck('id')->all();
        if (count($accounts) !== count($seen)) throw new InvalidArgumentException('Terdapat CoA nonpostable, nonaktif, atau bukan milik PT ini.');

        // If a posted ledger already exists for an account before the chosen
        // opening period, another opening would double-count history.
        $prior = DB::table('finance_pt_journal_lines as l')
            ->join('finance_pt_journal_entries as j', fn ($join) => $join->on('j.id', '=', 'l.journal_entry_id')->on('j.company_code', '=', 'l.company_code'))
            ->where('j.company_code', $company)->where('j.status', 'POSTED')
            ->where('j.journal_date', '<', $start->toDateString())
            ->whereIn('l.company_coa_id', array_keys($seen))
            ->when($outlet, fn ($q) => $q->where('j.outlet_id', $outlet), fn ($q) => $q->whereNull('j.outlet_id'))
            ->exists();
        if ($prior) throw new InvalidArgumentException('Akun sudah memiliki histori GL sebelum periode ini. Gunakan saldo histori, bukan input saldo awal kedua.');

        $hash = hash('sha256', 'FZ01:OPENING:'.$company.':'.($outlet ?? 'PT').':'.$period);
        $identity = 'ERP_F12C_MANUAL:MANUAL:'.$hash;
        $key = 'ERP11:'.$company.':'.($outlet ?? 'PT').':MANUAL:'.hash('sha256', $identity);
        $existing = DB::table('finance_general_postings')->where('source_key', $key)->first(['id','status']);
        if ($existing) throw new InvalidArgumentException('Draft/jurnal saldo awal sudah tersedia ('.$existing->status.'). Lihat General Posting; tidak dibuat ulang.');

        return app(FinanceGeneralPostingService::class)->stageNativeV11System([
            'source_key' => $key,
            'source_identity' => $identity,
            'source_code' => 'ERP11_MANUAL',
            'source_module' => 'MANUAL_JOURNAL',
            'reference_no' => 'SALDO-AWAL-'.$company.'-'.$period.($outlet ? '-'.substr($outlet, -6) : ''),
            'company_code' => $company,
            'outlet_id' => $outlet,
            'marking' => 'UNMARKING',
            'business_date' => $date,
            'journal_date' => $date,
            'description' => 'Jurnal saldo awal PT '.$company.' periode '.$period,
            'metadata' => ['purpose' => 'MANUAL', 'fz01' => ['event' => 'OPENING_BALANCE',
                'opening_period' => $period, 'outlet_id' => $outlet, 'staged_by' => $actor]],
        ], $lines, $actor) + [
            'opening_period' => $period, 'journal_date' => $date,
            'gl_posted' => false, 'database_writes' => 'GP_DRAFT_ONLY',
        ];
    }

    private function schemaReady(): void
    {
        foreach (['finance_general_postings', 'finance_f03_gp_v11_draft_lines', 'finance_v11_company_coas',
            'finance_pt_journal_entries', 'finance_pt_journal_lines', 'finance_outlet_company_mappings'] as $table) {
            if (!Schema::hasTable($table)) throw new RuntimeException('Prasyarat saldo awal FZ01 tidak ada: '.$table);
        }
    }
    private function assertCompany(string $company): void
    {
        if (!in_array($company, ['BKJB','MDMF'], true)) throw new InvalidArgumentException('Finance TKJ mendukung BKJB/MDMF; APB melalui Housemade.');
    }
    private static function cents(mixed $v): int
    {
        $text = trim((string) ($v ?? '0'));
        if (!preg_match('/^([0-9]{1,13})(?:\.([0-9]{1,2}))?$/D', $text, $m)) {
            throw new InvalidArgumentException('Nominal saldo awal harus angka positif maksimal dua desimal.');
        }
        return ((int) $m[1])*100 + (int) str_pad($m[2] ?? '', 2, '0');
    }
    private static function decimal(int $v): string
    {
        return intdiv($v, 100).'.'.str_pad((string) ($v % 100), 2, '0', STR_PAD_LEFT);
    }
}
