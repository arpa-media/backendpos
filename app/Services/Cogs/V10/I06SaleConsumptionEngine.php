<?php

declare(strict_types=1);

namespace App\Services\Cogs\V10;

use App\Models\Cogs\SaleConsumption;
use App\Models\Cogs\SaleConsumptionItem;
use App\Models\Cogs\V10\GlobalRecipeVersion;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockInventory\InventoryBalance;
use App\Models\StockInventory\InventoryMovement;
use App\Services\Cogs\CogsValuationResolverService;
use App\Support\SaleStatuses;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;

/**
 * ERP V10 I06. Opt-in, outlet/date-scoped writer into the EXISTING canonical
 * cogs_sale_consumptions + stk_inventory_movements. No physical stock mutation.
 * Reversal deliberately stays in legacy SaleConsumptionService: it reverses
 * immutable SKU snapshots, not today's recipe/mapping.
 */
final class I06SaleConsumptionEngine
{
    private const MODE = 'cogs_v10_i06_outlet_rollouts';
    private const CAPTURES = 'cogs_v10_i06_sale_item_selections';
    private const MAPPINGS = 'cogs_v10_ingredient_mappings';
    // Process-local cache: avoid multiple schema/rollout queries per POS item during sync bursts.
    // Restart queue workers after mode changes (documented deployment procedure).
    private static ?bool $ready = null;
    private static array $rolloutCache = [];

    public function __construct(private readonly CogsValuationResolverService $valuation) {}

    public function enabledFor(string $outletId, string $businessDate): bool
    {
        if (self::$ready === null) {
            self::$ready = Schema::hasTable(self::MODE) && Schema::hasTable(self::CAPTURES)
                && Schema::hasTable(self::MAPPINGS) && Schema::hasTable('cogs_v10_global_recipe_items');
        }
        if (! self::$ready) return false; // No I06 migration => 100% legacy path.
        $key = $outletId.'|'.$businessDate;
        if (! array_key_exists($key, self::$rolloutCache)) {
            $row = DB::table(self::MODE)->where('outlet_id', $outletId)->first(['is_enabled', 'effective_from']);
            self::$rolloutCache[$key] = (bool) ($row?->is_enabled ?? false)
                && $row?->effective_from !== null && (string) $row->effective_from <= $businessDate;
        }
        return self::$rolloutCache[$key];
    }

    public function post(Sale $sale, SaleItem $item, string $businessDate, string $timezone, ?string $actor, string $reason): array
    {
        try {
            return DB::transaction(function () use ($sale, $item, $businessDate, $timezone, $actor, $reason): array {
            // Serialize with the legacy writer and with duplicate/late POS sync.
            $item = SaleItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $sale = Sale::withTrashed()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if (strtoupper(trim((string) $sale->status)) !== SaleStatuses::PAID
                || $sale->deleted_at !== null || $item->voided_at !== null || (int) $item->qty < 1) {
                // The normal legacy reconciler handles reversal on its next observation.
                return ['result' => 'skipped', 'message' => 'Sale no longer eligible; retry for reversal.'];
            }

            $selection = DB::table(self::CAPTURES)->where('sale_item_id', $item->id)->first();
            try { $this->assertTrustedCapture($sale, $item, $selection); }
            catch (\DomainException $ex) {
                return $this->issue($sale, $item, $businessDate, $timezone, $actor, $reason,
                    'UNTRUSTED_MODIFIER_SNAPSHOT', $ex->getMessage());
            }
            $signature = $this->saleSignature($sale, $item, $businessDate, $selection);
            $existing = SaleConsumption::query()->where('sale_item_id', $item->id)
                ->where('movement_type', SaleConsumption::TYPE_CONSUMPTION)
                ->whereIn('status', [SaleConsumption::STATUS_POSTED, SaleConsumption::STATUS_REVERSED])
                ->lockForUpdate()->first();
            if ($existing) {
                $old = (array) ($existing->metadata ?? []);
                if (($old['engine'] ?? null) === 'erp-v10-i06' && ($old['sale_signature'] ?? '') !== $signature) {
                    return $this->issue($sale, $item, $businessDate, $timezone, $actor, $reason,
                        'SALE_CHANGED_AFTER_POST', 'Posted consumption cannot be recalculated without an audited reversal.');
                }
                return ['result' => 'skipped', 'consumption_id' => (string) $existing->id,
                    'status' => $existing->status, 'source' => $old['engine'] ?? 'legacy'];
            }
            if (SaleConsumption::query()->where('sale_item_id', $item->id)
                ->where('movement_type', SaleConsumption::TYPE_CONSUMPTION)->exists()) {
                return $this->issue($sale, $item, $businessDate, $timezone, $actor, $reason,
                    'PREVIOUS_CONSUMPTION_INCOMPLETE', 'Existing consumption is not final; manual reconciliation required.');
            }

            try {
                $components = $this->resolve($sale, $item, $businessDate, $selection);
                $recipeLines = $this->recipeLines($components, (int) $item->qty, $businessDate);
            } catch (\DomainException $exception) {
                $delimiter = strpos($exception->getMessage(), ':');
                $code = $delimiter === false ? 'V10_RECIPE_INVALID' : substr($exception->getMessage(), 0, $delimiter);
                return $this->issue($sale, $item, $businessDate, $timezone, $actor, $reason,
                    $code, $exception->getMessage());
            }

            // Validate all lines BEFORE any movement is inserted. No silent zero-cost lines.
            foreach ($recipeLines as $skuId => &$row) {
                $sku = DB::table('stk_skus as s')->join('stk_uoms as u', 'u.id', '=', 's.base_uom_id')
                    ->where('s.id', $skuId)->first(['s.sku_code', 's.name', 's.base_uom_id', 'u.code', 'u.symbol']);
                if (! $sku || (string) $sku->base_uom_id !== $row['base_uom_id']) {
                    return $this->issue($sale, $item, $businessDate, $timezone, $actor, $reason,
                        'SKU_UOM_MISMATCH', 'Recipe base UOM differs from canonical SKU base UOM.');
                }
                $movementQuantity = I06Quantity::movement($row['quantity_base']);
                if ($movementQuantity === '0.0000') {
                    return $this->issue($sale, $item, $businessDate, $timezone, $actor, $reason,
                        'QUANTITY_BELOW_LEDGER_PRECISION', 'Recipe quantity rounds to zero at inventory ledger scale (4 decimals).');
                }
                $row['sku'] = $sku;
                $row['movement_qty'] = $movementQuantity;
            }
            unset($row);
            ksort($recipeLines, SORT_STRING);
            $eventKey = hash('sha256', (string) $item->id.'|erp-v10-i06|'.SaleConsumption::TYPE_CONSUMPTION);
            $fingerprint = hash('sha256', json_encode([
                $signature, array_map(static fn (array $c) => [$c['mapping_id'], $c['recipe_version_id'], $c['snapshot_hash']], $components),
            ], JSON_THROW_ON_ERROR));
            $event = SaleConsumption::query()->create(array_merge(
                $this->header($sale, $item, $businessDate, $timezone, $actor, $reason, $fingerprint),
                [
                    'recipe_id' => null, // FK targets LEGACY recipes; version IDs live in immutable metadata.
                    'movement_type' => SaleConsumption::TYPE_CONSUMPTION,
                    'status' => SaleConsumption::STATUS_PROCESSING,
                    'idempotency_key' => $eventKey,
                    'metadata' => [
                        'engine' => 'erp-v10-i06', 'sale_signature' => $signature,
                        'components' => $components, 'modifier_capture_id' => $selection?->sale_item_id,
                        'modifier_selections' => $this->captureSelections($selection),
                        'actual_stock_mutation' => false,
                    ],
                ],
            ));

            $totalBase = '0.00000000'; $totalCost = 0.0; $warnings = [];
            foreach ($recipeLines as $skuId => $line) {
                $sku = $line['sku'];
                // Use the EXACT cost source resolver as the legacy engine.
                $balance = $this->lockedBalance((string) $sale->outlet_id, (string) $skuId);
                $currentAverage = round((float) $balance->average_unit_cost, 4);
                $cost = $this->valuation->resolve((string) $sale->outlet_id, (string) $skuId, $businessDate, $currentAverage);
                $unitCost = round((float) ($cost['unit_cost'] ?? 0), 4);
                if ($unitCost <= 0) {
                    // rollback event and other lines; exception created separately after transaction by catch below.
                    throw new I06NoCostException((string) $skuId, (string) $sku->sku_code);
                }
                $qty = (float) $line['movement_qty'];
                $beforeQty = round((float) $balance->on_hand_qty, 4);
                $beforeValue = round((float) $balance->inventory_value, 2);
                $afterQty = round($beforeQty - $qty, 4);
                $lineCost = round($qty * $unitCost, 2);
                $afterValue = round($beforeValue - $lineCost, 2);
                $beforeAvg = $currentAverage;
                $afterAvg = abs($afterQty) < 0.00005 ? 0.0 : round($afterValue / $afterQty, 4);
                if (! is_finite($afterAvg) || $afterAvg < 0) $afterAvg = $beforeAvg;
                if ($afterQty < 0) $warnings[] = 'Theoretical stock negative for '.$sku->sku_code;
                $itemRow = SaleConsumptionItem::query()->create([
                    'consumption_id' => (string) $event->id, 'recipe_item_id' => null,
                    'sku_id' => (string) $skuId, 'base_uom_id' => $line['base_uom_id'],
                    'sku_code_snapshot' => (string) ($sku->sku_code ?? ''),
                    'sku_name_snapshot' => (string) $sku->name,
                    'base_uom_code_snapshot' => (string) ($sku->code ?? ''),
                    'base_uom_symbol_snapshot' => (string) ($sku->symbol ?? $sku->code ?? ''),
                    'quantity_per_sold_base' => $line['quantity_per_sold'],
                    'quantity_base' => $line['quantity_base'],
                    'movement_quantity' => '-'.$line['movement_qty'],
                    'unit_cost_snapshot' => number_format($unitCost, 8, '.', ''),
                    'total_cost' => number_format($lineCost, 2, '.', ''),
                    'balance_qty_before' => number_format($beforeQty, 8, '.', ''),
                    'balance_qty_after' => number_format($afterQty, 8, '.', ''),
                    'average_cost_before' => number_format($beforeAvg, 8, '.', ''),
                    'average_cost_after' => number_format($afterAvg, 8, '.', ''),
                    'inventory_value_before' => number_format($beforeValue, 2, '.', ''),
                    'inventory_value_after' => number_format($afterValue, 2, '.', ''),
                    'conversion_snapshot' => ['erp_v10_i06_components' => $line['ingredients']],
                    'metadata' => [
                        'engine' => 'erp-v10-i06', 'recipe_components' => $line['ingredients'],
                        'cost_source' => $cost['source'] ?? 'unavailable',
                        'actual_stock_mutation' => false,
                    ],
                ]);
                $movement = InventoryMovement::query()->create([
                    'outlet_id' => (string) $sale->outlet_id, 'sku_id' => (string) $skuId,
                    'movement_type' => SaleConsumption::TYPE_CONSUMPTION,
                    'reference_type' => 'cogs_sale_consumption', 'reference_id' => (string) $event->id,
                    'reference_line_id' => (string) $itemRow->id, 'business_date' => $businessDate,
                    'quantity' => -$qty, 'unit_cost' => $unitCost, 'total_cost' => -$lineCost,
                    'balance_qty_after' => $beforeQty, 'average_cost_after' => $beforeAvg,
                    'inventory_value_after' => $beforeValue,
                    'metadata' => [
                        'engine' => 'erp-v10-i06', 'sale_id' => (string) $sale->id,
                        'sale_item_id' => (string) $item->id, 'sale_number' => (string) $sale->sale_number,
                        'product_id' => (string) $item->product_id, 'product_variant_id' => (string) $item->variant_id,
                        'sold_quantity' => (int) $item->qty, 'source_fingerprint' => $fingerprint,
                        'recipe_components' => $line['ingredients'], 'cost_source' => $cost['source'] ?? '',
                        'valuation_only' => true, 'actual_stock_mutation' => false,
                        'theoretical_balance_qty_after' => $afterQty,
                        'theoretical_inventory_value_after' => $afterValue,
                    ], 'created_by_user_id' => $actor,
                ]);
                $itemRow->update(['inventory_movement_id' => (string) $movement->id]);
                $totalBase = ExactDecimal::add($totalBase, $line['quantity_base'], 8);
                $totalCost += $lineCost;
            }
            $event->update([
                'status' => SaleConsumption::STATUS_POSTED,
                'total_base_quantity' => $totalBase, 'total_cost' => number_format($totalCost, 2, '.', ''),
                'movement_count' => count($recipeLines), 'processed_at' => now(),
                'metadata' => array_merge((array) $event->metadata, ['warnings' => $warnings]),
            ]);
            SaleConsumption::query()->where('sale_item_id', $item->id)
                ->where('movement_type', SaleConsumption::TYPE_EXCEPTION)
                ->where('status', SaleConsumption::STATUS_OPEN)
                ->update(['status' => SaleConsumption::STATUS_RESOLVED, 'resolved_at' => now(),
                    'resolved_by_consumption_id' => (string) $event->id, 'updated_at' => now()]);
            return ['result' => 'posted', 'consumption_id' => (string) $event->id, 'engine' => 'erp-v10-i06', 'warnings' => $warnings];
            }, 3);
        } catch (I06NoCostException $ex) {
            // The writer transaction is fully rolled back. Persist a single exception separately.
            return DB::transaction(fn (): array => $this->issue($sale, $item, $businessDate, $timezone,
                $actor, $reason, 'COST_UNAVAILABLE', $ex->getMessage()), 3);
        }
    }

    /** Authoritative historical mapping lookup: ignores current product active flag (late POS sync). */
    private function resolve(Sale $sale, SaleItem $item, string $date, ?object $capture): array
    {
        $outlet = (string) $sale->outlet_id;
        $product = (string) $item->product_id;
        $variant = (string) $item->variant_id;
        $modConfigured = DB::table(self::MAPPINGS)->where('outlet_id', $outlet)
            ->where('product_id', $product)->where('variant_id', $variant)
            ->whereNotNull('modifier_id')->where('effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))->exists();
        if ($modConfigured && $capture === null) {
            throw new \DomainException('MODIFIER_SELECTION_NOT_CAPTURED: Legacy sale has only note text; no trusted modifier IDs.');
        }
        // Sale item add-ons are a different catalog (addon_id != pos_modifier_id).
        if (DB::table('sale_item_addons')->where('sale_item_id', $item->id)->exists()) {
            throw new \DomainException('LEGACY_ADDON_UNMAPPED: Addon cannot be inferred as a V10 POS modifier.');
        }
        $selections = $this->captureSelections($capture);
        $base = $this->findMapping($outlet, $product, $variant, null, null, $date);
        $mapped = []; $seen = [];
        foreach ($selections as $selection) {
            $modifier = $selection['modifier_id']; $note = $selection['modifier_note_id'];
            $key = $modifier.'|'.($note ?? '');
            if (isset($seen[$key])) throw new \DomainException('DUPLICATE_MODIFIER: Repeated selection ID.');
            $seen[$key] = true;
            $mod = DB::table('pos_modifiers')->where('id', $modifier)->where('outlet_id', $outlet)->first(['id']);
            if (! $mod || ($note && ! DB::table('pos_modifier_notes')->where('id', $note)->where('modifier_id', $modifier)->exists())) {
                throw new \DomainException('INVALID_MODIFIER_ID: Modifier selection does not belong to the sale outlet.');
            }
            $mappedRow = $note ? $this->findMapping($outlet, $product, $variant, $modifier, $note, $date) : null;
            $mappedRow ??= $this->findMapping($outlet, $product, $variant, $modifier, null, $date);
            if ($mappedRow) $mapped[] = $mappedRow;
        }
        try { $composed = IngredientMappingSelectionPolicy::compose($base ?? [], $mapped); }
        catch (\DomainException $ex) { throw new \DomainException('RECIPE_SELECTION_AMBIGUOUS: '.$ex->getMessage()); }
        return array_map(static fn (array $part) => [
            'role' => $part['role'], 'mapping_id' => $part['mapping']['id'],
            'recipe_id' => $part['mapping']['recipe_id'],
            'recipe_version_id' => $part['mapping']['recipe_version_id'],
            'snapshot_hash' => $part['mapping']['snapshot_hash'],
        ], $composed);
    }

    private function findMapping(string $outlet, string $product, string $variant, ?string $modifier, ?string $note, string $date): ?array
    {
        $hash = IngredientMappingSelectionPolicy::slotHash($outlet, $product, $variant, $modifier, $note);
        $row = DB::table(self::MAPPINGS.' as m')->join('cogs_v10_global_recipe_versions as v', 'v.id', '=', 'm.recipe_version_id')
            ->where('m.slot_hash', $hash)->where('v.status', 'published')->whereNotNull('v.snapshot_hash')
            ->where('m.effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('m.effective_to')->orWhere('m.effective_to', '>=', $date))
            ->where('v.effective_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('v.effective_to')->orWhere('v.effective_to', '>=', $date))
            ->orderByDesc('m.effective_from')->first(['m.id', 'm.recipe_id', 'm.recipe_version_id', 'm.mapping_type', 'v.snapshot_hash']);
        if (! $row) return null;
        return ['id' => (string) $row->id, 'recipe_id' => (string) $row->recipe_id,
            'recipe_version_id' => (string) $row->recipe_version_id,
            'mapping_type' => (string) $row->mapping_type, 'snapshot_hash' => (string) $row->snapshot_hash];
    }

    private function captureSelections(?object $snapshot): array
    {
        if ($snapshot === null) return [];
        $rows = json_decode((string) $snapshot->selections_json, true);
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 30) {
            throw new \DomainException('INVALID_SELECTION_SNAPSHOT: Structured selections invalid.');
        }
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', (string) ($row['modifier_id'] ?? ''))
                || (! empty($row['modifier_note_id']) && ! preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', (string) $row['modifier_note_id']))) {
                throw new \DomainException('INVALID_SELECTION_SNAPSHOT: Modifier IDs must be ULIDs.');
            }
            $out[] = ['modifier_id' => (string) $row['modifier_id'],
                'modifier_note_id' => ! empty($row['modifier_note_id']) ? (string) $row['modifier_note_id'] : null];
        }
        return $out;
    }

    private function recipeLines(array $components, int $sold, string $date): array
    {
        $skuLines = [];
        foreach ($components as $component) {
            $version = GlobalRecipeVersion::query()->with(['recipe', 'items'])
                ->whereKey($component['recipe_version_id'])
                ->where('recipe_id', $component['recipe_id'])
                ->where('status', 'published')->first();
            if (! $version || $version->snapshot_hash !== $component['snapshot_hash']) {
                throw new \DomainException('RECIPE_VERSION_CHANGED: Published recipe version hash changed.');
            }
            $this->assertPublishedSnapshot($version);
            $yield = (string) $version->yield_quantity;
            $items = $version->items;
            if ($items->isEmpty()) throw new \DomainException('RECIPE_EMPTY: Published version has no SKU.');
            foreach ($items as $ingredient) {
                $skuId = (string) $ingredient->sku_id;
                try {
                    $perSold = I06Quantity::perSold((string) $ingredient->consumption_base_quantity, $yield);
                    $exact = I06Quantity::total($perSold, $sold);
                } catch (\InvalidArgumentException|\LogicException|\DomainException $ex) {
                    throw new \DomainException('RECIPE_QUANTITY_INVALID: '.$ex->getMessage());
                }
                if (! ExactDecimal::greaterThanZero($exact)) throw new \DomainException('RECIPE_QUANTITY_INVALID: Zero SKU consumption.');
                if (isset($skuLines[$skuId]) && $skuLines[$skuId]['base_uom_id'] !== (string) $ingredient->base_uom_id) {
                    throw new \DomainException('RECIPE_UOM_CONFLICT: SKU has different base UOM across components.');
                }
                if (! isset($skuLines[$skuId])) {
                    $skuLines[$skuId] = [
                        'base_uom_id' => (string) $ingredient->base_uom_id,
                        'quantity_per_sold' => '0.00000000', 'quantity_base' => '0.00000000', 'ingredients' => [],
                    ];
                }
                $skuLines[$skuId]['quantity_per_sold'] = ExactDecimal::add($skuLines[$skuId]['quantity_per_sold'], $perSold, 8);
                $skuLines[$skuId]['quantity_base'] = ExactDecimal::add($skuLines[$skuId]['quantity_base'], $exact, 8);
                $skuLines[$skuId]['ingredients'][] = [
                    'mapping_id' => $component['mapping_id'], 'recipe_version_id' => $component['recipe_version_id'],
                    'recipe_snapshot_hash' => $component['snapshot_hash'],
                    'recipe_item_id' => (string) $ingredient->id, 'input_uom_id' => (string) $ingredient->input_uom_id,
                    'input_quantity' => (string) $ingredient->input_quantity,
                    'base_quantity' => (string) $ingredient->base_quantity,
                    'conversion_snapshot' => (array) $ingredient->conversion_snapshot,
                    'quantity_base' => $exact,
                ];
            }
        }
        if (! $skuLines) throw new \DomainException('RECIPE_EMPTY: No resolved recipe ingredients.');
        return $skuLines;
    }

    /** Fail closed if a supposedly immutable I02 published recipe was altered after publish. */
    private function assertPublishedSnapshot(GlobalRecipeVersion $version): void
    {
        $recipe = $version->recipe;
        if (! $recipe) throw new \DomainException('RECIPE_VERSION_CHANGED: Master Recipe missing.');
        $snapshot = [
            'recipe_id' => (string) $recipe->id, 'recipe_code' => (string) $recipe->recipe_code,
            'version_id' => (string) $version->id, 'version_no' => (int) $version->version_no,
            'name' => (string) $version->name, 'yield_quantity' => (string) $version->yield_quantity,
            'notes' => $version->notes,
            'effective_from' => $version->effective_from?->format('Y-m-d'),
            'effective_to' => $version->effective_to?->format('Y-m-d'),
            'items' => $version->items->map(static fn ($item): array => [
                'sku_id' => (string) $item->sku_id,
                'input_quantity' => (string) $item->input_quantity,
                'input_uom_id' => (string) $item->input_uom_id,
                'base_uom_id' => (string) $item->base_uom_id,
                'base_quantity' => (string) $item->base_quantity,
                'consumption_base_quantity' => (string) $item->consumption_base_quantity,
                'waste_percentage' => (string) $item->waste_percentage,
                'conversion_snapshot' => $item->conversion_snapshot,
            ])->all(),
        ];
        $actual = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (! hash_equals((string) $version->snapshot_hash, $actual)) {
            throw new \DomainException('RECIPE_SNAPSHOT_TAMPERED: Published SKU/yield/UOM data differ from stored hash.');
        }
    }

    private function lockedBalance(string $outlet, string $sku): InventoryBalance
    {
        DB::table('stk_inventory_balances')->insertOrIgnore([
            'id' => (string) Str::ulid(), 'outlet_id' => $outlet, 'sku_id' => $sku,
            'on_hand_qty' => 0, 'average_unit_cost' => 0, 'inventory_value' => 0,
            'last_movement_at' => null, 'lock_version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return InventoryBalance::query()->where('outlet_id', $outlet)->where('sku_id', $sku)->lockForUpdate()->firstOrFail();
    }

    /** Reject fabricated/unchecked selections. I06 does not expose a public capture endpoint. */
    private function assertTrustedCapture(Sale $sale, SaleItem $item, ?object $capture): void
    {
        if ($capture === null) return;
        if ((string) $capture->source !== 'server_verified_v10') {
            throw new \DomainException('Selection source is not server_verified_v10.');
        }
        $selections = $this->captureSelections($capture);
        $canonical = json_encode([
            'erp-v10-i06', (string) $item->id, (string) $sale->id,
            (string) $sale->outlet_id, (string) $item->product_id, (string) $item->variant_id,
            $selections,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (! hash_equals(hash('sha256', $canonical), (string) $capture->source_fingerprint)) {
            throw new \DomainException('Structured modifier capture fingerprint does not match sale/item scope.');
        }
    }

    private function saleSignature(Sale $sale, SaleItem $item, string $date, ?object $selection): string
    {
        return hash('sha256', json_encode([
            (string) $sale->id, (string) $item->id, (string) $item->product_id,
            (string) $item->variant_id, (int) $item->qty, $date,
            $selection === null ? null : (string) $selection->selections_json,
        ], JSON_THROW_ON_ERROR));
    }

    private function header(Sale $sale, SaleItem $item, string $date, string $timezone, ?string $actor, string $reason, string $fingerprint): array
    {
        return [
            'outlet_id' => (string) $sale->outlet_id, 'sale_id' => (string) $sale->id,
            'sale_item_id' => (string) $item->id, 'product_id' => (string) $item->product_id,
            'product_variant_id' => (string) $item->variant_id, 'business_date' => $date,
            'business_timezone' => $timezone, 'sale_number_snapshot' => (string) $sale->sale_number,
            'sale_status_snapshot' => (string) $sale->status,
            'product_name_snapshot' => (string) $item->product_name,
            'variant_name_snapshot' => (string) $item->variant_name,
            'sold_quantity' => number_format((int) $item->qty, 8, '.', ''),
            'event_reason' => $reason, 'source_fingerprint' => $fingerprint,
            'created_by_user_id' => $actor,
        ];
    }

    private function issue(Sale $sale, SaleItem $item, string $date, string $timezone, ?string $actor, string $reason, string $code, string $message): array
    {
        Log::warning('ERP-V10-I06 COGS exception (sale is not rejected)', [
            'sale_item_id' => (string) $item->id, 'code' => $code,
        ]);
        $key = hash('sha256', (string) $item->id.'|'.SaleConsumption::TYPE_EXCEPTION);
        SaleConsumption::query()->updateOrCreate(['idempotency_key' => $key], array_merge(
            $this->header($sale, $item, $date, $timezone, $actor, $reason,
                hash('sha256', (string) $item->id.'|'.$date.'|'.$code)),
            [
                'recipe_id' => null, 'movement_type' => SaleConsumption::TYPE_EXCEPTION,
                'status' => SaleConsumption::STATUS_OPEN, 'exception_code' => $code,
                'exception_message' => substr($message, 0, 1000),
                'processed_at' => now(), 'resolved_at' => null, 'resolved_by_consumption_id' => null,
                'metadata' => ['engine' => 'erp-v10-i06', 'safe_to_retry' => true],
            ],
        ));
        return ['result' => 'exception', 'exception_code' => $code, 'message' => $message];
    }
}

/** Distinct failure type allows rollback/exception without leaking a partial movement. */
final class I06NoCostException extends \RuntimeException
{
    public function __construct(public readonly string $skuId, public readonly string $skuCode)
    {
        parent::__construct('COST_UNAVAILABLE: SKU '.$skuCode.' has no auditable unit cost.');
    }
}
