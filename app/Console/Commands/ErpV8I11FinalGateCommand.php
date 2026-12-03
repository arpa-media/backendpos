<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\PurchasingV2\FundRequestV2V7I01ApprovalPolicy as LevelPolicy;
use App\Domain\PurchasingV2\FundRequestV2V7I04ExecutiveTaskContract as TaskContract;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\PurchasingV2\ErpV8I03Hf04ExecutivePermissionMatrix;
use App\Services\PurchasingV2\FundRequestV2ExecutiveService;
use App\Services\PurchasingV2\FundRequestV2V7I05ChamberApprovalGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * ERP V8 I11: bounded, READ-ONLY final regression gate.
 * Never invokes login, permission sync, decisions, payout, migrations, or GL.
 * HTTP mutation/race tests must run in an isolated staging database.
 */
final class ErpV8I11FinalGateCommand extends Command
{
    protected $signature = 'erp-v8:dana-i11-final-gate
        {--user= : Optional Executive ULID; read-only Matrix/Spatie and queue scope}
        {--request= : Optional exact request ULID}
        {--mode=ALL : ALL, PENGAJUAN, REIMBURSE}
        {--sample=40 : Maximum submitted documents inspected, 1..200}
        {--format=text : text or json}
        {--slow-ms=500 : Flag queue response over threshold in ms}
        {--probe-queue : Execute the existing queue reader for the supplied user (read-only)}
        {--strict : Return non-zero for warnings as well as failures}';

    protected $description = 'ERP V8 I11: read-only final QA gate for PRv2 / reimburse, routes, permissions, tasks and latency';

    /** @var list<array<string,mixed>> */
    private array $results = [];

    private function add(string $name, string $status, array $detail = []): void
    {
        $this->results[] = ['gate' => $name, 'status' => $status, 'detail' => $detail];
    }

    public function handle(): int
    {
        $mode = strtoupper(trim((string) $this->option('mode')));
        $format = strtolower(trim((string) $this->option('format')));
        $sample = filter_var($this->option('sample'), FILTER_VALIDATE_INT);
        $slow = filter_var($this->option('slow-ms'), FILTER_VALIDATE_INT);
        $userId = trim((string) $this->option('user'));
        $requestId = trim((string) $this->option('request'));
        if (!in_array($mode, ['ALL','PENGAJUAN','REIMBURSE'], true)
            || !in_array($format, ['text','json'], true)
            || $sample === false || $sample < 1 || $sample > 200
            || $slow === false || $slow < 10 || $slow > 60000
            || ($userId !== '' && !$this->ulid($userId))
            || ($requestId !== '' && !$this->ulid($requestId))
            || ($this->option('probe-queue') && $userId === '')) {
            $this->error('Invalid options. --sample=1..200; --slow-ms=10..60000; --probe-queue requires --user=ULID.');
            return self::FAILURE;
        }
        $started = microtime(true);
        $this->routes();
        $this->features();
        $schemaReady = $this->schemaGate();
        if ($schemaReady) $this->documents($mode, $sample, $requestId);
        else $this->add('submitted_task_integrity', 'SKIP', ['reason' => 'Missing schema; no query run']);
        if ($userId !== '') $this->actor($userId, $mode, (int) $slow);
        else $this->add('actor_matrix_spatie', 'SKIP', ['reason' => 'Supply --user=ULID to verify live grants']);
        $counts = ['PASS'=>0, 'WARN'=>0, 'FAIL'=>0, 'SKIP'=>0];
        foreach ($this->results as $row) $counts[$row['status']]++;
        $out = [
            'gate' => 'ERP-V8-I11', 'read_only' => true, 'mode' => $mode,
            'sample_limit' => $sample, 'checks' => $this->results,
            'summary' => $counts, 'elapsed_ms' => round((microtime(true)-$started)*1000, 2),
            'result' => $counts['FAIL'] > 0 ? 'BLOCKED' : ($counts['WARN'] > 0 || $counts['SKIP'] > 0 ? 'PARTIAL' : 'PASS'),
            'production_approval' => false,
            'not_executed' => ['HTTP decision POST','concurrent/racing approvals','payout/GL posting','frontend browser/Vite build'],
        ];
        if ($format === 'json') $this->line(json_encode($out, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
        else {
            $this->line('ERP V8 I11 — READ-ONLY FINAL GATE');
            foreach ($this->results as $row) $this->line(str_pad($row['status'], 5).' '.$row['gate'].' '.json_encode($row['detail'],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
            $this->line('SUMMARY '.json_encode($counts).' | '.$out['result'].' | '.$out['elapsed_ms'].' ms');
            $this->warn('READ-ONLY. Tidak mengubah status, task, permission, pembayaran, jurnal, atau data. Production approval: NOT CERTIFIED.');
        }
        return $counts['FAIL'] > 0 || ($this->option('strict') && $counts['WARN'] > 0) ? self::FAILURE : self::SUCCESS;
    }

    private function ulid(string $id): bool
    {
        return preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $id) === 1;
    }

    private function routes(): void
    {
        $checks = [
            ['GET', 'purchasing-v2/i06/executive/queue'],
            ['GET', 'purchasing-v2/i06/executive/requests/{requestId}'],
            ['POST', 'purchasing-v2/i06/executive/requests/{requestId}/decision'],
            ['GET', 'purchasing-v2/i16/reimburse/queue'],
            ['POST', 'purchasing-v2/i16/reimburse/requests/{id}/decision/{role}'],
            ['POST', 'purchasing-v2/i16/reimburse/requests/{id}/payout'],
            ['GET', 'purchasing-v2/v8/i06/monitor/records'],
        ];
        $issues = []; $found = [];
        foreach ($checks as [$method,$uri]) {
            $matches = [];
            foreach (Route::getRoutes()->getRoutes() as $route) {
                if (in_array($method, $route->methods(), true) && str_ends_with(trim($route->uri(), '/'), $uri)) $matches[] = $route;
            }
            if (count($matches) !== 1) { $issues[] = $method.' '.$uri.' expected one route, got '.count($matches); continue; }
            $middleware = $matches[0]->gatherMiddleware();
            if (!in_array('auth:sanctum', $middleware, true)) $issues[] = $method.' '.$uri.' missing auth:sanctum';
            $found[] = $method.' '.$uri;
        }
        $this->add('api_routes_and_sanctum', $issues ? 'FAIL' : 'PASS', ['checked'=>count($checks), 'found'=>count($found), 'issues'=>$issues]);
    }

    private function features(): void
    {
        $enabled = filter_var(config('purchasing_v2_i16.enabled', false), FILTER_VALIDATE_BOOLEAN);
        $posting = filter_var(config('purchasing_v2_i16.auto_gl_posting', false), FILTER_VALIDATE_BOOLEAN);
        $executive = filter_var(config('purchasing_v2_i06.executive_decisions_enabled', false), FILTER_VALIDATE_BOOLEAN);
        $this->add('feature_flags', $posting ? 'FAIL' : ((!$enabled || !$executive) ? 'WARN' : 'PASS'), [
            'executive_i06_enabled'=>$executive, 'reimburse_i16_enabled'=>$enabled,
            'reimburse_auto_gl_posting'=>$posting,
            'note'=>'Flag OFF is not changed by I11; enabling it requires operational approval.',
        ]);
    }

    private function schemaGate(): bool
    {
        $tables = ['pur_v2_requests','pur_v2_approval_tasks','pur_v2_request_events',
            'pur_v2_reimbursements', 'access_role_menu_permissions','access_menus', 'model_has_permissions'];
        try {
            $missing=[];
            foreach ($tables as $table) if (!Schema::hasTable($table)) $missing[] = $table;
            $this->add('required_database_tables', $missing ? 'FAIL' : 'PASS', ['missing'=>$missing]);
            return !$missing;
        } catch (Throwable $e) {
            $this->add('required_database_tables', 'FAIL', ['exception'=>class_basename($e)]);
            return false;
        }
    }

    private function documents(string $mode, int $sample, string $requestId): void
    {
        try {
            $query = FundRequestV2::query();
            if ($requestId !== '') $query->whereKey(strtoupper($requestId));
            else $query->where('status', 'SUBMITTED');
            if ($mode !== 'ALL') $query->where('mode', $mode);
            $docs = $query->orderByDesc('submitted_at')->orderByDesc('id')->limit($sample)->get();
            $invalid=[]; $byMode=['PENGAJUAN'=>0,'REIMBURSE'=>0]; $valid=0;
            foreach ($docs as $doc) {
                $id=(string)$doc->getKey(); $m=(string)$doc->mode;
                if (!isset($byMode[$m])) { $invalid[]=['id'=>$id,'reason'=>'UNEXPECTED_MODE']; continue; }
                $byMode[$m]++;
                if ((string)$doc->status !== 'SUBMITTED') continue; // Exact request can be historical.
                if (!in_array((string)$doc->company_code, ['BKJB','MDMF','APB'], true)
                    || (string)$doc->approval_chamber !== (string)$doc->source_chamber
                    || LevelPolicy::expectedExecutiveLevel((string)$doc->source_chamber) === null) {
                    $invalid[]=['id'=>$id,'reason'=>'INVALID_PT_CHAMBER'];continue;
                }
                $step = $m==='REIMBURSE' ? 'REIMBURSE_EXECUTIVE' : 'EXECUTIVE';
                $tasks = $doc->approvalTasks()->where('status','PENDING')->where('step_code',$step)->limit(3)->get();
                if ($tasks->count() > 1) { $invalid[]=['id'=>$id,'reason'=>'DUPLICATE_EXECUTIVE_PENDING_TASK']; continue; }
                $task = TaskContract::pendingTask($doc, $tasks);
                if (!$task) { $invalid[]=['id'=>$id,'reason'=>'MISSING_OR_INVALID_EXECUTIVE_TASK']; continue; }
                if ($task->assigned_user_id !== null && (string)$task->assigned_user_id === (string)$doc->requester_user_id) {
                    $invalid[]=['id'=>$id,'reason'=>'SELF_ASSIGNED_EXECUTIVE_TASK'];continue;
                }
                $valid++;
            }
            $this->add('submitted_task_integrity', $invalid ? 'WARN' : 'PASS', [
                'inspected'=>$docs->count(), 'valid_submitted'=>$valid, 'by_mode'=>$byMode,
                'findings'=>$invalid, 'sampled_only'=>true,
            ]);
        } catch (Throwable $e) {
            $this->add('submitted_task_integrity','FAIL',['exception'=>class_basename($e),'message'=>'Review laravel.log for detail']);
        }
    }

    private function actor(string $userId, string $mode, int $slow): void
    {
        try {
            $user=User::query()->with(['accessAssignment.role','accessAssignment.level'])->find($userId);
            if (!$user) { $this->add('actor_matrix_spatie','FAIL',['reason'=>'USER_NOT_FOUND']); return; }
            $matrix=app(ErpV8I03Hf04ExecutivePermissionMatrix::class)->inspect($user->accessAssignment);
            $status=(string)($matrix['status']??'UNKNOWN');
            $expected=array_values(array_unique((array)($matrix['desired']??[])));
            sort($expected);
            $actual=$user->permissions()->where('name','like','purchasing_v2.approval.chamber.%')->pluck('name')->unique()->all();
            $actual=array_values($actual); sort($actual);
            $missing=array_values(array_diff($expected,$actual));
            $extra=array_values(array_diff($actual,$expected));
            $pairs=app(FundRequestV2V7I05ChamberApprovalGate::class)->candidatePairs($user);
            $process=app(FundRequestV2V7I05ChamberApprovalGate::class)->candidatePairs($user,true);
            $identity=$matrix['identity']??[];
            $role=strtoupper((string)($identity['role']??''));
            $level=(string)($identity['level']??'');
            $pairList=[];$illegal=[];
            foreach ($pairs as $p) {
                $pairList[]=(string)$p->company_code.'/'.(string)$p->chamber_code;
                if ($role==='EXECUTIVE' && !LevelPolicy::isExecutiveLevelForChamber($level,(string)$p->chamber_code)) $illegal[]=(string)$p->chamber_code;
            }
            $this->add('actor_matrix_spatie', $status!=='OK' || $missing || $extra || $illegal ? 'FAIL' : 'PASS', [
                'user'=>$userId,'role'=>$role,'level'=>$level,'matrix_status'=>$status,
                'missing'=>$missing,'extra'=>$extra,'illegal_chamber_pairs'=>$illegal,
                'view_pairs'=>$pairList,'process_pair_count'=>$process->count(),
            ]);
            if (!$this->option('probe-queue')) {
                $this->add('read_only_queue_latency','SKIP',['reason'=>'Use --probe-queue --user=ULID to measure actual queue']);
                return;
            }
            $measure=[];$high=false;
            foreach ($mode==='ALL' ? ['PENGAJUAN','REIMBURSE'] : [$mode] as $m) {
                if ($m==='REIMBURSE' && !config('purchasing_v2_i16.enabled')) {
                    $measure[$m]=['status'=>'SKIP','reason'=>'REIMBURSE_FLAG_OFF'];continue;
                }
                $t=microtime(true);
                try {
                    $res=app(FundRequestV2ExecutiveService::class)->queue($user,null,null,$m);
                    $elapsed=round((microtime(true)-$t)*1000,2);
                    $high=$high||$elapsed>$slow;
                    $measure[$m]=['status'=>'OK','items_returned'=>count((array)($res['items']??[])),
                        'has_more'=>(bool)($res['has_more']??false),
                        'scan_truncated'=>(bool)($res['scan_truncated']??false),'ms'=>$elapsed];
                } catch (Throwable $e) {
                    $measure[$m]=['status'=>'ERROR','exception'=>class_basename($e)];$high=true;
                }
            }
            $this->add('read_only_queue_latency',$high?'WARN':'PASS',['threshold_ms'=>$slow,'by_mode'=>$measure]);
        } catch (Throwable $e) {
            $this->add('actor_matrix_spatie','FAIL',['exception'=>class_basename($e),'reason'=>'Inspect backend logs']);
        }
    }
}
