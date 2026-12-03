<?php

namespace App\Services\Cogs\V10;

use App\Models\Cogs\V10\GlobalRecipe;
use App\Services\Support\SimpleXlsxService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * I06: Global Recipe XLSX round-trip. This does not access legacy cogs_recipes.
 * Import upserts by recipe_code + SKU, preserving unspecified existing ingredients.
 * Published snapshots are NEVER modified; a changed published recipe creates a draft.
 */
final class GlobalRecipeSpreadsheetI06Service
{
    private const MAX_ROWS = 20000;
    private const MAX_ITEMS = 200;
    private const HEADERS = [
        'recipe_code', 'recipe_name', 'target_status', 'effective_from', 'effective_to',
        'yield_quantity', 'recipe_notes', 'ingredient_sku_code', 'ingredient_sku_name',
        'input_quantity', 'input_uom_code', 'waste_percentage', 'ingredient_notes',
    ];

    public function __construct(
        private readonly SimpleXlsxService $xlsx,
        private readonly GlobalRecipeService $recipes,
        private readonly RecipeUomResolver $resolver,
    ) {}

    public function template(): Response
    {
        return $this->xlsx->downloadWorkbook('template_master_recipe_global_i06.xlsx', [
            ['name' => 'DATA RECIPE', 'rows' => [self::HEADERS]],
            ...$this->references(),
            ['name' => 'PETUNJUK', 'rows' => $this->instructions()],
        ]);
    }

    public function export(array $filters = []): Response
    {
        $query = GlobalRecipe::query()->with(['latestVersion.items.sku', 'latestVersion.items.inputUom']);
        if (! ($filters['include_archived'] ?? false)) {
            $query->where('is_archived', false);
        }
        if (trim((string) ($filters['q'] ?? '')) !== '') {
            $term = '%'.addcslashes(trim((string) $filters['q']), '%_\\').'%';
            $query->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('recipe_code', 'like', $term));
        }
        $rows = [self::HEADERS];
        foreach ($query->orderBy('name')->orderBy('id')->get() as $recipe) {
            $version = $recipe->latestVersion;
            if (! $version) {
                continue;
            }
            foreach ($version->items->sortBy('sort_order') as $item) {
                $rows[] = [
                    $recipe->recipe_code, $version->name, 'DRAFT',
                    $version->effective_from?->format('Y-m-d') ?? '',
                    $version->effective_to?->format('Y-m-d') ?? '',
                    (string) $version->yield_quantity, (string) ($version->notes ?? ''),
                    (string) ($item->sku?->sku_code ?? ''), (string) ($item->sku?->name ?? ''),
                    (string) $item->input_quantity, (string) ($item->inputUom?->code ?? ''),
                    (string) $item->waste_percentage, (string) ($item->notes ?? ''),
                ];
            }
        }
        return $this->xlsx->downloadWorkbook('export_master_recipe_global_'.now()->format('Ymd_His').'.xlsx', [
            ['name' => 'DATA RECIPE', 'rows' => $rows],
            ...$this->references(),
            ['name' => 'PETUNJUK', 'rows' => $this->instructions()],
        ]);
    }

    public function import(UploadedFile $file, string $actorId, bool $previewOnly = true): array
    {
        try {
            $worksheets = $this->xlsx->readWorksheets($file);
            $sheet = collect($worksheets)->first(fn ($row) => mb_strtoupper(trim((string) ($row['name'] ?? ''))) === 'DATA RECIPE');
            if (! $sheet) {
                throw new InvalidArgumentException('Worksheet DATA RECIPE wajib ada. Gunakan template Recipe Global I06.');
            }
            $rawRows = array_values((array) ($sheet['rows'] ?? []));
            if (count($rawRows) < 2) {
                throw new InvalidArgumentException('DATA RECIPE kosong atau header tidak ditemukan.');
            }
            if (count($rawRows) - 1 > self::MAX_ROWS) {
                throw new InvalidArgumentException('Maksimal '.self::MAX_ROWS.' baris ingredient per file.');
            }
            $headers = array_map(fn ($v) => mb_strtolower(trim((string) $v)), (array) $rawRows[0]);
            foreach (self::HEADERS as $required) {
                if (! in_array($required, $headers, true) || count(array_keys($headers, $required, true)) !== 1) {
                    throw new InvalidArgumentException("Header {$required} wajib ada dan tidak boleh duplikat.");
                }
            }
            $offset = array_flip($headers);
        } catch (Throwable $e) {
            return $this->result([], [['row' => 1, 'recipe_code' => '', 'message' => $e->getMessage()]], $previewOnly);
        }

        $groups = [];
        $errors = [];
        $processed = 0;
        foreach (array_slice($rawRows, 1) as $index => $raw) {
            $line = $index + 2;
            $row = [];
            foreach (self::HEADERS as $key) {
                $row[$key] = trim((string) ($raw[$offset[$key]] ?? ''));
            }
            if (count(array_filter($row, fn ($v) => $v !== '')) === 0) {
                continue;
            }
            $processed++;
            $code = mb_strtoupper($row['recipe_code']);
            if ($code === '') {
                $errors[] = ['row' => $line, 'recipe_code' => '', 'message' => 'recipe_code wajib terisi (kunci upsert).'];
                continue;
            }
            $groups[$code] ??= [];
            $groups[$code][] = ['line' => $line, 'data' => $row];
        }

        $outcomes = [];
        foreach ($groups as $code => $rows) {
            try {
                // No partial writes: a group passes all validations before transaction.
                $candidate = $this->prepareGroup($code, $rows);
                if ($previewOnly) {
                    $outcomes[] = $this->planGroup($candidate);
                } else {
                    $outcomes[] = DB::transaction(function () use ($candidate, $actorId): array {
                        $plan = $this->planGroup($candidate); // Recheck current database at commit.
                        return $this->applyGroup($candidate, $plan, $actorId);
                    }, 3);
                }
            } catch (ValidationException|InvalidArgumentException $e) {
                $message = $e instanceof ValidationException
                    ? implode(' ', collect($e->errors())->flatten()->map(fn ($v) => (string) $v)->all())
                    : $e->getMessage();
                $errors[] = ['row' => $rows[0]['line'], 'recipe_code' => $code, 'message' => $message];
            }
        }
        return $this->result($outcomes, $errors, $previewOnly, $processed);
    }

    private function prepareGroup(string $code, array $rows): array
    {
        if (! preg_match('/^[A-Z0-9][A-Z0-9-]{1,47}$/D', $code)) {
            throw new InvalidArgumentException('Format recipe_code tidak valid atau melebihi 48 karakter.');
        }
        if (count($rows) > self::MAX_ITEMS) {
            throw new InvalidArgumentException('Maksimal '.self::MAX_ITEMS.' bahan per resep.');
        }
        $first = $rows[0]['data'];
        $name = $first['recipe_name'];
        if (mb_strlen($name) < 2 || mb_strlen($name) > 180) {
            throw new InvalidArgumentException('recipe_name harus 2–180 karakter.');
        }
        $status = mb_strtoupper($first['target_status']);
        if (! in_array($status, ['', 'DRAFT', 'KEEP'], true)) {
            throw new InvalidArgumentException('target_status hanya DRAFT/KEEP; publish gunakan aksi Publish pada UI agar histori aman.');
        }
        $from = $this->dateOrNull($first['effective_from']);
        $to = $this->dateOrNull($first['effective_to']);
        if ($to !== null && ($from === null || $to < $from)) {
            throw new InvalidArgumentException('effective_to harus >= effective_from.');
        }
        $yield = $this->decimal($first['yield_quantity'] ?: '1', true, 8);
        $notes = $this->bounded($first['recipe_notes'], 3000);
        $metaFields = ['recipe_name', 'target_status', 'effective_from', 'effective_to', 'yield_quantity', 'recipe_notes'];
        $skuCodes = [];
        $uomCodes = [];
        foreach ($rows as $record) {
            foreach ($metaFields as $field) {
                if ($record['data'][$field] !== $first[$field]) {
                    throw new InvalidArgumentException("Baris {$record['line']}: metadata {$field} tidak konsisten dalam satu recipe_code.");
                }
            }
            $sku = mb_strtoupper($record['data']['ingredient_sku_code']);
            $uom = mb_strtoupper($record['data']['input_uom_code']);
            if ($sku === '' || $uom === '') {
                throw new InvalidArgumentException("Baris {$record['line']}: SKU dan UOM wajib terisi.");
            }
            if (isset($skuCodes[$sku])) {
                throw new InvalidArgumentException("Baris {$record['line']}: SKU {$sku} duplikat pada recipe_code {$code}; gabungkan bahan dahulu.");
            }
            $skuCodes[$sku] = true;
            $uomCodes[$uom] = true;
        }
        $skus = DB::table('stk_skus')->whereNull('deleted_at')->where('is_active', true)
            ->whereIn('sku_code', array_keys($skuCodes))->get(['id', 'sku_code', 'sku_type'])->keyBy('sku_code');
        $uoms = DB::table('stk_uoms')->whereNull('deleted_at')->where('is_active', true)
            ->whereIn('code', array_keys($uomCodes))->get(['id', 'code'])->keyBy('code');
        $items = [];
        foreach ($rows as $record) {
            $row = $record['data'];
            $skuCode = mb_strtoupper($row['ingredient_sku_code']);
            $uomCode = mb_strtoupper($row['input_uom_code']);
            $sku = $skus->get($skuCode);
            $uom = $uoms->get($uomCode);
            if (! $sku || ! $uom) {
                throw new InvalidArgumentException("Baris {$record['line']}: SKU {$skuCode} atau UOM {$uomCode} tidak aktif/tidak ditemukan. Terapkan I02 dan I04 dahulu.");
            }
            if (preg_match('/^RCP-I06-([BK])-/', $code, $typeMatch)
                && mb_strtolower((string) $sku->sku_type) !== ($typeMatch[1] === 'B' ? 'bar' : 'kitchen')) {
                throw new InvalidArgumentException("Baris {$record['line']}: SKU {$skuCode} tidak sesuai tipe resep I06 {$typeMatch[1]}.");
            }
            $qty = $this->decimal($row['input_quantity'], true, 8);
            $waste = $this->decimal($row['waste_percentage'] ?: '0', false, 4);
            if ((float) $waste > 100) {
                throw new InvalidArgumentException("Baris {$record['line']}: waste_percentage >100.");
            }
            // Validates actual active conversion graph; cannot rely solely on offline I04.
            $this->resolver->resolve((string) $sku->id, (string) $uom->id, $qty, $waste);
            $items[] = [
                'sku_id' => (string) $sku->id, 'input_uom_id' => (string) $uom->id,
                'quantity' => $qty, 'waste_percentage' => $waste,
                'notes' => $this->bounded($row['ingredient_notes'], 500),
            ];
        }
        return ['code' => $code, 'name' => $name, 'effective_from' => $from, 'effective_to' => $to,
            'yield_quantity' => $yield, 'notes' => $notes, 'items' => $items, 'row_count' => count($rows)];
    }

    private function planGroup(array $candidate): array
    {
        $code = $candidate['code'];
        $master = GlobalRecipe::query()->where('recipe_code', $code)->first();
        if (! $master) {
            if (! preg_match('/^RCP-I06-[BK]-[0-9A-F]{16}$/D', $code)) {
                throw new InvalidArgumentException('recipe_code belum ada. Untuk resep baru gunakan kode RCP-I06-[B/K]-16 karakter heksadesimal dari master I06; kode lain hanya untuk update hasil Export.');
            }
            return ['recipe_code' => $code, 'action' => 'created', 'rows' => $candidate['row_count']];
        }
        if ($master->is_archived) {
            throw new InvalidArgumentException('Recipe archived tidak boleh diubah dengan import.');
        }
        $latest = $master->versions()->orderByDesc('version_no')->first();
        if (! $latest) {
            throw new InvalidArgumentException('Recipe master tanpa versi: perbaikan data manual diperlukan.');
        }
        $latest->load('items');
        $existing = $latest->items->map(fn ($item) => [
            'sku_id' => (string) $item->sku_id,
            'input_uom_id' => (string) $item->input_uom_id,
            'quantity' => (string) $item->input_quantity,
            'waste_percentage' => (string) $item->waste_percentage,
            'notes' => $item->notes,
        ])->all();
        $merged = $existing;
        foreach ($candidate['items'] as $input) {
            $found = false;
            foreach ($merged as &$old) {
                if ($old['sku_id'] === $input['sku_id']) {
                    $old = $input;
                    $found = true;
                    break;
                }
            }
            unset($old);
            if (! $found) {
                $merged[] = $input;
            }
        }
        if (count($merged) > self::MAX_ITEMS) {
            throw new InvalidArgumentException('Hasil merge melebihi 200 SKU; import tidak menghapus bahan yang tidak dicantumkan.');
        }
        $payload = $candidate;
        $payload['items'] = $merged;
        $same = $candidate['name'] === (string) $latest->name
            && $candidate['effective_from'] === $latest->effective_from?->format('Y-m-d')
            && $candidate['effective_to'] === $latest->effective_to?->format('Y-m-d')
            && $candidate['yield_quantity'] === $this->decimal((string) $latest->yield_quantity, true, 8)
            && $candidate['notes'] === $this->bounded((string) ($latest->notes ?? ''), 3000)
            && $this->signature($existing) === $this->signature($merged);
        return ['recipe_code' => $code, 'action' => $same ? 'skipped' : 'updated',
            'rows' => $candidate['row_count'], 'recipe_id' => (string) $master->id,
            'version_id' => (string) $latest->id, 'version_status' => (string) $latest->status,
            'lock_version' => (int) $latest->lock_version, 'payload' => $payload];
    }

    private function applyGroup(array $candidate, array $plan, string $actorId): array
    {
        if ($plan['action'] === 'skipped') {
            return $plan;
        }
        $payload = [
            'name' => $candidate['name'], 'yield_quantity' => $candidate['yield_quantity'],
            'effective_from' => $candidate['effective_from'], 'effective_to' => $candidate['effective_to'],
            'notes' => $candidate['notes'], 'items' => $plan['payload']['items'] ?? $candidate['items'],
        ];
        if ($plan['action'] === 'created') {
            $created = $this->recipes->create($payload, $actorId);
            DB::table('cogs_v10_global_recipes')->where('id', $created['id'])
                ->update(['recipe_code' => $candidate['code'], 'updated_at' => now()]);
            $plan['recipe_id'] = $created['id'];
            return $plan;
        }
        $versionId = $plan['version_id'];
        $lock = $plan['lock_version'];
        if ($plan['version_status'] === 'published') {
            $cloned = $this->recipes->cloneVersion($plan['recipe_id'], $versionId, $actorId);
            $versionId = (string) $cloned['selected_version']['id'];
            $lock = (int) $cloned['selected_version']['lock_version'];
            // A published period cannot be inherited into an edited draft by accident.
            $payload['effective_from'] = null;
            $payload['effective_to'] = null;
        } elseif ($plan['version_status'] !== 'draft') {
            throw new InvalidArgumentException('Versi terakhir tidak dapat ditulis: '.$plan['version_status']);
        }
        $this->recipes->updateDraft($plan['recipe_id'], $versionId, [...$payload, 'lock_version' => $lock], $actorId);
        $plan['version_id'] = $versionId;
        return $plan;
    }

    private function signature(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            $result[(string) $item['sku_id']] = [
                'uom' => (string) $item['input_uom_id'],
                'qty' => $this->decimal((string) $item['quantity'], true, 8),
                'waste' => $this->decimal((string) $item['waste_percentage'], false, 4),
                'notes' => $this->bounded((string) ($item['notes'] ?? ''), 500),
            ];
        }
        ksort($result);
        return $result;
    }

    private function decimal(string $raw, bool $positive, int $scale): string
    {
        if (! preg_match('/^(?:0|[1-9][0-9]{0,15})(?:\.[0-9]{1,8})?$/D', $raw)) {
            throw new InvalidArgumentException('Bilangan harus positif dan maksimal 8 angka desimal tanpa separator ribuan: '.$raw);
        }
        if (strlen(explode('.', $raw)[1] ?? '') > $scale || ($positive && (float) $raw <= 0)) {
            throw new InvalidArgumentException('Qty/waste/yield tidak memenuhi batas angka: '.$raw);
        }
        $value = rtrim(rtrim($raw, '0'), '.');
        // Preserve integer trailing zeros (e.g. 100 -> 100, not 1).
        if (! str_contains($raw, '.')) {
            return $raw;
        }
        return $value === '' ? '0' : $value;
    }

    private function dateOrNull(string $value): ?string
    {
        if ($value === '') return null;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (! $date || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Tanggal harus YYYY-MM-DD: '.$value);
        }
        return $value;
    }

    private function bounded(string $value, int $max): ?string
    {
        $value = trim($value);
        if (mb_strlen($value) > $max) {
            throw new InvalidArgumentException("Catatan melebihi {$max} karakter.");
        }
        return $value === '' ? null : $value;
    }

    private function references(): array
    {
        $skuRows = [['sku_code', 'sku_name', 'base_uom_code', 'is_active']];
        foreach (DB::table('stk_skus as s')->leftJoin('stk_uoms as u', 'u.id', '=', 's.base_uom_id')
            ->whereNull('s.deleted_at')->orderBy('s.sku_code')->get(['s.sku_code', 's.name', 'u.code as base', 's.is_active']) as $sku) {
            $skuRows[] = [(string) $sku->sku_code, (string) $sku->name, (string) $sku->base, $sku->is_active ? 'TRUE' : 'FALSE'];
        }
        $uomRows = [['uom_code', 'uom_name', 'is_active']];
        foreach (DB::table('stk_uoms')->whereNull('deleted_at')->orderBy('code')->get(['code', 'name', 'is_active']) as $uom) {
            $uomRows[] = [(string) $uom->code, (string) $uom->name, $uom->is_active ? 'TRUE' : 'FALSE'];
        }
        return [['name' => 'MASTER SKU', 'rows' => $skuRows], ['name' => 'MASTER UOM', 'rows' => $uomRows]];
    }

    private function instructions(): array
    {
        return [
            ['PETUNJUK MASTER RECIPE GLOBAL I06'],
            ['1', 'Edit DATA RECIPE saja. Kunci upsert adalah recipe_code + ingredient_sku_code.'],
            ['2', 'Semua baris satu recipe_code wajib mempunyai metadata recipe yang sama. Maksimal 200 bahan per recipe.'],
            ['3', 'Import hanya membuat/memperbarui DRAFT; PUBLISHED tidak diubah dan akan di-clone ke draft baru bila konten berubah.'],
            ['4', 'Bahan yang tidak tercantum pada file tidak dihapus dari recipe yang sudah ada. Export lalu edit untuk round-trip.'],
            ['5', 'Lakukan Preview sebelum Import. Preview memeriksa SKU aktif, UOM aktif, serta jalur konversi pada database saat itu.'],
            ['6', 'Jika I06 Master menyebut HOLD, jangan pindahkan langsung ke DATA RECIPE sebelum semua ingredient valid.'],
            ['7', 'Saat versi published berubah, import menciptakan draft baru tanpa periode efektif; publish dari UI setelah review.'],
            ['8', 'Untuk resep baru, recipe_code harus RCP-I06-[B/K]-16 digit hex dari master; update resep lain harus menggunakan recipe_code hasil Export.'],
        ];
    }

    private function result(array $outcomes, array $errors, bool $previewOnly, int $processed = 0): array
    {
        $count = fn ($action) => count(array_filter($outcomes, fn ($row) => $row['action'] === $action));
        return ['preview_only' => $previewOnly, 'processed' => $processed, 'recipes' => count($outcomes) + count($errors),
            'created' => $count('created'), 'updated' => $count('updated'), 'skipped' => $count('skipped'),
            'failed' => count($errors), 'error_count' => count($errors),
            'outcomes' => array_slice($outcomes, 0, 200), 'errors' => array_slice($errors, 0, 200),
            'note' => 'Import hanya upsert draft Recipe Global, tanpa publish, hapus bahan lain, atau mutasi transaksi historis.'];
    }
}
