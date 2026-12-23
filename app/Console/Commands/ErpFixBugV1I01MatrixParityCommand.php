<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Security\ErpFixBugV1I01MatrixParity;
use App\Services\Security\ErpFixBugV1I01ParityPlan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use RuntimeException;
use Throwable;

final class ErpFixBugV1I01MatrixParityCommand extends Command
{
    protected $signature = 'erp:fix-bug:i01-matrix-parity
        {--role= : Exact WEB Spatie role name from inventory}
        {--apply : Explicitly normalize the reviewed role}
        {--expect= : SHA256 fingerprint of selected role dry-run or restore backup}
        {--writers-stopped : Confirm HTTP, queue, scheduler and other permission writers are stopped}
        {--restore= : Exact local backup basename from apply (restores legacy conflicts)}';
    protected $description = 'I01 read-only role inventory / reviewed Matrix direct parity maintenance';
    private const CONTRACT = 'ERP-FIX-BUG-V1-I01-MATRIX-PARITY';
    private ?string $backup = null;
    private bool $committed = false;

    public function handle(): int
    {
        try {
            $service = app(ErpFixBugV1I01MatrixParity::class);
            $name = (string)($this->option('role') ?? '');
            $restore = (string)($this->option('restore') ?? '');
            $apply = (bool)$this->option('apply');
            $expect = (string)($this->option('expect') ?? '');
            if ($restore !== '') {
                if ($name !== '' || $apply || !preg_match('/^[a-f0-9]{64}$/D',$expect)) throw new RuntimeException('I01 restore requires --restore and --expect only (plus --writers-stopped).');
                $this->requireMaintenance($service);
                if (!preg_match('/^i01-[a-f0-9]{32}\.json$/D',$restore)) throw new RuntimeException('I01 invalid backup basename.');
                $path = $this->backupDirectory().DIRECTORY_SEPARATOR.$restore;
                if (!is_file($path) || is_link($path)) throw new RuntimeException('I01 backup missing/unsafe.');
                $data = json_decode((string)file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
                if (($data['contract']??null)!==self::CONTRACT || !is_array($data['plan']??null)
                    || !hash_equals($expect,ErpFixBugV1I01ParityPlan::fingerprint($data['plan']))
                    || !hash_equals($expect,(string)($data['fingerprint']??''))) throw new RuntimeException('I01 backup fingerprint mismatch.');
                $this->backup = $path;
                DB::transaction(fn()=> $service->restore($data['plan']));
                $this->committed = true;
                app(PermissionRegistrar::class)->forgetCachedPermissions();
                $this->outputJson(['mode'=>'RESTORE','status'=>'RESTORED_LEGACY_STATE','backup'=>$restore,'database_writes'=>'COMMITTED',
                    'note'=>'Legacy inherited conflict may return. Keep maintenance until access verification.']);
                return self::SUCCESS;
            }
            if (!$apply && ($expect !== '' || $this->option('writers-stopped'))) throw new RuntimeException('I01 --expect/--writers-stopped only for explicit apply or restore.');
            if ($name === '') {
                if ($apply) throw new RuntimeException('I01 apply requires an exact --role.');
                $this->outputJson(['mode'=>'READ_ONLY','status'=>'ROLE_INVENTORY','roles'=>$service->inventory(),'database_writes'=>0]);
                return self::SUCCESS;
            }
            if (!$apply) {
                $plan = DB::transaction(fn()=> $service->plan($name));
                $this->outputJson(['mode'=>'DRY_RUN','status'=>$plan['edges']?'READY_FOR_REVIEW':'NO_OWNED_ROLE_EDGES',
                    'fingerprint'=>ErpFixBugV1I01ParityPlan::fingerprint($plan),'plan'=>$service->summary($plan),'database_writes'=>0,
                    'note'=>'Review every effective_add/remove, including approval and POS. No Matrix, user assignment or role membership changes.']);
                return self::SUCCESS;
            }
            if (!preg_match('/^[a-f0-9]{64}$/D',$expect)) throw new RuntimeException('I01 apply requires --expect from the current selected role dry-run.');
            $this->requireMaintenance($service);
            $result = DB::transaction(function () use ($service,$name,$expect) {
                $plan = $service->plan($name,true);
                $fingerprint = ErpFixBugV1I01ParityPlan::fingerprint($plan);
                if (!hash_equals($expect,$fingerprint)) throw new RuntimeException('I01 live plan changed; rerun dry-run and review before apply.');
                if (!$plan['edges']) return ['mode'=>'APPLY','status'=>'NO_OWNED_ROLE_EDGES','database_writes'=>0];
                $this->writeBackup($plan,$fingerprint);
                $service->apply($plan);
                return ['mode'=>'APPLY','status'=>'APPLIED_PARITY_VERIFIED','fingerprint'=>$fingerprint,'backup'=>basename($this->backup),
                    'backup_path'=>$this->backup,'database_writes'=>'COMMITTED','plan'=>$service->summary($plan)];
            });
            if ($result['status']==='APPLIED_PARITY_VERIFIED') {
                $this->committed = true;
                app(PermissionRegistrar::class)->forgetCachedPermissions();
            }
            $this->outputJson($result);
            return self::SUCCESS;
        } catch (Throwable $e) {
            // Never print a SQL query/bindings, stack trace, credentials or user identifiers.
            $message = $e instanceof RuntimeException && !($e instanceof \Illuminate\Database\QueryException)
                && (str_starts_with($e->getMessage(),'I01') || str_starts_with($e->getMessage(),'I08'))
                ? $e->getMessage() : 'Internal validation/database failure ('.get_class($e).'). Review local server logs securely.';
            $this->outputJson(['mode'=>'ERROR','status'=>$this->committed?'COMMITTED_CACHE_RESET_REQUIRED':'SAFE_STOP',
                'database_writes'=>$this->committed?'COMMITTED':'NO_COMMITTED_PATCH_WRITES','message'=>$message,
                'backup'=>$this->backup===null?null:basename($this->backup)]);
            return self::FAILURE;
        }
    }

    private function requireMaintenance(ErpFixBugV1I01MatrixParity $service): void
    {
        if (!$this->option('writers-stopped')) throw new RuntimeException('I01 stop concurrent writers and explicitly use --writers-stopped.');
        $service->assertWritable();
    }

    private function backupDirectory(): string
    {
        return storage_path('app/private/erp-fix-bug-v1-i01');
    }

    private function writeBackup(array $plan,string $fingerprint): void
    {
        $dir = $this->backupDirectory();
        if ((!is_dir($dir) && !mkdir($dir,0700,true)) || is_link($dir)) throw new RuntimeException('I01 cannot create secure private backup directory.');
        $path = $dir.DIRECTORY_SEPARATOR.'i01-'.bin2hex(random_bytes(16)).'.json';
        $json = json_encode(['contract'=>self::CONTRACT,'fingerprint'=>$fingerprint,'plan'=>$plan],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
        $handle = fopen($path,'xb');
        if (!$handle) throw new RuntimeException('I01 backup creation failed; no writes.');
        try {
            if (DIRECTORY_SEPARATOR !== '\\' && !chmod($path,0600)) throw new RuntimeException('I01 backup permissions failed.');
            if (fwrite($handle,$json)!==strlen($json) || !fflush($handle) || (function_exists('fsync') && !fsync($handle))) throw new RuntimeException('I01 backup persistence failed.');
        } finally { fclose($handle); }
        if (file_get_contents($path)!==$json) throw new RuntimeException('I01 backup verification failed.');
        $this->backup = $path;
    }

    private function outputJson(array $data): void
    {
        $this->line(json_encode(['contract'=>self::CONTRACT]+$data,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
    }
}
