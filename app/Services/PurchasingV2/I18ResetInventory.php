<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Support\PurchasingV2\I18ResetRules;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Read-only schema catalog. Every destructive decision is based on live metadata, never on the old dump alone. */
final class I18ResetInventory
{
    public function catalog(): array
    {
        $path = base_path('resources/purchasing-v2/i18_reset_catalog.json');
        $json = file_get_contents($path);
        if ($json === false) throw new RuntimeException('Catalog I18 tidak ditemukan.');
        $catalog = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        foreach (I18ResetRules::DOMAINS as $d) {
            if (!isset($catalog['domains'][$d]) || !is_array($catalog['domains'][$d])) throw new RuntimeException('Catalog I18 rusak: '.$d);
        }
        $seen = [];
        foreach ($catalog['domains'] as $domain => $list) {
            foreach ($list as $table) {
                if (isset($seen[$table])) throw new RuntimeException('Table domain ganda: '.$table);
                $seen[$table] = $domain;
            }
        }
        foreach (array_merge($catalog['protected_master_tables'], $catalog['outside_requested_scope']) as $table) {
            if (isset($seen[$table])) throw new RuntimeException('Protected table dipilih untuk DELETE: '.$table);
        }
        return $catalog;
    }

    public function inspect(array $scopes, array $period, string $scan = 'estimate'): array
    {
        if (!in_array($scan, ['estimate', 'exact'], true)) throw new RuntimeException('Scan harus estimate atau exact.');
        $catalog = $this->catalog();
        $database = (string) DB::connection()->getDatabaseName();
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $database)) throw new RuntimeException('Nama database tidak aman.');
        if (DB::getDriverName() !== 'mysql') throw new RuntimeException('I18 hanya untuk MySQL/MariaDB.');
        $rows = DB::select('SELECT TABLE_NAME AS n, TABLE_ROWS AS estimated, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?', [$database, 'BASE TABLE']);
        $cols = DB::select('SELECT TABLE_NAME AS t, COLUMN_NAME AS c, DATA_TYPE AS typ, IS_NULLABLE AS nullable, COLUMN_KEY AS colkey FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION', [$database]);
        $foreignKeys = DB::select('SELECT TABLE_NAME AS child, REFERENCED_TABLE_NAME AS parent, CONSTRAINT_NAME AS constraint_name, COLUMN_NAME AS child_col, REFERENCED_COLUMN_NAME AS parent_col, ORDINAL_POSITION AS pos FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION', [$database]);
        $triggers = DB::select('SELECT EVENT_OBJECT_TABLE AS t, EVENT_MANIPULATION AS event_name, TRIGGER_NAME AS trigger_name FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?', [$database]);
        $live = [];
        foreach ($rows as $r) $live[$r->n] = ['engine' => (string)$r->engine, 'estimated' => $r->estimated === null ? null : (int)$r->estimated, 'columns' => [], 'primary' => [], 'triggers' => []];
        foreach ($cols as $r) {
            if (!isset($live[$r->t])) continue;
            $live[$r->t]['columns'][$r->c] = ['type' => strtolower($r->typ), 'nullable' => $r->nullable === 'YES'];
            if ($r->colkey === 'PRI') $live[$r->t]['primary'][] = $r->c;
        }
        foreach ($triggers as $r) {
            if (isset($live[$r->t])) $live[$r->t]['triggers'][] = $r->event_name.':'.$r->trigger_name;
        }
        $grouped = [];
        foreach ($foreignKeys as $r) {
            $key = $r->child.':'.$r->constraint_name;
            if (!isset($grouped[$key])) $grouped[$key] = ['child' => $r->child, 'parent' => $r->parent, 'constraint' => $r->constraint_name, 'columns' => [], 'parent_columns' => []];
            $grouped[$key]['columns'][] = $r->child_col;
            $grouped[$key]['parent_columns'][] = $r->parent_col;
        }
        $fks = array_values($grouped);
        $selected = [];
        $domainCounts = array_fill_keys(I18ResetRules::DOMAINS, ['tables' => 0, 'estimated_rows' => 0, 'period_rows' => null]);
        foreach ($scopes as $domain) {
            foreach ($catalog['domains'][$domain] as $name) {
                if (!isset($live[$name])) continue;
                $selected[$name] = true;
                $domainCounts[$domain]['tables']++;
                $domainCounts[$domain]['estimated_rows'] += $live[$name]['estimated'] ?? 0;
            }
        }
        ksort($selected);
        $known = array_fill_keys(array_merge(...array_values($catalog['domains'])), true);
        foreach (array_merge($catalog['protected_master_tables'], $catalog['outside_requested_scope']) as $t) $known[$t] = true;
        $blockers = [];
        $warnings = [];
        foreach ($live as $table => $meta) {
            if (I18ResetRules::isRiskPrefix($table) && !isset($known[$table])) {
                $blockers[] = 'UNCLASSIFIED_LIVE_TABLE: '.$table.' (perbarui katalog berdasarkan schema aktual)';
            }
        }
        if ($period['mode'] !== 'full') {
            $blockers[] = 'PERIOD_EXECUTION_NOT_PROVEN: tanggal/bulan hanya untuk preview, tidak untuk DELETE lintas FK/periode.';
        }
        if (!$selected) $blockers[] = 'NO_LIVE_TRANSACTION_TABLES: tidak ada tabel dari scope terpilih.';
        $nullable = [];
        foreach ($selected as $table => $_) {
            if (strcasecmp($live[$table]['engine'], 'InnoDB') !== 0) $blockers[] = 'NON_INNODB: '.$table;
            if ($live[$table]['primary'] !== ['id']) $blockers[] = 'PRIMARY_KEY_NOT_ID: '.$table;
            if ($live[$table]['triggers']) $blockers[] = 'TRIGGERS_NEED_REVIEW: '.$table;
            foreach ($live[$table]['columns'] as $name => $column) $nullable[$table][$name] = $column['nullable'];
        }
        foreach ($fks as $fk) {
            $parent = $fk['parent']; $child = $fk['child'];
            if (!isset($selected[$parent]) || isset($selected[$child])) continue;
            if (count($fk['columns']) !== 1) {
                $blockers[] = 'EXTERNAL_COMPOSITE_FK: '.$child.' -> '.$parent;
                continue;
            }
            if (!isset($live[$child])) {
                $blockers[] = 'EXTERNAL_TABLE_UNKNOWN: '.$child;
                continue;
            }
            $column = $fk['columns'][0];
            if (DB::table($child)->whereNotNull($column)->limit(1)->exists()) {
                $blockers[] = 'EXTERNAL_FK_HAS_DATA: '.$child.'.'.$column.' -> '.$parent.' (scope atau data terkait harus ditinjau)';
            }
        }
        $graph = I18ResetRules::childFirstOrder($selected, $fks, $nullable);
        foreach ($graph['blockers'] as $issue) $blockers[] = $issue;
        foreach ($graph['detaches'] as $detach) {
            if ($live[$detach['table']]['triggers']) $blockers[] = 'DETACH_TRIGGER_RISK: '.$detach['table'];
        }
        if (count($graph['order']) !== count($selected)) $blockers[] = 'INCOMPLETE_DELETE_ORDER';
        // Cross-module soft source links often lack foreign keys. Block destructive execution
        // unless their derived ledgers/stock are selected too; do not rely on FK metadata alone.
        if (in_array('purchasing', $scopes, true) && !in_array('finance_posting', $scopes, true)) {
            $blockers[] = 'SOFT_CROSS_DOMAIN_DEPENDENCY: purchasing memerlukan finance_posting untuk reset yang aman.';
        }
        if (in_array('fnb_purchasing', $scopes, true) && !in_array('finance_posting', $scopes, true)) {
            $blockers[] = 'SOFT_CROSS_DOMAIN_DEPENDENCY: fnb_purchasing memerlukan finance_posting.';
        }
        if (in_array('fnb_purchasing', $scopes, true) && !in_array('warehouse_movement', $scopes, true)) {
            $blockers[] = 'SOFT_CROSS_DOMAIN_DEPENDENCY: fnb_purchasing memerlukan warehouse_movement.';
        }
        if (in_array('stock_request', $scopes, true) && !in_array('warehouse_movement', $scopes, true)) {
            $blockers[] = 'SOFT_CROSS_DOMAIN_DEPENDENCY: stock_request memerlukan warehouse_movement.';
        }
        if (in_array('warehouse_movement', $scopes, true) && !in_array('finance_posting', $scopes, true)) {
            $blockers[] = 'SOFT_CROSS_DOMAIN_DEPENDENCY: warehouse_movement memerlukan finance_posting.';
        }
        if (in_array('finance_posting', $scopes, true) && count($scopes) < count(I18ResetRules::DOMAINS)) {
            $warnings[] = 'SOURCE_AUTO_REPOST: POS/Purchasing/GA/outlet sources yang masih ada dapat membuat kembali posting saat worker hidup.';
        }
        $details = [];
        $directDateColumns = $catalog['business_date_columns'];
        foreach ($selected as $name => $_) {
            $meta = $live[$name];
            $businessDate = null;
            foreach ($directDateColumns as $candidate) {
                if (isset($meta['columns'][$candidate]) && in_array($meta['columns'][$candidate]['type'], ['date', 'datetime', 'timestamp'], true)) { $businessDate = $candidate; break; }
            }
            $count = null;
            $periodCount = null;
            if ($scan === 'exact') {
                $count = (int) DB::table($name)->count();
                if ($period['mode'] === 'full') $periodCount = $count;
                elseif ($businessDate !== null) {
                    $periodCount = (int) DB::table($name)->where($businessDate, '>=', $period['from'])->where($businessDate, '<', (new \DateTimeImmutable($period['to']))->modify('+1 day')->format('Y-m-d'))->count();
                }
            }
            $details[$name] = ['estimated_total_rows' => $meta['estimated'], 'exact_total_rows' => $count, 'period_rows_on_direct_date_only' => $periodCount, 'direct_date_column' => $businessDate];
        }
        $schemaRecords = [];
        foreach ($live as $name => $meta) {
            $schemaRecords[$name] = ['engine'=>$meta['engine'],'primary'=>$meta['primary'],'columns'=>$meta['columns'],'triggers'=>$meta['triggers']];
        }
        ksort($schemaRecords);
        $structureHash = hash('sha256', json_encode(['tables'=>$schemaRecords,'fks'=>$fks], JSON_THROW_ON_ERROR));
        return [
            'database' => $database, 'environment' => app()->environment(),
            'period' => $period, 'scopes' => $scopes, 'scan' => $scan,
            'catalog_version' => $catalog['catalog_version'],
            'schema_sha256' => $structureHash,
            'selected_tables' => array_keys($selected),
            'delete_order' => $graph['order'], 'detaches' => $graph['detaches'],
            'domain_counts' => $domainCounts, 'tables' => $details,
            'blockers' => array_values(array_unique($blockers)), 'warnings' => $warnings,
            'live_tables' => count($live),
        ];
    }
}
