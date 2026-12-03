<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Support\PurchasingV2\I19ReadinessRules as Rules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Read-only deployment audit. All DB calls are SELECT/information_schema.
 * This class MUST NOT be wired to HTTP, scheduler, queue, reset or GL posting.
 */
final class I19ReadinessService
{
    /** @return array<string,mixed> */
    public function inspect(bool $sample = false, int $sampleLimit = 100): array
    {
        if ($sampleLimit < 1 || $sampleLimit > 500) throw new RuntimeException('Sample limit harus 1..500.');
        $result = [
            'audit' => 'ERP-Purchasing-V2-I19', 'read_only' => true,
            'environment' => app()->environment(),
            'database_driver' => DB::getDriverName(),
            'database_fingerprint' => substr(hash('sha256', (string)DB::connection()->getDatabaseName()), 0, 16),
            'sample_requested' => $sample, 'sample_limit' => $sampleLimit,
            'sample_checked' => 0, 'missing_tables' => [],
            'blockers' => [], 'warnings' => [],
            'checked_at' => now()->toIso8601String(),
        ];
        if (DB::getDriverName() !== 'mysql') {
            $this->block($result, 'MYSQL_REQUIRED', 'Verifikasi information_schema hanya untuk MySQL/MariaDB.');
            return $this->finish($result);
        }
        // A release gate cannot enable GL or dangerous clone reset as a side effect.
        if (config('purchasing_v2_i14.posting_enabled', false) === true) {
            $this->block($result, 'GL_ENABLED_REQUIRES_EXTERNAL_SIGNOFF', 'Matikan flag GL sampai UAT jurnal, COA, PPN/PPh dan rekonsiliasi disetujui.');
        }
        if (config('purchasing_v2_i18.allow_execute', false) === true) {
            $this->block($result, 'RESET_EXECUTION_FLAG_ACTIVE', 'Reset I18 harus tetap dimatikan pada environment deployment normal.');
        }
        if (config('app.debug', false) && app()->environment('production')) {
            $this->block($result, 'DEBUG_IN_PRODUCTION', 'APP_DEBUG tidak boleh aktif pada production.');
        }
        if (config('purchasing_v2_i16.auto_gl_posting', false) === true) {
            $this->block($result, 'REIMBURSE_GL_NOT_RECONCILED', 'Auto-posting reimburse memerlukan UAT akuntansi tersendiri.');
        }
        foreach (['finance_chart_of_accounts','finance_treasury_accounts','access_portals','access_menus',
            'permissions','v17_user_company_memberships','v17_user_company_chambers',
            'v17_company_chamber_executives'] as $table) {
            if (!Schema::hasTable($table)) $this->block($result, 'REQUIRED_MASTER_MISSING', $table);
        }
        foreach (Rules::TABLE_COLUMNS as $table => $columns) {
            if (!Schema::hasTable($table)) {
                $result['missing_tables'][] = $table;
                $this->block($result,'SIDECAR_TABLE_MISSING',$table);
                continue;
            }
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table,$column)) $this->block($result,'COLUMN_MISSING',$table.'.'.$column);
            }
        }
        if (!Schema::hasTable('migrations')) {
            $this->block($result,'MIGRATION_LOG_MISSING','Tabel migrations tidak tersedia.');
        } else {
            $applied = DB::table('migrations')->whereIn('migration', Rules::MIGRATIONS)->pluck('migration')->all();
            $missing = array_values(array_diff(Rules::MIGRATIONS, $applied));
            foreach ($missing as $file) $this->block($result,'MIGRATION_NOT_APPLIED',$file);
        }
        $this->checkUniqueIndexes($result);
        $this->checkPermissionCatalog($result);
        if ($sample && $result['missing_tables'] === []) {
            $this->inspectSamples($result,$sampleLimit);
        } elseif ($sample) {
            $this->warn($result,'SAMPLE_SKIPPED','Skema sidecar belum lengkap. Tidak ada data transaksi diperiksa.');
        }
        $this->warn($result,'MANUAL_UAT_REQUIRED',
            'Lulus read-only audit bukan bukti uji transaksi end-to-end, Spatie login, transfer, bank, GL atau restore database.');
        return $this->finish($result);
    }

    private function checkUniqueIndexes(array &$result): void
    {
        $db = (string) DB::connection()->getDatabaseName();
        $rows = DB::select('SELECT TABLE_NAME AS t, INDEX_NAME AS i, COLUMN_NAME AS c, SEQ_IN_INDEX AS pos, NON_UNIQUE AS non_unique
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND NON_UNIQUE = 0
            ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX', [$db]);
        $unique = [];
        foreach ($rows as $r) $unique[$r->t][$r->i][] = (string)$r->c;
        foreach (Rules::UNIQUE_COLUMNS as $table => $variants) {
            if (in_array($table,$result['missing_tables'],true)) continue;
            foreach ($variants as $expected) {
                $found = false;
                foreach ($unique[$table] ?? [] as $columns) {
                    if (Rules::uniqueIndexMatches($columns,$expected)) { $found=true; break; }
                }
                if (!$found) $this->block($result,'UNIQUE_GUARD_MISSING',$table.'('.implode(',',$expected).')');
            }
        }
    }

    private function checkPermissionCatalog(array &$result): void
    {
        if (!Schema::hasTable('access_menus') || !Schema::hasTable('permissions')) return;
        $catalog = \App\Support\PurchasingV2\FundRequestV2PermissionCatalog::class;
        if (!class_exists($catalog)) {
            $this->block($result,'I03_CATALOG_MISSING','Kelas FundRequestV2PermissionCatalog tidak ditemukan.');
            return;
        }
        foreach ($catalog::menus() as $code => $definition) {
            $menu = DB::table('access_menus')->where('code',$code)->first(['code','permission_view','permission_create','permission_update','is_active']);
            if (!$menu) { $this->block($result,'ACCESS_MENU_MISSING',$code); continue; }
            foreach (['permission_view','permission_create','permission_update'] as $field) {
                if (($menu->$field ?? null) !== $definition[$field]) $this->block($result,'ACCESS_MENU_PERMISSION_DRIFT',$code.':'.$field);
            }
            if (!(bool)$menu->is_active) $this->warn($result,'ACCESS_MENU_DISABLED',$code);
        }
        $missing = array_values(array_diff($catalog::permissions(),DB::table('permissions')->where('guard_name','web')->whereIn('name',$catalog::permissions())->pluck('name')->all()));
        foreach ($missing as $name) $this->block($result,'SPATIE_PERMISSION_MISSING',$name);
        $this->warn($result,'ACCESS_MATRIX_MANUAL',
            'Grant per role/level/PT tidak dapat dibuktikan dari katalog: wajib UAT akun nyata dan revoke test.');
    }

    private function inspectSamples(array &$result, int $limit): void
    {
        $rows = DB::table('pur_v2_requests')
            ->select(['id','mode','status','lock_version','company_code'])
            ->orderByDesc('id')->limit($limit)->get();
        $ids = $rows->pluck('id')->all();
        if (!$ids) { $this->warn($result,'NO_SAMPLE_RECORDS','Belum ada transaksi V2. UAT end-to-end wajib dilakukan.'); return; }
        $lookups = [
            'po'=>['pur_v2_purchase_orders',['request_id','estimated_total','company_code']],
            'ap'=>['pur_v2_ap_liabilities',['request_id','provisional_amount','company_code','status']],
            'release'=>['pur_v2_disbursements',['request_id','amount','company_code']],
            'realization'=>['pur_v2_realizations',['request_id','actual_total','classification','company_code']],
            'gr'=>['pur_v2_goods_receipts',['request_id','actual_total','company_code']],
            'settlement'=>['pur_v2_finance_settlements',['request_id','status']],
            'final_review'=>['pur_v2_final_reviews',['request_id','status']],
            'tax_review'=>['pur_v2_tax_reviews',['request_id','status']],
            'reimbursement'=>['pur_v2_reimbursements',['request_id','total_paid']],
            'payout'=>['pur_v2_reimbursement_payouts',['request_id','amount']],
        ];
        $data = [];
        foreach ($lookups as $key => [$table, $columns]) {
            $mapped = [];
            foreach (DB::table($table)->whereIn('request_id',$ids)->get($columns) as $record) {
                $requestId = (string)$record->request_id;
                if (isset($mapped[$requestId])) $this->block($result,'DUPLICATE_RELATION',$key.'#'.substr(hash('sha256',$requestId),0,12));
                $mapped[$requestId] = (array)$record;
            }
            $data[$key]=$mapped;
        }
        $events=[];
        foreach (DB::table('pur_v2_request_events')->whereIn('request_id',$ids)
            ->select(['request_id','sequence_no','to_status'])->orderBy('request_id')->orderByDesc('sequence_no')->get() as $event) {
            $requestId=(string)$event->request_id;
            if (!isset($events[$requestId])) $events[$requestId]=(array)$event;
        }
        foreach ($rows as $row) {
            $id=(string)$row->id;
            $facts=['last_event'=>$events[$id]??null];
            foreach ($lookups as $key => $_) $facts[$key]=$data[$key][$id]??null;
            foreach (Rules::evaluate((array)$row,$facts) as $code) {
                $this->block($result,'INVARIANT_'.$code,'request_ref='.substr(hash('sha256',$id),0,12));
            }
            $result['sample_checked']++;
        }
        if (count($ids)===$limit) $this->warn($result,'SAMPLE_ONLY','Hanya '.$limit.' request ULID terbaru diperiksa; bukan seluruh histori.');
    }

    private function block(array &$report, string $code, string $message): void { $report['blockers'][]=['code'=>$code,'detail'=>$message]; }
    private function warn(array &$report, string $code, string $message): void { $report['warnings'][]=['code'=>$code,'detail'=>$message]; }
    private function finish(array $result): array
    {
        $result['blocker_count']=count($result['blockers']);
        $result['warning_count']=count($result['warnings']);
        $result['gate']=$result['blocker_count']>0?'NO_GO':'READ_ONLY_PASS_MANUAL_UAT_REQUIRED';
        return $result;
    }
}
