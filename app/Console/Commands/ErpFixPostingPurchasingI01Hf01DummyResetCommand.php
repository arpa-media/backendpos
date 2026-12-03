<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpFixPostingPurchasing\I01V2ResetService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * I01-HF01: separate CLI. I01 original is never modified.
 * Explicit, signed test-only exception for RELEASED disbursements; all other
 * I01 safety checks (journal, FK, stock, cross-PT, drift) are retained.
 */
final class ErpFixPostingPurchasingI01Hf01DummyResetCommand extends Command
{
    private const CONTRACT = 'ERP-FIX-POSTING-PURCHASING-I01-HF01';
    private const DUMMY_BLOCKER = 'BANK_FUNDS_RELEASED_MUST_RECONCILE: pur_v2_disbursements';
    private const CONFIRM = 'DELETE DUMMY V2 PENGAJUAN REIMBURSE';

    protected $signature = 'erp:fix-purchasing-i01-hf01-reset
        {--preview : READ_ONLY preview; default}
        {--prepare : Create a signed exact-row plan after tested DB backup}
        {--execute : Execute a previously signed plan}
        {--verify : READ_ONLY verification after execute}
        {--plan= : Plan ID created using --prepare}
        {--ack-dummy-funds : Confirm every RELEASED transfer in target set is dummy, no real bank money movement}
        {--backup-file= : Absolute path to restored/tested full database backup}
        {--backup-sha256= : SHA256 of full database backup}
        {--ack-restore-tested : Backup actually passed restore test}
        {--ack-writers-stopped : All API/cron/queue/integration writers are stopped}
        {--ack-production : Explicit production reset acknowledgement}
        {--confirm= : Exact text DELETE DUMMY V2 PENGAJUAN REIMBURSE}
        {--json : Output JSON for review}';

    protected $description = 'HF01: scoped dummy Fund Released override for reset of V2-only PR/Reimburse. Legacy and master protected.';

    public function handle(I01V2ResetService $service): int
    {
        try {
            $n = (int)(bool)$this->option('prepare') + (int)(bool)$this->option('execute')
                + (int)(bool)$this->option('verify');
            if ($n>1 || ($n>0 && (bool)$this->option('preview'))) {
                throw new RuntimeException('Pilih tepat satu mode preview, prepare, execute, verify.');
            }
            if ((bool)$this->option('verify')) return $this->verify($service);
            if ((bool)$this->option('execute')) return $this->executePlan($service);
            $report=$this->authorizedInventory($service,(bool)$this->option('ack-dummy-funds'));
            if ((bool)$this->option('prepare')) {
                if (!(bool)$this->option('ack-dummy-funds')) throw new RuntimeException('Wajib --ack-dummy-funds untuk prepare.');
                if (!(bool)$this->option('ack-restore-tested')) throw new RuntimeException('Wajib uji restore backup dan --ack-restore-tested.');
                $backup=['path'=>(string)$this->option('backup-file'),
                    'sha256'=>strtolower(trim((string)$this->option('backup-sha256')))];
                $this->assertBackup($backup);
                if (!$report['safe_to_prepare']) {
                    $this->printResult('SAFE_STOP',$report,'Blocker lain/target kosong: prepare ditolak.');
                    return self::FAILURE;
                }
                $id='I01HF01-'.(string)Str::ulid();
                $unsigned=[
                    'contract'=>self::CONTRACT,'plan_id'=>$id,'created_at'=>now()->toIso8601String(),
                    'authorized_dummy_release'=>true,'report'=>$report,'backup'=>$backup,
                ];
                $payload=$unsigned+['signature'=>$this->sign($unsigned)];
                $dir=$this->planDir();
                File::ensureDirectoryExists($dir);
                $filename=$dir.DIRECTORY_SEPARATOR.$id.'.json';
                if (File::exists($filename)) throw new RuntimeException('Plan sudah ada: '.$id);
                $bytes=File::put($filename,json_encode($payload,
                    JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
                if ($bytes===false || !File::isFile($filename)) throw new RuntimeException('Plan file gagal ditulis.');
                $this->printResult('PREPARED',$report,'Tidak ada database writes. Plan terikat kepada data dan backup.',[
                    'plan_id'=>$id,'backup_sha256'=>$backup['sha256'],
                ]);
                return self::SUCCESS;
            }
            $this->printResult($report['blockers']?'SAFE_STOP':'READY_TO_PREPARE_DUMMY_OVERRIDE',
                $report,'Preview READ_ONLY; RELEASED dummy hanya diizinkan dengan --ack-dummy-funds.');
            return $report['blockers']?self::INVALID:self::SUCCESS;
        } catch (Throwable $e) {
            $this->printResult('SAFE_STOP',null,$e->getMessage());
            return self::FAILURE;
        }
    }

    private function authorizedInventory(I01V2ResetService $service,bool $ackDummy): array
    {
        $report=$service->inspect();
        $report['contract']=self::CONTRACT;
        $report['authorized_dummy_release']=$ackDummy;
        $report['overridden_blockers']=[];
        if ($ackDummy) {
            $original=$report['blockers'];
            $report['blockers']=array_values(array_filter($original,
                static fn(string $issue):bool=>$issue!==self::DUMMY_BLOCKER));
            if (count($report['blockers'])<count($original)) {
                $report['overridden_blockers'][]=self::DUMMY_BLOCKER;
                $report['warnings'][]='DUMMY_RELEASE_ACKNOWLEDGED: status RELEASED hanya simulasi; tidak ada uang bank sungguhan.';
            }
        }
        $report['safe_to_prepare']=$ackDummy && $report['root_count']>0 && $report['total_rows']>0
            && $report['blockers']===[];
        return $report;
    }

    private function executePlan(I01V2ResetService $service): int
    {
        if (!(bool)$this->option('ack-dummy-funds')) throw new RuntimeException('Wajib --ack-dummy-funds.');
        if ((string)$this->option('confirm')!==self::CONFIRM) throw new RuntimeException('Frasa --confirm tidak tepat.');
        if (!(bool)$this->option('ack-restore-tested') || !(bool)$this->option('ack-writers-stopped')) {
            throw new RuntimeException('Wajib --ack-restore-tested dan --ack-writers-stopped.');
        }
        if (app()->environment('production') && !(bool)$this->option('ack-production')) {
            throw new RuntimeException('Production membutuhkan --ack-production; uji pada clone terlebih dahulu.');
        }
        $plan=$this->loadPlan();
        $this->assertBackup($plan['backup']);
        $expected=$plan['report'];
        $out=DB::transaction(function () use ($service,$expected):array {
            DB::table('pur_v2_requests')->whereIn('mode',I01V2ResetService::MODES)
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $fresh=$this->authorizedInventory($service,true);
            if (!$fresh['safe_to_prepare'] || !hash_equals((string)$fresh['snapshot_sha256'],
                (string)$expected['snapshot_sha256'])
                || $fresh['schema_sha256']!==$expected['schema_sha256']
                || $fresh['selection']!==$expected['selection']
                || $fresh['delete_order']!==$expected['delete_order']
                || $fresh['overridden_blockers']!==$expected['overridden_blockers']) {
                throw new RuntimeException('PLAN_OR_DATABASE_CHANGED: seluruh transaksi rollback; siapkan plan baru.');
            }
            // Intentionally reuse exact-row FK-safe I01 deletion implementation.
            $deleted=$service->deleteSelected($fresh);
            $verified=$service->remaining($fresh);
            if (!$verified['zero']) throw new RuntimeException('VERIFY_NOT_ZERO: semua DELETE rollback.');
            return ['deleted_rows'=>array_sum($deleted),'deleted_by_table'=>$deleted,'verification'=>$verified];
        },1);
        $this->printResult('EXECUTED_VERIFIED_ZERO',$expected,
            'Transaksi V2 dummy dihapus atomically; legacy/master dan jurnal history tidak dihapus.',$out);
        return self::SUCCESS;
    }

    private function verify(I01V2ResetService $service): int
    {
        $plan=$this->loadPlan();
        $remaining=$service->remaining($plan['report']);
        $this->printResult($remaining['zero']?'VERIFIED_ZERO':'REMAINING_ROWS',$plan['report'],
            'READ_ONLY: verifikasi Scope A dan protected domains.',$remaining);
        return $remaining['zero']?self::SUCCESS:self::INVALID;
    }

    private function loadPlan(): array
    {
        $id=trim((string)$this->option('plan'));
        if (preg_match('/^I01HF01-[0-9A-HJKMNP-TV-Z]{26}$/D',$id)!==1) {
            throw new RuntimeException('Plan ID HF01 tidak valid.');
        }
        $filename=$this->planDir().DIRECTORY_SEPARATOR.$id.'.json';
        if (!File::isFile($filename)) throw new RuntimeException('Plan tidak ditemukan: '.$id);
        $plan=json_decode((string)File::get($filename),true,512,JSON_THROW_ON_ERROR);
        if (!is_array($plan) || ($plan['contract']??'')!==self::CONTRACT
            || ($plan['plan_id']??'')!==$id
            || ($plan['authorized_dummy_release']??false)!==true
            || !is_array($plan['report']??null) || !is_array($plan['backup']??null)) {
            throw new RuntimeException('Format atau scope plan tidak sah.');
        }
        $sig=(string)($plan['signature']??'');
        unset($plan['signature']);
        if ($sig==='' || !hash_equals($sig,$this->sign($plan))) {
            throw new RuntimeException('Signed plan invalid/diubah.');
        }
        if (($plan['report']['scope']??'')!=='A_V2_ONLY'
            || ($plan['report']['database']??'')!==DB::connection()->getDatabaseName()
            || ($plan['report']['authorized_dummy_release']??false)!==true) {
            throw new RuntimeException('Plan bukan Scope A/database yang dimaksud.');
        }
        return $plan;
    }

    private function assertBackup(array $backup): void
    {
        $file=(string)($backup['path']??'');
        $expected=(string)($backup['sha256']??'');
        if ($file==='' || !is_file($file) || !is_readable($file)
            || preg_match('/^[a-f0-9]{64}$/D',$expected)!==1) {
            throw new RuntimeException('File backup/SHA256 tidak valid.');
        }
        $actual=hash_file('sha256',$file);
        if ($actual===false || !hash_equals($expected,$actual)) {
            throw new RuntimeException('Backup berubah atau SHA256 tidak cocok.');
        }
    }

    private function sign(array $payload): string
    {
        $key=(string)config('app.key');
        if (strlen($key)<24) throw new RuntimeException('APP_KEY tidak siap untuk signed plan.');
        return hash_hmac('sha256',json_encode($payload,JSON_THROW_ON_ERROR),$key);
    }

    private function planDir(): string
    {
        return storage_path('app/erp-fix-posting-purchasing/i01-hf01');
    }

    private function printResult(string $status,?array $report,string $message,array $extra=[]): void
    {
        $out=[
            'contract'=>self::CONTRACT,'mode'=>'V2_DUMMY_ONLY','scope'=>'A_V2_ONLY',
            'status'=>$status,'message'=>$message,
            'database'=>$report['database']??null,'environment'=>$report['environment']??null,
            'request_count'=>$report['root_count']??null,'transaction_rows'=>$report['total_rows']??null,
            'root_breakdown'=>$report['root_breakdown']??[],
            'rows_by_table'=>$report['tables']??[],
            'overridden_blockers'=>$report['overridden_blockers']??[],
            'blockers'=>$report['blockers']??[],'warnings'=>$report['warnings']??[],
            'legacy_deleted'=>0,'master_deleted'=>0,
        ] + $extra;
        if ((bool)$this->option('json')) {
            $this->line(json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            return;
        }
        $this->info(self::CONTRACT.' / '.$status);
        $this->line($message);
        $this->line('V2 requests: '.($out['request_count']??'-').' | Rows: '.($out['transaction_rows']??'-'));
        foreach (array_slice($out['blockers'],0,12) as $issue) $this->error('[BLOCK] '.$issue);
        foreach (array_slice($out['warnings'],0,10) as $issue) $this->warn('[WARN] '.$issue);
        foreach ($extra as $key=>$value) $this->line($key.': '.(is_scalar($value)?(string)$value:json_encode($value)));
    }
}
