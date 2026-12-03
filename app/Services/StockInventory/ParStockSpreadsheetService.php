<?php

namespace App\Services\StockInventory;

use App\Models\StockInventory\ParStock;
use App\Models\StockInventory\StockSku;
use App\Services\Support\SimpleXlsxService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/** ERP-SKU-V1 I03: outlet-scoped, all-or-nothing XLSX upsert. */
final class ParStockSpreadsheetService
{
    private const HEADERS = [
        'outlet_code', 'sku_code', 'sku_name', 'uom_code',
        'par_qty', 'minimum_qty', 'is_active',
    ];

    public function __construct(private readonly SimpleXlsxService $xlsx)
    {
    }

    public function template(string $outletCode): Response
    {
        return $this->xlsx->downloadWorkbook('template_par_stock_'.strtoupper($outletCode).'.xlsx', [
            ['name' => 'DATA PAR STOCK', 'rows' => [self::HEADERS]],
            ['name' => 'PETUNJUK', 'rows' => [
                ['Panduan Import Par Stock per Outlet'],
                ['1', 'Satu file untuk satu outlet aktif yang sedang dipilih; outlet_code harus sesuai.'],
                ['2', 'sku_code harus sudah ada dan aktif pada Data SKU; tidak membuat SKU baru.'],
                ['3', 'minimum_qty wajib berupa angka >= 0; jika sumber benar-benar kosong isi 0.'],
                ['4', 'par_qty kosong: data existing dipertahankan, data baru diisi sebesar minimum_qty.'],
                ['5', 'minimum_qty tidak boleh lebih besar daripada par_qty; konflik ditolak.'],
                ['6', 'uom_code wajib dan harus sama dengan Base UOM SKU; tidak mengonversi satuan otomatis.'],
                ['7', 'Preview bebas tulis; Apply memvalidasi ulang seluruh file dan upsert secara atomik.'],
                ['8', 'Import tidak mengubah Initial Stock, Actual Stock, maupun harga awal.'],
            ]],
        ]);
    }

    public function export(string $outletId, string $outletCode): Response
    {
        $rows = [self::HEADERS];
        $records = ParStock::query()->with(['sku.baseUom'])->where('outlet_id', $outletId)->get()
            ->filter(fn (ParStock $record): bool => $record->sku !== null)
            ->sortBy(fn (ParStock $record): string => (string) $record->sku->sku_code);

        foreach ($records as $record) {
            $rows[] = [
                strtoupper($outletCode),
                (string) $record->sku->sku_code,
                (string) $record->sku->name,
                (string) ($record->sku->baseUom?->code ?? ''),
                (string) $record->par_qty,
                (string) $record->minimum_qty,
                $record->is_active ? 'TRUE' : 'FALSE',
            ];
        }

        return $this->xlsx->download('par_stock_'.strtoupper($outletCode).'_'.now()->format('Ymd_His').'.xlsx', 'DATA PAR STOCK', $rows);
    }

    /** @return array<string,mixed> */
    public function import(UploadedFile $file, string $outletId, string $outletCode, ?string $userId, bool $apply): array
    {
        $worksheet = null;
        foreach ($this->xlsx->readWorksheets($file) as $candidate) {
            if (mb_strtoupper(trim((string) ($candidate['name'] ?? ''))) === 'DATA PAR STOCK') {
                $worksheet = $candidate;
                break;
            }
        }
        if ($worksheet === null) {
            throw new InvalidArgumentException('Worksheet DATA PAR STOCK tidak ditemukan. Gunakan template I03.');
        }
        $rows = array_values($worksheet['rows']);
        if ($rows === []) throw new InvalidArgumentException('Worksheet DATA PAR STOCK kosong.');
        $header = array_map(fn ($value) => mb_strtolower(trim((string) $value)), (array) $rows[0]);
        $indices = [];
        foreach ($header as $position => $field) {
            if (in_array($field, self::HEADERS, true)) {
                if (array_key_exists($field, $indices)) {
                    throw new InvalidArgumentException('Header duplikat: '.$field);
                }
                $indices[$field] = $position;
            }
        }
        foreach (['outlet_code','sku_code','uom_code','minimum_qty'] as $required) {
            if (! isset($indices[$required])) {
                throw new InvalidArgumentException('Header wajib tidak ditemukan: '.$required);
            }
        }
        $items = [];
        $errors = [];
        $seen = [];
        foreach (array_slice($rows, 1) as $offset => $raw) {
            $line = $offset + 2;
            if (! array_filter((array) $raw, fn ($cell): bool => trim((string) $cell) !== '')) continue;
            $item = [];
            foreach ($indices as $field => $position) $item[$field] = trim((string) ($raw[$position] ?? ''));
            $item['sku_code'] = mb_strtoupper($item['sku_code'] ?? '');
            $item['outlet_code'] = mb_strtoupper($item['outlet_code'] ?? '');
            $item['uom_code'] = mb_strtoupper($item['uom_code'] ?? '');
            $item['_line'] = $line;
            if ($item['outlet_code'] !== mb_strtoupper($outletCode)) {
                $errors[] = $this->issue($line, $item['sku_code'], 'outlet_code', 'Kode outlet tidak sesuai outlet aktif ('.strtoupper($outletCode).').');
            }
            if ($item['sku_code'] === '') {
                $errors[] = $this->issue($line, '', 'sku_code', 'Kode SKU wajib diisi.');
            } elseif (isset($seen[$item['sku_code']])) {
                $errors[] = $this->issue($line, $item['sku_code'], 'sku_code', 'SKU duplikat dalam file, baris '.$seen[$item['sku_code']].'.');
            }
            $seen[$item['sku_code']] = $line;
            $items[] = $item;
            if (count($items) > 5000) throw new InvalidArgumentException('Maksimal 5000 baris Par Stock per upload.');
        }
        if ($items === []) throw new InvalidArgumentException('Tidak ada data Par Stock di bawah header.');
        $codes = array_values(array_unique(array_column($items, 'sku_code')));
        $skuMap = StockSku::query()->with('baseUom')->whereIn(DB::raw('UPPER(sku_code)'), $codes)
            ->get()->keyBy(fn (StockSku $sku): string => mb_strtoupper((string) $sku->sku_code));

        foreach ($items as $item) {
            $line = (int) $item['_line'];
            $sku = $skuMap->get($item['sku_code']);
            if (! $sku || ! $sku->is_active) {
                $errors[] = $this->issue($line, $item['sku_code'], 'sku_code', 'SKU tidak ditemukan atau tidak aktif. Import SKU I02 lebih dahulu.');
                continue;
            }
            if (($sku->baseUom?->code ?? '') !== $item['uom_code']) {
                $errors[] = $this->issue($line, $item['sku_code'], 'uom_code', 'UOM import harus sesuai Base UOM SKU: '.($sku->baseUom?->code ?? '-'));
            }
            if ($this->quantity($item['minimum_qty'] ?? '') === null) {
                $errors[] = $this->issue($line, $item['sku_code'], 'minimum_qty', 'Minimum wajib angka >= 0; kosong/teks harus dikoreksi, bukan dianggap 0.');
            }
            if (($item['par_qty'] ?? '') !== '' && $this->quantity($item['par_qty']) === null) {
                $errors[] = $this->issue($line, $item['sku_code'], 'par_qty', 'Par Stock harus angka >= 0 atau kosong untuk mempertahankan nilai existing.');
            }
            if (($item['is_active'] ?? '') !== '' && $this->boolean($item['is_active']) === null) {
                $errors[] = $this->issue($line, $item['sku_code'], 'is_active', 'Gunakan TRUE/FALSE, 1/0, YA/TIDAK, atau AKTIF/NONAKTIF.');
            }
        }
        if ($errors !== []) return $this->invalid($errors, count($items));

        $operation = function (bool $write) use ($items, $skuMap, $outletId, $userId): array {
            $ids = $skuMap->pluck('id')->all();
            $query = ParStock::query()->where('outlet_id', $outletId)->whereIn('sku_id', $ids);
            if ($write) $query->lockForUpdate();
            $existing = $query->get()->keyBy('sku_id');
            $prepared = [];
            $issues = [];
            $counts = ['insert' => 0, 'update' => 0, 'unchanged' => 0];
            foreach ($items as $item) {
                $sku = $skuMap->get($item['sku_code']);
                $current = $existing->get($sku->id);
                $minimum = $this->quantity($item['minimum_qty']);
                $par = ($item['par_qty'] ?? '') === ''
                    ? ($current ? (float) $current->par_qty : $minimum)
                    : $this->quantity($item['par_qty']);
                $active = ($item['is_active'] ?? '') === ''
                    ? ($current ? $current->is_active : true)
                    : $this->boolean($item['is_active']);
                if ($minimum > $par) {
                    $issues[] = $this->issue((int) $item['_line'], $item['sku_code'], 'par_qty',
                        'Minimum '.$minimum.' melebihi Par Stock '.$par.'. Isi par_qty secara eksplisit atau perbarui nilai existing.');
                    continue;
                }
                $changed = ! $current
                    || number_format((float) $current->par_qty, 4, '.', '') !== number_format($par, 4, '.', '')
                    || number_format((float) $current->minimum_qty, 4, '.', '') !== number_format($minimum, 4, '.', '')
                    || $current->is_active !== $active;
                $action = ! $current ? 'insert' : ($changed ? 'update' : 'unchanged');
                $counts[$action]++;
                $prepared[] = compact('sku', 'par', 'minimum', 'active', 'current', 'action');
            }
            if ($issues !== []) return $this->invalid($issues, count($items));
            if ($write) {
                foreach ($prepared as $row) {
                    if ($row['action'] === 'unchanged') continue;
                    $record = $row['current'] ?: new ParStock();
                    if (! $record->exists) {
                        $record->outlet_id = $outletId;
                        $record->sku_id = $row['sku']->id;
                        $record->created_by_user_id = $userId;
                    }
                    $record->par_qty = round($row['par'], 4);
                    $record->minimum_qty = round($row['minimum'], 4);
                    $record->is_active = $row['active'];
                    $record->updated_by_user_id = $userId;
                    $record->save();
                }
            }
            return [
                'status' => 'OK',
                'mode' => $write ? 'APPLY' : 'PREVIEW',
                'summary' => [
                    'total' => count($items),
                    'inserted' => $counts['insert'],
                    'updated' => $counts['update'],
                    'unchanged' => $counts['unchanged'],
                ],
                'sample' => array_slice(array_map(fn (array $item): array => [
                    'sku_code' => $item['sku_code'],
                    'minimum_qty' => (float) $item['minimum_qty'],
                ], $items), 0, 25),
                'errors' => [],
            ];
        };

        return $apply ? DB::transaction(fn (): array => $operation(true), 3) : $operation(false);
    }

    private function quantity(string $raw): ?float
    {
        if ($raw === '' || ! preg_match('/^\d+(?:\.\d{1,4})?$/D', $raw)) return null;
        $value = (float) $raw;
        return is_finite($value) && $value <= 999999999999.9999 ? $value : null;
    }

    private function boolean(string $raw): ?bool
    {
        return match (mb_strtoupper(trim($raw))) {
            'TRUE', '1', 'YA', 'YES', 'AKTIF' => true,
            'FALSE', '0', 'TIDAK', 'NO', 'NONAKTIF' => false,
            default => null,
        };
    }

    private function issue(int $line, string $code, string $field, string $message): array
    {
        return ['row' => $line, 'sku_code' => $code, 'field' => $field, 'message' => $message];
    }

    private function invalid(array $errors, int $rows): array
    {
        return [
            'status' => 'INVALID',
            'mode' => 'PREVIEW_OR_APPLY',
            'summary' => ['total' => $rows, 'errors' => count($errors)],
            'errors' => array_slice($errors, 0, 100),
        ];
    }
}
