<?php

namespace App\Services\ErpV11;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * ERP V11 I07: conservative, full-period reset of three document families only.
 * Existing reset commands and journal/stock ledgers are deliberately untouched.
 * A blocked dependency means no DELETE, even if business asks for a full reset.
 */
final class I07SafeResetService
{
    private const CONFIRM = 'RESET ERP V11 I07 ALL TRANSACTIONS';
    private const MAX_ROWS = 250000;

    public function targets(string $scope): array
    {
        $catalog = config('erp_v11_i07_reset.targets');
        if (!is_array($catalog) || count($catalog) !== 3) {
            throw new RuntimeException('Konfigurasi target I07 tidak tersedia.');
        }
        if ($scope === 'all') {
            $names = array_merge(...array_values($catalog));
        } elseif (isset($catalog[$scope])) {
            $names = $catalog[$scope];
        } else {
            throw new RuntimeException('Scope harus all, purchasing, stock-request, atau outlet-shopping.');
        }
        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            if (!preg_match('/^[a-z][a-z0-9_]{2,63}$/D', $name)
                || in_array($name, config('erp_v11_i07_reset.protected', []), true)) {
                throw new RuntimeException('Invalid/protected reset target: '.$name);
            }
        }
        return $names;
    }

    /** Metadata-based inventory and child-first FK plan. No writes. */
    public function inspect(string $scope, bool $exact = false): array
    {
        $dbName = (string) DB::connection()->getDatabaseName();
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $dbName)) {
            throw new RuntimeException('Nama database tidak aman untuk inspeksi I07.');
        }
        $schema = DB::select('SELECT TABLE_NAME AS name, TABLE_ROWS AS estimated_rows FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ? ORDER BY TABLE_NAME', [$dbName, 'BASE TABLE']);
        $present = [];
        foreach ($schema as $item) $present[$item->name] = (int) ($item->estimated_rows ?? 0);

        $allKnown = array_merge(...array_values(config('erp_v11_i07_reset.targets')));
        $targets = array_values(array_filter($this->targets($scope), static fn($name) => array_key_exists($name, $present)));
        $missing = array_values(array_diff($this->targets($scope), $targets));
        $selected = array_fill_keys($targets, true);
        $blockers = [];
        $warnings = [];
        if (!$targets) $blockers[] = 'NO_TARGET_TABLES_FOUND';
        foreach (array_keys($present) as $table) {
            if ($this->looksLikeTarget($table) && !in_array($table, $allKnown, true)
                && !in_array($table, config('erp_v11_i07_reset.protected', []), true)) {
                $blockers[] = 'UNKNOWN_TRANSACTION_VERSION: '.$table.' (review table classification first)';
            }
        }
        if ($missing) $warnings[] = 'Tabel baseline tidak ada pada DB live: '.implode(', ', $missing);

        $columns = DB::select('SELECT TABLE_NAME AS name, COLUMN_NAME AS col, COLUMN_KEY AS col_key, IS_NULLABLE AS nullable FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION', [$dbName]);
        $cols = []; $pks = [];
        foreach ($columns as $col) {
            $cols[$col->name][$col->col] = $col->nullable === 'YES';
            if ($col->col_key === 'PRI') $pks[$col->name][] = $col->col;
        }
        $fks = DB::select('SELECT TABLE_NAME AS child, REFERENCED_TABLE_NAME AS parent, COLUMN_NAME AS col, REFERENCED_COLUMN_NAME AS parent_col, CONSTRAINT_NAME AS key_name FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION', [$dbName]);
        $groups = [];
        foreach ($fks as $fk) {
            $key = $fk->child.':'.$fk->key_name;
            if (!isset($groups[$key])) $groups[$key] = ['child'=>$fk->child, 'parent'=>$fk->parent, 'columns'=>[], 'parent_columns'=>[]];
            $groups[$key]['columns'][] = $fk->col;
            $groups[$key]['parent_columns'][] = $fk->parent_col;
        }
        $edges = []; $indegree = array_fill_keys($targets, 0);
        foreach ($targets as $table) {
            if (($pks[$table] ?? []) !== ['id']) $blockers[] = 'NO_SINGLE_ID_PRIMARY_KEY: '.$table;
        }
        foreach ($groups as $fk) {
            $child = $fk['child']; $parent = $fk['parent'];
            if (!isset($selected[$parent])) continue;
            if (isset($selected[$child])) {
                if ($child === $parent) {
                    // Self links require a purpose-specific detach/reversal policy.
                    $blockers[] = 'SELF_REFERENTIAL_FK: '.$child;
                } elseif (!isset($edges[$child][$parent])) {
                    $edges[$child][$parent] = true;
                    $indegree[$parent]++;
                }
            } else {
                if (count($fk['columns']) !== 1) {
                    $blockers[] = 'EXTERNAL_COMPOSITE_FK: '.$child.' -> '.$parent;
                } elseif (array_key_exists($child, $present)) {
                    $col = $fk['columns'][0];
                    if (!isset($cols[$child][$col])) {
                        $blockers[] = 'EXTERNAL_COLUMN_DRIFT: '.$child.'.'.$col;
                    } elseif (DB::table($child)->whereNotNull($col)->exists()) {
                        $blockers[] = 'EXTERNAL_DEPENDENCY: '.$child.'.'.$col.' -> '.$parent;
                    }
                }
            }
        }
        $ready = array_keys(array_filter($indegree, static fn($value) => $value === 0));
        sort($ready, SORT_STRING);
        $order = [];
        while ($ready) {
            $table = array_shift($ready);
            $order[] = $table;
            foreach (array_keys($edges[$table] ?? []) as $parent) {
                $indegree[$parent]--;
                if ($indegree[$parent] === 0) $ready[] = $parent;
            }
            sort($ready, SORT_STRING);
        }
        if (count($order) !== count($targets)) $blockers[] = 'FOREIGN_KEY_CYCLE_OR_UNRESOLVED_ORDER';

        $triggers = DB::select('SELECT EVENT_OBJECT_TABLE AS name, EVENT_MANIPULATION AS op FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME', [$dbName]);
        foreach ($triggers as $trigger) {
            if (isset($selected[$trigger->name]) && $trigger->op === 'DELETE') {
                $blockers[] = 'DELETE_TRIGGER_UNREVIEWED: '.$trigger->name;
            }
        }
        $counts = []; $total = 0;
        foreach ($targets as $table) {
            $count = $exact ? (int) DB::table($table)->count() : $present[$table];
            $counts[$table] = $count;
            $total += $count;
        }
        if (!$exact) $warnings[] = 'TABLE_ROWS adalah estimasi InnoDB, bukan COUNT(*) aktual. --prepare melakukan exact count.';
        if ($exact) {
            if ($total > self::MAX_ROWS) $blockers[] = 'MAX_ATOMIC_DELETE_ROWS_EXCEEDED: '.$total.' > '.self::MAX_ROWS;
            $this->financialAndPhysicalBlockers($present, $cols, $selected, $blockers);
        }
        $blockers = array_values(array_unique($blockers));
        $meta = ['db'=>$dbName, 'environment'=>app()->environment(), 'scope'=>$scope,
            'targets'=>$targets, 'missing'=>$missing, 'order'=>$order,
            'counts'=>$counts, 'exact'=>$exact,
            'fk_graph'=>$groups, 'primary_keys'=>array_intersect_key($pks, $selected),
            'trigger_names'=>array_values(array_map(static fn($t) => $t->name.':'.$t->op, $triggers))];
        $fingerprint = hash('sha256', $this->encode($meta));
        return [
            'database'=>$dbName, 'environment'=>app()->environment(), 'scope'=>$scope,
            'targets'=>$targets, 'missing'=>$missing, 'order'=>$order, 'counts'=>$counts,
            'total'=>$total, 'exact'=>$exact, 'blockers'=>$blockers, 'warnings'=>$warnings,
            'fingerprint'=>$fingerprint, 'status'=>$blockers ? 'BLOCKED' : 'REVIEW_REQUIRED',
        ];
    }

    /** Existing journal and physical movements must be reversed using their native workflows. */
    private function financialAndPhysicalBlockers(array $present, array $cols, array $selected, array &$blockers): void
    {
        $patterns = ['%PURCH%', '%REIMBURS%', '%FUND_REQUEST%', '%STOCK_REQUEST%', '%STOCK_IN%',
            '%GOODS_RECEIPT%', '%DELIVERY_ORDER%', '%OUTLET_SHOP%', '%FNB_OS%', '%WAREHOUSE_PO%', '%SUPPLIER_INVOICE%'];
        $checks = [
            ['finance_general_postings','source_code'], ['finance_general_postings','source_key'],
            ['finance_journal_entries','source_type'], ['finance_journal_entries','source_key'],
            ['wh_v4_finance_general_postings','source_type'], ['wh_v4_finance_general_postings','source_key'],
            ['wh_ledger_postings','reference_type'], ['wh_ledger_postings','idempotency_key'],
            ['stk_inventory_movements','reference_type'],
        ];
        foreach ($checks as [$table,$col]) {
            if (!isset($present[$table]) || !isset($cols[$table][$col])) continue;
            $found = DB::table($table)->where(static function($query) use ($col, $patterns): void {
                foreach ($patterns as $pattern) $query->orWhere($col, 'like', $pattern);
            })->exists();
            if ($found) $blockers[] = 'FINANCE_OR_STOCK_LINEAGE_PRESENT: '.$table.'.'.$col;
        }
        // Any existing purchasing posting may contain a journal/source FK or an unapplied outbox.
        foreach (['finance_purchasing_postings','finance_purchasing_posting_journals',
            'finance_purchasing_posting_allocations','finance_purchasing_auto_events',
            'wh_v8_finance_posting_bridges'] as $table) {
            if (isset($present[$table]) && DB::table($table)->exists()) {
                $blockers[] = 'PURCHASING_FINANCE_RECORDS_PRESENT: '.$table;
            }
        }
        // Shared V3 logistics can also be generated by customer-sale / transfer flows.
        foreach (['wh_v3_delivery_orders', 'wh_v3_logistics_prepare_requests'] as $table) {
            if (isset($selected[$table]) && isset($cols[$table]['source_type'])
                && DB::table($table)->whereRaw('LOWER(`source_type`) <> ?', ['stock_request'])->exists()) {
                $blockers[] = 'SHARED_LOGISTICS_NON_STOCK_REQUEST_PRESENT: '.$table;
            }
        }
        // Reservation rows carry physical stock-unit/batch locks and cannot be hard-deleted
        // until the Warehouse workflow has released them and rebuilt reservation balances.
        if (isset($selected['wh_fulfillment_allocations'])
            && isset($cols['wh_fulfillment_allocations']['status'])
            && DB::table('wh_fulfillment_allocations')->whereNotIn('status', ['released','cancelled'])->exists()) {
            $blockers[] = 'ACTIVE_WAREHOUSE_STOCK_RESERVATIONS_PRESENT';
        }
        // Polymorphic Warehouse events may have no foreign keys; never orphan them silently.
        $softRefs = [
            ['wh_v3_logistics_events','document_type'],
            ['wh_v3_sales_demand_events','document_type'],
            ['wh_v3_finance_events','document_source'],
            ['wh_finance_events','document_type'],
            ['wh_logistics_events','document_type'],
        ];
        foreach ($softRefs as [$table,$column]) {
            if (!isset($present[$table]) || !isset($cols[$table][$column])) continue;
            if (DB::table($table)->where(static function($q) use ($column): void {
                foreach (['%STOCK_REQUEST%','%GOODS_RECEIPT%','%DELIVERY_ORDER%',
                    '%PURCHASE%','%STOCK_IN%','%FNB_OS%','%OUTLET_SHOP%'] as $kind) {
                    $q->orWhere($column, 'like', $kind);
                }
            })->exists()) $blockers[] = 'UNTRACKED_SOFT_LINK_EVENTS_PRESENT: '.$table;
        }
        if (isset($selected['wh_v3_goods_receipts'])) {
            foreach (['outlet_inventory_posted_at','destination_inventory_posted_at','outgoing_invoice_id'] as $field) {
                if (isset($cols['wh_v3_goods_receipts'][$field])
                    && DB::table('wh_v3_goods_receipts')->whereNotNull($field)->exists()) {
                    $blockers[] = 'V3_GR_EXTERNAL_EFFECT_OR_INVOICE: '.$field;
                }
            }
        }
        if (isset($selected['pur_invoices'])) {
            if (isset($cols['pur_invoices']['journal_status']) && DB::table('pur_invoices')
                ->whereNotIn('journal_status', ['NOT_POSTED','DRAFT'])->exists()) {
                $blockers[] = 'PUR_INVOICES_JOURNAL_STATUS_PRESENT';
            }
        }
        // PRv2 is shared by other chambers: never wipe HR/GA/Operational funding by mistake.
        if (isset($selected['pur_v2_requests']) && isset($cols['pur_v2_requests']['source_chamber'])) {
            if (DB::table('pur_v2_requests')->whereNotIn('source_chamber',
                ['PURCHASING','FNB_PURCHASING','PURCHASING_PROCUREMENT','PROCUREMENT'])->exists()) {
                $blockers[] = 'PRV2_SHARED_CROSS_CHAMBER_DOCUMENTS_PRESENT';
            }
        }
        foreach (['pur_v2_disbursements','pur_v2_finance_settlements','pur_v2_reimbursement_payouts',
            'pur_v2_surplus_returns','pur_invoices','wh_supplier_payments','fnb_os_finance_payments'] as $table) {
            if (isset($selected[$table]) && isset($cols[$table]['status'])
                && DB::table($table)->whereIn(DB::raw('UPPER(`status`)'),
                    ['PAID','SETTLED','COMPLETED','DISBURSED','POSTED'])->exists()) {
                $blockers[] = 'COMPLETED_PAYMENT_OR_SETTLEMENT: '.$table;
            }
        }
        foreach (array_keys($selected) as $table) {
            if (!isset($cols[$table])) continue;
            foreach (['ledger_posting_id', 'journal_entry_id', 'posting_id'] as $col) {
                if (isset($cols[$table][$col]) && DB::table($table)->whereNotNull($col)->exists()) {
                    $blockers[] = 'LINKED_LEDGER_OR_JOURNAL: '.$table.'.'.$col;
                }
            }
            if ((str_contains($table, 'goods_receipt') || str_contains($table, 'stock_in')
                || str_contains($table,'finance_payment') || str_contains($table,'invoice_payment'))
                && isset($cols[$table]['status'])) {
                $terminal = ['POSTED','RELEASED','COMPLETED','RECEIVED','PAID','SETTLED'];
                if (DB::table($table)->whereIn(DB::raw('UPPER(`status`)'), $terminal)->exists()) {
                    $blockers[] = 'COMPLETED_PHYSICAL_OR_FINANCIAL_DOCUMENT: '.$table;
                }
            }
        }
    }

    /** Validation of a real backup file is mandatory; passing an arbitrary hash is insufficient. */
    private function backup(string $file, string $sha): array
    {
        $path = realpath($file);
        if (!$path || !is_file($path) || !is_readable($path)) throw new RuntimeException('Backup file tidak ditemukan/dapat dibaca.');
        if (!preg_match('/^[a-f0-9]{64}$/iD', $sha)) throw new RuntimeException('Backup SHA256 harus 64 karakter hex.');
        if (filesize($path) < 1024) throw new RuntimeException('Backup terlalu kecil; tidak dianggap bukti dump lengkap.');
        $real = hash_file('sha256', $path);
        if (!hash_equals(strtolower($sha), strtolower($real))) throw new RuntimeException('SHA256 backup tidak cocok.');
        return ['path'=>$path, 'sha256'=>strtolower($real), 'bytes'=>filesize($path)];
    }

    private function protectedCounts(): array
    {
        $result = [];
        foreach (config('erp_v11_i07_reset.protected', []) as $name) {
            if (DB::getSchemaBuilder()->hasTable($name)) $result[$name] = (int) DB::table($name)->count();
        }
        ksort($result, SORT_STRING);
        return $result;
    }

    public function prepare(string $scope, string $file, string $sha): array
    {
        $report = $this->inspect($scope, true);
        $backup = $this->backup($file, $sha);
        if ($report['blockers']) return $report + ['plan_id'=>null, 'backup'=>$backup];
        $data = ['version'=>'ERP-V11-I07', 'created_at'=>now()->toIso8601String(),
            'database'=>$report['database'], 'scope'=>$scope, 'environment'=>$report['environment'],
            'fingerprint'=>$report['fingerprint'], 'targets'=>$report['targets'],
            'counts'=>$report['counts'], 'protected_counts'=>$this->protectedCounts(), 'backup'=>$backup];
        $id = 'V11I07-'.strtoupper(substr(hash('sha256', $this->encode($data)), 0, 24));
        $data['plan_id'] = $id;
        $this->saveSigned($this->path('plans', $id), $data, true);
        return $report + ['plan_id'=>$id, 'backup'=>$backup];
    }

    public function apply(string $id, string $confirm, array $ack): array
    {
        if ($confirm !== self::CONFIRM) throw new RuntimeException('Frasa konfirmasi salah.');
        if (!$ack['maintenance'] || !$ack['restore_tested'] || !$ack['writers_stopped']) {
            throw new RuntimeException('ACK maintenance, backup restore-test, dan writers-stopped semuanya wajib.');
        }
        if (!filter_var(env('ERP_V11_I07_RESET_ENABLED', false), FILTER_VALIDATE_BOOLEAN)) {
            throw new RuntimeException('Tambahkan ERP_V11_I07_RESET_ENABLED=true di .env hanya selama maintenance.');
        }
        if (app()->environment('production') && !$ack['production']) {
            throw new RuntimeException('Production memerlukan --ack-production.');
        }
        $this->assertPlanId($id);
        $plan = $this->loadSigned($this->path('plans', $id));
        if ($plan['plan_id'] !== $id || $plan['version'] !== 'ERP-V11-I07'
            || $plan['database'] !== DB::connection()->getDatabaseName()
            || $plan['environment'] !== app()->environment()) {
            throw new RuntimeException('Plan tidak sesuai environment/database aktif.');
        }
        if (File::exists($this->path('runs', $id))) {
            throw new RuntimeException('Run record sudah ada: jangan mengulang reset; gunakan --verify.');
        }
        $this->backup($plan['backup']['path'], $plan['backup']['sha256']);
        $lock = 'erp_v11_i07_'.substr(hash('sha256', $plan['database']), 0, 32);
        if ((int) (DB::selectOne('SELECT GET_LOCK(?, 0) AS locked', [$lock])->locked ?? 0) !== 1) {
            throw new RuntimeException('CLI reset lain sedang memakai database lock.');
        }
        try {
            $current = $this->inspect($plan['scope'], true);
            if ($current['blockers']) throw new RuntimeException('Preflight blocked: '.implode(' | ', array_slice($current['blockers'],0,10)));
            if (!hash_equals($plan['fingerprint'], $current['fingerprint'])) {
                throw new RuntimeException('Rows/schema berubah setelah --prepare; buat plan baru.');
            }
            $before = $this->protectedCounts();
            if ($before !== $plan['protected_counts']) {
                throw new RuntimeException('Protected data counts berubah setelah --prepare; buat plan baru.');
            }
            $deleted = [];
            // One ACID transaction: all deletions roll back together on any FK/trigger/ledger failure.
            // This intentionally caps at 250k rows; bigger instances require a staged specialized executor.
            DB::transaction(function() use ($current, &$deleted, $before): void {
                foreach ($current['order'] as $table) {
                    $affected = 0;
                    do {
                        $ids = DB::table($table)->orderBy('id')->limit(500)->pluck('id')->all();
                        if (!$ids) break;
                        $batch = DB::table($table)->whereIn('id', $ids)->delete();
                        if ($batch < 1) throw new RuntimeException('Tidak ada progress DELETE: '.$table);
                        $affected += $batch;
                    } while (true);
                    $deleted[$table] = $affected;
                    if (DB::table($table)->exists()) throw new RuntimeException('Nonzero table after delete: '.$table);
                }
                if ($this->protectedCounts() !== $before) {
                    throw new RuntimeException('Protected row counts changed; rolling back all deletes.');
                }
            }, 1);
            $run = ['plan_id'=>$id,'version'=>'ERP-V11-I07','completed_at'=>now()->toIso8601String(),
                'database'=>$plan['database'],'scope'=>$plan['scope'],'deleted'=>$deleted,
                'total_deleted'=>array_sum($deleted),'protected_counts'=>$before,'result'=>'COMPLETE_PENDING_VERIFY'];
            $this->saveSigned($this->path('runs',$id), $run, true);
            return $run;
        } finally {
            DB::select('SELECT RELEASE_LOCK(?) AS released', [$lock]);
        }
    }

    public function verify(string $id): array
    {
        $this->assertPlanId($id);
        $plan = $this->loadSigned($this->path('plans', $id));
        $run = $this->loadSigned($this->path('runs', $id));
        if ($run['plan_id'] !== $plan['plan_id'] || $plan['database'] !== DB::connection()->getDatabaseName()) {
            throw new RuntimeException('Plan/run/database tidak cocok.');
        }
        $remaining = [];
        foreach ($plan['targets'] as $table) {
            $count = (int) DB::table($table)->count();
            if ($count !== 0) $remaining[$table] = $count;
        }
        $protectedOk = $run['protected_counts'] === $this->protectedCounts();
        return ['plan_id'=>$id,'remaining'=>$remaining, 'protected_counts_unchanged'=>$protectedOk,
            'deleted'=>$run['total_deleted'], 'success'=>!$remaining && $protectedOk];
    }

    private function looksLikeTarget(string $table): bool
    {
        return str_starts_with($table, 'pur_') || str_starts_with($table,'fnb_os_')
            || str_starts_with($table,'stk_request') || str_starts_with($table,'stk_goods_receipt')
            || str_starts_with($table,'wh_stock_request') || str_starts_with($table,'wh_purchase_')
            || str_starts_with($table,'wh_supplier_purchase_') || str_starts_with($table,'wh_stock_in')
            || str_starts_with($table,'wh_v3_delivery_order') || str_starts_with($table,'wh_v3_goods_receipt')
            || str_starts_with($table,'wh_v3_partial_receipt') || str_starts_with($table,'wh_v3_logistics_prepare')
            || str_starts_with($table,'wh_v13_i20_invoice_') || str_starts_with($table,'wh_v3_stock_request_review');
    }

    private function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    private function path(string $sub, string $id): string
    {
        return storage_path('app/erp-v11-i07/'.$sub.'/'.$id.'.json');
    }
    private function assertPlanId(string $id): void
    {
        if (!preg_match('/^V11I07-[A-F0-9]{24}$/D', $id)) throw new RuntimeException('Plan ID invalid.');
    }
    private function saveSigned(string $path, array $data, bool $immutable): void
    {
        File::ensureDirectoryExists(dirname($path));
        if ($immutable && File::exists($path)) throw new RuntimeException('File already exists, refusing overwrite: '.basename($path));
        $mac = hash_hmac('sha256', $this->encode($data), (string) config('app.key'));
        if (!File::put($path, $this->encode(['payload'=>$data,'mac'=>$mac]), true)) {
            throw new RuntimeException('Tidak bisa menyimpan signed plan/run.');
        }
    }
    private function loadSigned(string $path): array
    {
        if (!File::exists($path)) throw new RuntimeException('Plan/run file tidak ditemukan: '.basename($path));
        $obj = json_decode((string) File::get($path), true, 512, JSON_THROW_ON_ERROR);
        $mac = hash_hmac('sha256', $this->encode($obj['payload']), (string) config('app.key'));
        if (!hash_equals($mac, (string) ($obj['mac'] ?? ''))) {
            throw new RuntimeException('Signature plan/run mismatch; file tidak boleh diedit manual.');
        }
        return $obj['payload'];
    }
}
