<?php

declare(strict_types=1);

namespace App\Support\PurchasingV2;

use DateTimeImmutable;
use InvalidArgumentException;

/** Pure rules; usable in standalone smoke tests without Laravel bootstrap. */
final class I18ResetRules
{
    public const DOMAINS = ['purchasing', 'fnb_purchasing', 'stock_request', 'warehouse_movement', 'finance_posting'];

    public static function scopes(string $raw): array
    {
        $input = array_values(array_unique(array_filter(array_map('trim', explode(',', strtolower($raw))))));
        if ($input === ['all']) return self::DOMAINS;
        if ($input === [] || in_array('all', $input, true) || array_diff($input, self::DOMAINS)) {
            throw new InvalidArgumentException('Scope: all atau purchasing,fnb_purchasing,stock_request,warehouse_movement,finance_posting.');
        }
        sort($input);
        return $input;
    }

    public static function period(bool $full, string $month, string $from, string $to): array
    {
        $modes = (int) $full + (int) ($month !== '') + (int) ($from !== '' || $to !== '');
        if ($modes !== 1) throw new InvalidArgumentException('Pilih tepat satu: --full, --month=YYYY-MM, atau --from dan --to.');
        if ($full) return ['mode' => 'full', 'from' => null, 'to' => null];
        if ($month !== '') {
            if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month)) throw new InvalidArgumentException('Bulan harus YYYY-MM.');
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $month.'-01');
            if (!$date || $date->format('Y-m') !== $month) throw new InvalidArgumentException('Bulan tidak valid.');
            return ['mode' => 'month', 'from' => $date->format('Y-m-d'), 'to' => $date->format('Y-m-t')];
        }
        foreach ([$from, $to] as $value) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$date || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException('Tanggal --from/--to tidak valid.');
        }
        if ($from > $to) throw new InvalidArgumentException('Tanggal awal lebih besar dari tanggal akhir.');
        return ['mode' => 'range', 'from' => $from, 'to' => $to];
    }

    public static function isRiskPrefix(string $table): bool
    {
        foreach (['pur_', 'purchasing_', 'fnb_os_', 'fnb_', 'stk_', 'stock_', 'wh_', 'warehouse_', 'finance_', 'financial_', 'cogs_'] as $prefix) {
            if (str_starts_with($table, $prefix)) return true;
        }
        return false;
    }

    public static function childFirstOrder(array $selected, array $fks, array $nullable): array
    {
        $list = array_keys(array_filter($selected));
        sort($list, SORT_STRING);
        $lookup = array_fill_keys($list, true);
        $edges = array_fill_keys($list, []);
        $degree = array_fill_keys($list, 0);
        $detach = [];
        $blockers = [];
        $knownDetaches = [
            'wh_stock_units.parent_stock_unit_id' => 'wh_stock_units',
            'wh_stock_units.root_stock_unit_id' => 'wh_stock_units',
            'wh_ledger_postings.reversal_of_id' => 'wh_ledger_postings',
            'finance_journal_entries.reversal_of_journal_id' => 'finance_journal_entries',
            'finance_journal_entries.reversal_journal_id' => 'finance_journal_entries',
            'wh_v4_finance_general_postings.reversal_posting_id' => 'wh_v4_finance_general_postings',
            'wh_v4_finance_general_postings.reversal_of_posting_id' => 'wh_v4_finance_general_postings',
            'wh_productions.production_request_id' => 'wh_v3_production_material_requests',
        ];
        foreach ($fks as $fk) {
            $child = $fk['child']; $parent = $fk['parent'];
            if (!isset($lookup[$child], $lookup[$parent])) continue;
            $columns = $fk['columns'];
            $key = count($columns) === 1 ? $child.'.'.$columns[0] : '';
            if ($key !== '' && ($knownDetaches[$key] ?? null) === $parent) {
                if (($nullable[$child][$columns[0]] ?? false) !== true) {
                    $blockers[] = 'FK_NOT_NULL_DETACH: '.$key;
                } else {
                    $detach[$key] = ['table' => $child, 'column' => $columns[0], 'parent' => $parent];
                }
                continue;
            }
            if ($child === $parent) {
                $blockers[] = 'UNSUPPORTED_SELF_FK: '.$child;
                continue;
            }
            if (!isset($edges[$child][$parent])) {
                $edges[$child][$parent] = true;
                $degree[$parent]++;
            }
        }
        $queue = array_keys(array_filter($degree, static fn(int $v): bool => $v === 0));
        sort($queue, SORT_STRING);
        $order = [];
        while ($queue) {
            $next = array_shift($queue);
            $order[] = $next;
            foreach ($edges[$next] as $parent => $_) {
                $degree[$parent]--;
                if ($degree[$parent] === 0) $queue[] = $parent;
            }
            sort($queue, SORT_STRING);
        }
        if (count($order) !== count($list)) $blockers[] = 'FK_CYCLE: '.implode(',', array_keys(array_filter($degree, static fn(int $n): bool => $n > 0)));
        ksort($detach);
        return ['order' => $order, 'detaches' => array_values($detach), 'blockers' => $blockers];
    }

    public static function destinationAllowed(string $env, string $database): bool
    {
        return in_array(strtolower($env), ['local', 'testing'], true)
            && (bool) preg_match('/(?:^|_)(?:clone|test|testing|sandbox)(?:_|$)/i', $database)
            && !preg_match('/(?:prod|live|main)/i', $database);
    }
}
