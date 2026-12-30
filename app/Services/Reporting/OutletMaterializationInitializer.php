<?php

namespace App\Services\Reporting;

use App\Services\ReportDailySummaryService;
use App\Support\TransactionDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Durable, one-outlet initialization of the existing reporting pipeline.
 * The recovery request is an outbox, not a readiness/zero-sales marker.
 * Only the standard reporting worker may build summaries.
 */
final class OutletMaterializationInitializer
{
    public const PIPELINE = 'full';
    public const TRIGGER = 'outlet_init';
    public const MAX_DAYS = 762;

    private const ACTIVE_RUNS = ['queued', 'running', 'pause_requested', 'paused', 'cancel_requested', 'waiting_window'];

    public function missingSchema(): array
    {
        $required = [
            'outlets' => ['id', 'code', 'name', 'type', 'timezone', 'created_at'],
            'sales' => ['id', 'outlet_id', 'created_at', 'sale_number', 'status', 'deleted_at'],
            'report_materialization_settings' => ['id', 'rolling_days', 'timezone', 'date_chunk'],
            'report_materialization_recovery_requests' => ['id', 'pipeline', 'outlet_ids', 'date_from', 'date_to', 'status', 'requested_by', 'run_id', 'created_at', 'updated_at', 'attached_at', 'completed_at'],
            'report_materialization_runs' => ['id', 'trigger', 'pipeline', 'mode', 'outlet_ids', 'date_from', 'date_to', 'status', 'last_error'],
            'report_materialization_run_chunks' => ['id', 'run_id', 'stage', 'status', 'outlet_ids', 'available_at', 'lease_expires_at', 'worker_token', 'dispatch_token', 'last_error'],
            'report_sale_business_dates' => ['sale_id', 'outlet_id', 'business_date', 'business_timezone'],
            'report_sale_business_date_coverage' => ['outlet_id', 'business_date', 'business_timezone', 'synced_at'],
            'report_daily_summary_refresh_queue' => ['outlet_id', 'business_date', 'status', 'last_touched_at', 'queued_at', 'updated_at'],
            'report_daily_summary_coverage' => ['outlet_id', 'business_date', 'synced_at'],
            'report_hourly_summary_coverage' => ['outlet_id', 'business_date', 'synced_at', 'source_daily_synced_at'],
            'report_monthly_summary_coverage' => ['outlet_id', 'business_month', 'source_daily_max_synced_at', 'synced_at'],
        ];
        foreach (['sales', 'payment', 'channel', 'category', 'product', 'variant'] as $family) {
            $required['report_daily_'.$family.'_summaries'] = ['outlet_id', 'business_date'];
            $required['report_monthly_'.$family.'_summaries'] = ['outlet_id', 'business_month'];
        }
        $required['report_daily_sales_summaries'][] = 'trx_count';
        $required['report_daily_sales_summaries'][] = 'grand_sales';
        $required['report_hourly_sales_summaries'] = ['outlet_id', 'business_date'];
        $required['report_hourly_product_summaries'] = ['outlet_id', 'business_date'];

        $missing = [];
        foreach ($required as $table => $columns) {
            if (!Schema::hasTable($table) || !Schema::hasColumns($table, $columns)) {
                $missing[] = $table;
            }
        }
        return $missing;
    }

    public function eligible(object $outlet): bool
    {
        return strtolower((string)($outlet->type ?? 'outlet')) === 'outlet'
            && (!isset($outlet->is_active) || (bool)$outlet->is_active);
    }

    public function exactOutlet(string $id): ?object
    {
        if (trim($id) === '') return null;
        $row = DB::table('outlets')->where('id', $id)->first();
        return $row && (string)$row->id === $id && $this->eligible($row) ? $row : null;
    }

    /** The rolling range AND the console's 14 previous calendar months. */
    public function plan(object $outlet, object $settings): array
    {
        $appTz = TransactionDate::appTimezone();
        $settingsTz = TransactionDate::normalizeTimezone($settings->timezone ?? null, $appTz);
        $outletTz = TransactionDate::normalizeTimezone($outlet->timezone ?? null, $appTz);
        $clock = CarbonImmutable::now($settingsTz);
        $rolling = max(1, min(730, (int)($settings->rolling_days ?? 370)));
        $rollingStart = $clock->subDays($rolling - 1)->startOfMonth()->toDateString();
        $calendarStart = $clock->subMonthsNoOverflow(14)->startOfMonth()->toDateString();
        $from = min($rollingStart, $calendarStart);
        // The worker's app-timezone readiness rule and the actual outlet day
        // must both have started. Never seed tomorrow or mark a premature day.
        $to = min(
            TransactionDate::businessTodayDateString($settingsTz),
            TransactionDate::businessTodayDateString($outletTz),
            TransactionDate::businessTodayDateString($appTz)
        );
        $days = (int)CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1;
        if ($from > $to || $days < 1 || $days > self::MAX_DAYS) {
            throw new RuntimeException('Outlet materialization range outside bounded horizon.');
        }
        return [
            'date_from' => $from, 'date_to' => $to, 'days' => $days,
            'rolling_days' => $rolling, 'calendar_months_back' => 14,
            'app_timezone' => $appTz, 'reporting_timezone' => $settingsTz, 'outlet_timezone' => $outletTz,
            'calendar_today' => $clock->toDateString(),
            'current_business_date_deferred' => $to < $clock->toDateString(),
        ];
    }

    /** Safe in the scheduler and in every init chunk: no fallback to ALL. */
    public function validQueuedScope(array $ids, string $from, string $to): bool
    {
        if (!array_is_list($ids) || count($ids) !== 1 || !is_string($ids[0]) || !$this->exactOutlet($ids[0])) return false;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $to) || $to < $from) return false;
        try {
            $start = CarbonImmutable::parse($from);
            $end = CarbonImmutable::parse($to);
            if ($start->toDateString() !== $from || $end->toDateString() !== $to) return false;
            if ($start->diffInDays($end) + 1 > self::MAX_DAYS) return false;
            $outlet = $this->exactOutlet($ids[0]);
            $settings = DB::table('report_materialization_settings')->where('id','default')->first();
            return $outlet && $settings && $to <= $this->plan($outlet, $settings)['date_to'];
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Called only when the outlet insert has committed. Failure does not turn a
     * successful outlet create into a misleading HTTP 500. CLI can retry.
     */
    public function afterCreate(string $outletId, ?string $userId): array
    {
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->enqueueSafely($outletId, $userId));
            return ['status'=>'AFTER_COMMIT_PENDING', 'request_id'=>null];
        }
        return $this->enqueueSafely($outletId, $userId);
    }

    private function enqueueSafely(string $id, ?string $userId): array
    {
        try {
            $result = $this->enqueue($id, $userId);
            if (str_starts_with($result['status'], 'SAFE_STOP')) {
                Log::warning('Outlet materialization initialization not queued', ['outlet_id'=>$id, 'status'=>$result['status']]);
            }
            return $result;
        } catch (Throwable $e) {
            Log::error('Outlet materialization initialization failed', ['outlet_id'=>$id, 'exception'=>get_class($e)]);
            return ['status'=>'SAFE_STOP_ENQUEUE_FAILED', 'request_id'=>null];
        }
    }

    /** No direct job dispatch or run cancellation; scheduler consumes this row. */
    public function enqueue(string $id, ?string $userId = null): array
    {
        $outlet = $this->exactOutlet($id);
        if (!$outlet) return ['status'=>'SKIPPED_NOT_ACTIVE_OUTLET', 'request_id'=>null];
        $missing = $this->missingSchema();
        if ($missing !== []) return ['status'=>'SAFE_STOP_SCHEMA_NOT_READY', 'request_id'=>null, 'missing_schema'=>$missing];

        return DB::transaction(function () use ($id, $userId): array {
            // Same serialization lock used by ReportingMaterializationOrchestrator.
            $settings = DB::table('report_materialization_settings')->where('id','default')->lockForUpdate()->first();
            if (!$settings) return ['status'=>'SAFE_STOP_SETTINGS_NOT_READY', 'request_id'=>null];
            $outlet = $this->exactOutlet($id);
            if (!$outlet) return ['status'=>'SKIPPED_NOT_ACTIVE_OUTLET', 'request_id'=>null];
            $plan = $this->plan($outlet, $settings);

            // Reuse an unfinished request for exactly this outlet, even if the
            // date rolled over during its run. No parallel duplicate ranges.
            $existingRows = $this->requests($id)->whereIn('status', ['queued','attached'])
                ->orderByDesc('created_at')->lockForUpdate()->get();
            foreach ($existingRows as $existing) {
                if (!$this->matchesExact($existing, $id)) continue;
                if ($existing->status === 'attached') {
                    $runStatus = $existing->run_id
                        ? DB::table('report_materialization_runs')->where('id',$existing->run_id)->value('status') : null;
                    if (!in_array($runStatus,self::ACTIVE_RUNS,true)) {
                        // Stale attachment after missing/terminal run. Do not
                        // alter the run or another outlet; retain failed history.
                        DB::table('report_materialization_recovery_requests')->where('id',$existing->id)
                            ->where('status','attached')->update(['status'=>'failed','completed_at'=>now(),'updated_at'=>now()]);
                        continue;
                    }
                }
                return ['status'=>'ALREADY_QUEUED_OR_ATTACHED', 'request_id'=>(string)$existing->id, 'plan'=>$plan];
            }
            $requestId = (string)Str::ulid();
            DB::table('report_materialization_recovery_requests')->insert([
                'id'=>$requestId, 'requested_by'=>$userId ?: null, 'pipeline'=>self::PIPELINE,
                'outlet_ids'=>json_encode([$id], JSON_THROW_ON_ERROR),
                'date_from'=>$plan['date_from'], 'date_to'=>$plan['date_to'], 'status'=>'queued',
                'created_at'=>now(), 'updated_at'=>now(),
            ]);
            return ['status'=>'QUEUED', 'request_id'=>$requestId, 'plan'=>$plan];
        }, 3);
    }

    private function requests(string $id)
    {
        return DB::table('report_materialization_recovery_requests')
            ->where('pipeline', self::PIPELINE)->whereJsonContains('outlet_ids', $id);
    }

    private function matchesExact(object $row, string $id): bool
    {
        return json_decode((string)$row->outlet_ids, true) === [$id];
    }

    /** Read-only; no calls to recoveryStatus/runDetail (those may write). */
    public function audit(string $id, ReportDailySummaryService $daily, ReportMonthlySummaryService $monthly): array
    {
        $outlet = DB::table('outlets')->where('id',$id)->first();
        if (!$outlet || (string)$outlet->id !== $id) return ['status'=>'SAFE_STOP_OUTLET_NOT_FOUND'];
        $identity = ['id'=>$id,'code'=>$outlet->code,'name'=>$outlet->name,'type'=>$outlet->type,
            'active'=>!isset($outlet->is_active) || (bool)$outlet->is_active,'created_at'=>$outlet->created_at];
        if (!$this->eligible($outlet)) return ['status'=>'SKIPPED_NOT_ACTIVE_OUTLET','outlet'=>$identity];
        $missing = $this->missingSchema();
        if ($missing !== []) return ['status'=>'SAFE_STOP_SCHEMA_NOT_READY','outlet'=>$identity,'missing_schema'=>$missing];
        $settings = DB::table('report_materialization_settings')->where('id','default')->first();
        if (!$settings) return ['status'=>'SAFE_STOP_SETTINGS_NOT_READY','outlet'=>$identity];
        $plan = $this->plan($outlet,$settings);
        $from = $plan['date_from']; $to = $plan['date_to'];
        $ds = $daily->readContractStatus([$id],$from,$to,TransactionDate::appTimezone());
        $dirty = array_fill_keys($ds['dirty_business_dates'] ?? [], true);
        $hourlyReadyDates = DB::table('report_daily_summary_coverage as d')
            ->join('report_hourly_summary_coverage as h',function($j): void {
                $j->on('h.outlet_id','=','d.outlet_id')->on('h.business_date','=','d.business_date');
            })->where('d.outlet_id',$id)->whereBetween('d.business_date',[$from,$to])
            ->whereNotNull('h.source_daily_synced_at')->whereColumn('h.source_daily_synced_at','>=','d.synced_at')
            ->distinct()->pluck('d.business_date')->map(fn($v)=>(string)$v);
        $hourlyReady = $hourlyReadyDates->filter(fn ($date) => !isset($dirty[$date]))->count();
        $months = [];
        for ($m=CarbonImmutable::parse($from)->startOfMonth(); $m->endOfMonth()->toDateString() < $to; $m=$m->addMonth()) {
            // Never expect a future/unstarted day in a monthly period.
            $ms = $monthly->readContractStatus([$id],$m->toDateString());
            $months[] = ['month'=>$m->format('Y-m'),'ready'=>(bool)($ms['ready']??false),'state'=>$ms['state']??null];
        }
        $monthlyReady = count(array_filter($months,fn($m)=>$m['ready']));
        $raw = DB::table('sales')->where('outlet_id',$id)->selectRaw('COUNT(*) as total, MIN(created_at) as first_created_at, MAX(created_at) as last_created_at')->first();
        $paid = (int)DB::table('sales')->where('outlet_id',$id)->where('status','PAID')->whereNull('deleted_at')->count();
        $indexed = DB::table('report_sale_business_dates')->where('outlet_id',$id)
            ->selectRaw('COUNT(*) as total, MIN(business_date) as first_business_date, MAX(business_date) as last_business_date')->first();
        $indexedRange = (int)DB::table('report_sale_business_dates as b')->join('sales as s','s.id','=','b.sale_id')
            ->where('b.outlet_id',$id)->where('s.outlet_id',$id)->where('s.status','PAID')->whereNull('s.deleted_at')
            ->whereBetween('b.business_date',[$from,$to])->count();
        $summary = DB::table('report_daily_sales_summaries')->where('outlet_id',$id)->whereBetween('business_date',[$from,$to])
            ->selectRaw('COALESCE(SUM(trx_count),0) as trx_count, COALESCE(SUM(grand_sales),0) as grand_sales')->first();
        $parity = (int)$summary->trx_count === $indexedRange && ($paid !== 0 || ((int)$summary->trx_count === 0 && (float)$summary->grand_sales === 0.0 && (int)$indexed->total === 0));
        $coverageReady = (bool)($ds['ready']??false) && $hourlyReady === $plan['days'] && $monthlyReady === count($months);
        $latest = $this->requests($id)->orderByDesc('created_at')->orderByDesc('id')->get()->first(fn($r)=>$this->matchesExact($r,$id));
        $active = DB::table('report_materialization_runs')->whereIn('status',self::ACTIVE_RUNS)->orderBy('created_at')->first(['id','status','trigger','date_from','date_to','last_error']);
        $run = $latest && $latest->run_id ? DB::table('report_materialization_runs')->where('id',$latest->run_id)->first(['id','status','trigger','current_stage','progress_percent','failed_chunks','last_error']) : null;
        $orphaned = $latest && $latest->status==='attached' && (!$run || !in_array($run->status,self::ACTIVE_RUNS,true));
        $status = !$parity && $coverageReady ? 'READ_ONLY_DATA_REVIEW' : ($coverageReady ? 'READ_ONLY_COVERAGE_READY_UAT_PENDING'
            : ($orphaned || ($latest && $latest->status==='failed') ? 'READ_ONLY_RETRY_REQUIRED'
            : ($latest && in_array($latest->status,['queued','attached'],true) ? 'READ_ONLY_PENDING' : 'READ_ONLY_MISSING_COVERAGE')));
        return [
            'status'=>$status,'outlet'=>$identity,'plan'=>$plan,'coverage_ready'=>$coverageReady,
            'daily'=>$ds,'hourly'=>['expected_days'=>$plan['days'],'ready_days'=>$hourlyReady,'missing_days'=>max(0,$plan['days']-$hourlyReady)],
            'monthly'=>['expected_months'=>count($months),'ready_months'=>$monthlyReady,'months'=>$months],
            'sales_evidence'=>['raw_sales_all_statuses'=>(int)$raw->total,'raw_paid_not_deleted_all_dates'=>$paid,
                'first_raw_created_at'=>$raw->first_created_at,'last_raw_created_at'=>$raw->last_created_at,
                'indexed_first_business_date'=>$indexed->first_business_date,'indexed_last_business_date'=>$indexed->last_business_date,
                'indexed_paid_in_range'=>$indexedRange,'daily_trx_in_range'=>(int)$summary->trx_count,
                'daily_grand_sales_in_range'=>(string)$summary->grand_sales,'index_summary_parity'=>$parity,
                'note'=>'Raw timestamps and indexed business dates are distinct; legacy business dates may precede outlet creation. Index can be incomplete until materialization.'],
            'request'=>$latest ? ['id'=>$latest->id,'status'=>$latest->status,'date_from'=>$latest->date_from,'date_to'=>$latest->date_to,'run_id'=>$latest->run_id] : null,
            'run'=>$run,'active_engine_run'=>$active,
            'scheduler_last_tick_at'=>$settings->last_tick_at??null,'worker_last_heartbeat_at'=>$settings->last_worker_heartbeat_at??null,
            'reporting_auto_enabled'=>(bool)($settings->auto_enabled??true),
            'note'=>'Read-only check; no readiness override. Late sync uses existing refresh pipeline.',
        ];
    }
}
