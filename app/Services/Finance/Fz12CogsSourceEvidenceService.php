<?php

namespace App\Services\Finance;

use App\Services\ErpV11\I17HppCategoryPostingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * ERP-FZ12: read-only, bounded snapshot tie-out for the existing F10 V11 GP writer.
 * One aggregate per source; never mutates stock, closes COGS, or posts GL.
 */
final class Fz12CogsSourceEvidenceService
{
    private static function cents(mixed $value, bool $signed = false): int
    {
        return I17HppCategoryPostingService::cents((string) $value, $signed);
    }

    private static function money(int $value): string
    {
        return I17HppCategoryPostingService::money($value);
    }

    public function inspect(string $type, array $source): array
    {
        if ($type === 'COGS') return $this->closedCogs($source);
        if ($type === 'VARIANCE') return $this->stockVariance($source);
        return ['type' => $type, 'description' => 'Valuasi sumber existing divalidasi F10.'];
    }

    private function closedCogs(array $source): array
    {
        if (!Schema::hasTable('cogs_calculation_items'))
            throw new InvalidArgumentException('Detail item HPP belum tersedia; draft ditahan.');
        $run = DB::table('cogs_calculation_runs')->where('id', $source['reference_id'])->first([
            'id', 'outlet_id', 'status', 'period_from', 'period_to', 'source_fingerprint',
            'sales_transaction_count', 'sale_item_line_count', 'consumption_event_count',
            'consumption_item_count', 'recipe_cogs_value', 'reversal_value',
            'net_recipe_cogs_value', 'net_variance_value', 'variance_adjustment_value',
            'variance_document_count', 'shortage_value', 'surplus_value',
            'final_cogs_value', 'inventory_bridge_cogs_value', 'reconciliation_difference',
        ]);
        if (!$run || $run->status !== 'closed' || (string)$run->outlet_id !== $source['outlet_id']
            || (string)$run->period_from !== $source['period_from']
            || (string)$run->period_to !== $source['business_date']
            || (string)$run->source_fingerprint !== $source['source_fingerprint'])
            throw new InvalidArgumentException('Snapshot periode HPP berbeda dari sumber yang sedang ditinjau.');

        $gross = self::cents($run->recipe_cogs_value);
        $reversal = self::cents($run->reversal_value);
        $net = self::cents($run->net_recipe_cogs_value, true);
        $variance = self::cents($run->net_variance_value, true);
        $adjustment = self::cents($run->variance_adjustment_value, true);
        $final = self::cents($run->final_cogs_value);
        $bridge = self::cents($run->inventory_bridge_cogs_value, true);
        $difference = self::cents($run->reconciliation_difference, true);
        if ((int)$run->sale_item_line_count < 1 || (int)$run->consumption_item_count < 1
            || $gross - $reversal !== $net || $adjustment !== -$variance
            || $net + $adjustment !== $final || $final - $bridge !== $difference
            || $difference !== 0 || $final !== self::cents($source['value']))
            throw new InvalidArgumentException('HPP item sold, reversal, selisih stok dan inventory bridge tidak rekonsiliasi sampai sen.');

        // Indexed calculation_run_id; only aggregates, no full sales/recipe materialization.
        $items = DB::table('cogs_calculation_items')->where('calculation_run_id', $run->id)
            ->selectRaw('COUNT(*) as item_count, COALESCE(SUM(net_consumption_value),0) as net_value, COALESCE(SUM(variance_value),0) as variance_value, COALESCE(SUM(final_cogs_value),0) as final_value')->first();
        if (!$items || (int)$items->item_count < 1
            || self::cents($items->net_value, true) !== $net
            || self::cents($items->variance_value, true) !== $variance
            || self::cents($items->final_value, true) !== $final)
            throw new InvalidArgumentException('Rincian SKU HPP tidak cocok dengan total CLOSED; periksa perhitungan sebelum posting.');

        return [
            'type' => 'COGS', 'sales_transactions' => (int)$run->sales_transaction_count,
            'sold_lines' => (int)$run->sale_item_line_count,
            'consumption_items' => (int)$run->consumption_item_count,
            'sku_items' => (int)$items->item_count,
            'variance_documents' => (int)$run->variance_document_count,
            'gross_item_sold' => self::money($gross), 'reversal' => self::money($reversal),
            'net_item_sold' => self::money($net), 'variance_net' => self::money($variance),
            'variance_adjustment' => self::money($adjustment),
            'final_cogs' => self::money($final), 'inventory_bridge' => self::money($bridge),
            'difference' => self::money($difference),
            'formula' => 'NET_ITEM_SOLD + VARIANCE_ADJUSTMENT = FINAL_COGS',
        ];
    }

    private function stockVariance(array $source): array
    {
        $row = DB::table('cogs_stock_variances')->where('id', $source['reference_id'])->first([
            'outlet_id', 'variance_date', 'status', 'source_fingerprint',
            'shortage_value', 'surplus_value', 'net_variance_value', 'absolute_variance_value',
            'sku_count', 'shortage_sku_count', 'surplus_sku_count',
        ]);
        if (!$row || $row->status !== 'submitted' || (string)$row->outlet_id !== $source['outlet_id']
            || (string)$row->variance_date !== $source['business_date']
            || (string)$row->source_fingerprint !== $source['source_fingerprint'])
            throw new InvalidArgumentException('Snapshot stock variance berubah sejak preview.');
        $short = self::cents($row->shortage_value);
        $gain = self::cents($row->surplus_value);
        $net = self::cents($row->net_variance_value, true);
        $absolute = self::cents($row->absolute_variance_value);
        if ($gain - $short !== $net || $short + $gain !== $absolute
            || $short !== self::cents($source['shortage']) || $gain !== self::cents($source['surplus']))
            throw new InvalidArgumentException('Rincian stock variance kurang/lebih tidak balance sampai sen.');
        return [
            'type' => 'VARIANCE', 'sku_items' => (int)$row->sku_count,
            'shortage_skus' => (int)$row->shortage_sku_count,
            'surplus_skus' => (int)$row->surplus_sku_count,
            'shortage' => self::money($short), 'surplus' => self::money($gain),
            'net_variance' => self::money($net), 'absolute_variance' => self::money($absolute),
            'formula' => 'SURPLUS - SHORTAGE = NET_VARIANCE',
        ];
    }
}
