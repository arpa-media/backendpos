<?php

declare(strict_types=1);

namespace App\Services\ErpRaV1;

use App\Services\Finance\FinanceGeneralPostingService;
use App\Support\Finance\FinanceScopeResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * HF03-A: V11-only adapter for I20-B/C/D economic GP drafts.
 * Does not create a GL journal and cannot activate PT single-writer cutover.
 */
final class ErpRaV1I20NativeDraftAdapter
{
    private const MODULES = ['BIAYA', 'TRANSFER'];

    public function __construct(
        private readonly FinanceGeneralPostingService $general,
        private readonly FinanceScopeResolver $scopeResolver,
    ) {}

    public function prepare(string $company, ?string $outlet, array $lines): array
    {
        $company = strtoupper(trim($company));
        if (!in_array($company, ['BKJB', 'MDMF'], true)) {
            throw new InvalidArgumentException('Native I20 draft hanya untuk BKJB/MDMF.');
        }
        if (!Schema::hasTable('finance_v11_company_coas')) {
            throw new InvalidArgumentException('CoA V11 belum tersedia.');
        }
        $scope = $this->scopeResolver->resolve($company, $outlet);
        if (count($lines) < 2 || count($lines) > 100) {
            throw new InvalidArgumentException('Draft V11 harus terdiri dari 2–100 baris.');
        }
        $items = []; $debit = 0; $credit = 0;
        foreach (array_values($lines) as $i => $line) {
            $id = trim((string) ($line['v11_coa_id'] ?? ''));
            $coa = DB::table('finance_v11_company_coas')
                ->where('id', $id)->where('company_code', $company)
                ->where('is_active', true)->where('is_postable', true)
                ->where('is_header', false)->first(['id', 'code', 'name', 'account_type',
                    'account_group', 'sub_group', 'detail_account', 'normal_balance']);
            if (!$coa) throw new InvalidArgumentException('Baris '.($i + 1).': CoA V11 tidak aktif/postable pada PT.');
            $d = self::cents($line['debit'] ?? '0.00');
            $c = self::cents($line['credit'] ?? '0.00');
            if (($d > 0 && $c > 0) || ($d === 0 && $c === 0)) {
                throw new InvalidArgumentException('Baris '.($i + 1).': pilih hanya salah satu debit/credit.');
            }
            $memo = trim((string) ($line['description'] ?? ''));
            if (mb_strlen($memo) > 2000) throw new InvalidArgumentException('Memo jurnal terlalu panjang.');
            $type = strtoupper((string) $coa->account_type);
            $name = mb_strtolower(implode(' ', [(string) $coa->name,
                (string) $coa->account_group, (string) $coa->sub_group,
                (string) $coa->detail_account]));
            $bankLike = preg_match('/\b(bank|bca|bni|bri|mandiri|cimb|ocbc|permat[a]?|danamon|panin|gopay)\b/iu', $name) === 1;
            $memoLower = mb_strtolower($memo);
            if ((str_contains($memoLower, 'biaya') && !str_contains($memoLower, 'utang biaya'))
                && $bankLike) {
                throw new InvalidArgumentException('Rekening BANK tidak boleh dipakai sebagai biaya/aset. Perbaiki Mapping COA V11.');
            }
            if (str_contains($memoLower, 'biaya reimburse')
                && !in_array($type, ['ASSET', 'EXPENSE', 'OTHER_EXPENSE', 'COGS'], true)) {
                throw new InvalidArgumentException('Reimburse wajib memakai akun V11 biaya/aset yang benar.');
            }
            if ((str_contains($memoLower, 'utang') || str_contains($memoLower, 'hutang'))
                && $type !== 'LIABILITY') {
                throw new InvalidArgumentException('Baris Utang/AP wajib memakai akun V11 LIABILITY.');
            }
            if ($d > 0 && str_contains($memoLower, 'uang muka pembelian')
                && ($bankLike || $type !== 'ASSET' || !str_contains($name, 'uang muka'))) {
                throw new InvalidArgumentException('Debit uang muka harus memakai akun V11 Uang Muka, bukan BANK.');
            }
            $items[] = [
                'v11_coa_id' => (string) $coa->id,
                'debit' => self::money($d), 'credit' => self::money($c),
                'description' => $memo !== '' ? $memo : 'Draft V11 '.($i + 1),
            ];
            $debit += $d; $credit += $c;
        }
        if ($debit === 0 || $debit !== $credit) {
            throw new InvalidArgumentException('Debit dan kredit V11 wajib balance hingga sen.');
        }
        return ['scope' => $scope, 'lines' => $items,
            'total_debit' => self::money($debit), 'total_credit' => self::money($credit)];
    }

    public function stage(array $data, ?string $actor): array
    {
        $company = strtoupper(trim((string) ($data['company_code'] ?? '')));
        $outlet = trim((string) ($data['outlet_id'] ?? '')) ?: null;
        $module = strtoupper(trim((string) ($data['source_module'] ?? '')));
        $identity = trim((string) ($data['source_identity'] ?? ''));
        if (!in_array($module, self::MODULES, true)
            || mb_strlen($identity) > 110
            || preg_match('/^ERP_RA_I20[B-D]:[A-Z_]+:/', $identity) !== 1) {
            throw new InvalidArgumentException('Native V11 adapter hanya untuk sumber I20B/C/D.');
        }
        $prepared = $this->prepare($company, $outlet, (array) ($data['lines'] ?? []));
        $key = 'ERP11:'.$company.':'.($outlet ?: 'PT').':'.$module.':'.hash('sha256', $identity);
        $meta = [
            'v11_i10' => ['source_identity' => $identity, 'category' => $module,
                'v11_lines' => array_map(static fn (array $line): array =>
                    ['v11_coa_id' => $line['v11_coa_id']], $prepared['lines'])],
            'posting_category' => $module, 'v11_native' => 'HF03A_DRAFT_ONLY',
        ];
        $stage = $this->general->stageNativeV11System([
            'source_key' => $key, 'source_code' => 'ERP11_'.$module,
            'source_module' => $module, 'source_identity' => $identity,
            'company_code' => $company, 'outlet_id' => $outlet,
            'business_date' => $data['business_date'],
            'journal_date' => $data['journal_date'] ?? $data['business_date'],
            'marking' => $data['marking'] ?? 'UNMARKING',
            'reference_no' => $data['reference_no'] ?? null,
            'description' => $data['description'], 'metadata' => $meta,
        ], $prepared['lines'], $actor);
        return $stage + ['category' => $module,
            'total_debit' => $prepared['total_debit'],
            'total_credit' => $prepared['total_credit']];
    }

    private static function cents(mixed $value): int
    {
        $text = trim((string) $value);
        if (preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $text) !== 1) {
            throw new InvalidArgumentException('Nominal V11 wajib bilangan positif dua desimal tanpa pembulatan.');
        }
        [$whole, $dec] = array_pad(explode('.', $text, 2), 2, '');
        return (int) $whole * 100 + (int) str_pad($dec, 2, '0');
    }

    private static function money(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
