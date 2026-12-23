<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Security\{ErpFixBugV1I01Hf01Plan as Plan, ErpFixBugV1I01Hf01SharedRole as Service};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use RuntimeException;
use Throwable;

final class ErpFixBugV1I01Hf01SharedRoleCommand extends Command
{
    protected $signature = 'erp:fix-bug:i01-hf01-shared-role
        {--role= : Exact WEB Spatie role name (cashier includes approved CASHIER/OUTLET policy)}
        {--apply : Apply only the reviewed fingerprint}
        {--expect= : Fingerprint from read-only plan or backup}
        {--writers-stopped : Assert all other permission writers and POS traffic are stopped}
        {--restore= : Exact private backup basename; refuses changed scoped state}';
    protected $description = 'HF01 shared-role legacy permission materialization and reviewed CASHIER/OUTLET POS policy';
    private const CONTRACT='ERP-FIX-BUG-V1-I01-HF01-SHARED-ROLE-MATRIX-PARITY';
    private ?string $backup=null;
    private bool $committed=false;

    public function handle(): int
    {
        try {
            $service=app(Service::class);
            $role=(string)($this->option('role')??'');
            $apply=(bool)$this->option('apply');
            $restore=(string)($this->option('restore')??'');
            $expect=(string)($this->option('expect')??'');
            if ($restore!=='') {
                if ($apply || $role!=='' || !preg_match('/^hf01-[a-f0-9]{32}\.json$/D',$restore)
                    || !preg_match('/^[a-f0-9]{64}$/D',$expect)) throw new RuntimeException('HF01 restore requires valid --restore, --expect and --writers-stopped only.');
                $this->requireHf01Maintenance($service);
                $path=$this->hf01BackupDirectory().DIRECTORY_SEPARATOR.$restore;
                if (!is_file($path) || is_link($path)) throw new RuntimeException('HF01 backup missing or unsafe.');
                $saved=json_decode((string)file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
                if (($saved['contract']??null)!==self::CONTRACT || !is_array($saved['before']??null) || !is_array($saved['post']??null)
                    || !hash_equals($expect,(string)($saved['fingerprint']??'')) || !hash_equals($expect,Plan::fingerprint($saved['before']))
                    || !hash_equals((string)($saved['post_fingerprint']??''),Plan::fingerprint($saved['post']))) {
                    throw new RuntimeException('HF01 invalid backup fingerprint or incomplete backup.');
                }
                $this->backup=$path;
                DB::transaction(fn()=>$service->restore($saved['before'],$saved['post']));
                $this->committed=true;
                app(PermissionRegistrar::class)->forgetCachedPermissions();
                return $this->emitHf01Json(['mode'=>'RESTORE','status'=>'RESTORED_LEGACY_STATE','database_writes'=>'COMMITTED','backup'=>$restore,
                    'note'=>'I08 inherited conflict can return. Verify access while still in maintenance.']);
            }
            if ($role==='') throw new RuntimeException('HF01 provide --role=cashier or another exact mapped WEB role name.');
            if (!$apply) {
                if ($expect!=='' || $this->option('writers-stopped')) throw new RuntimeException('HF01 --expect/--writers-stopped are for apply or restore only.');
                $plan=DB::transaction(fn()=>$service->plan($role));
                return $this->emitHf01Json(['mode'=>'DRY_RUN','status'=>$service->hasChanges($plan)?'READY_FOR_REVIEW':'ALREADY_MATERIALIZED',
                    'fingerprint'=>Plan::fingerprint($plan),'plan'=>$service->summary($plan),'database_writes'=>0,'runtime_http_verified'=>false]);
            }
            if (!preg_match('/^[a-f0-9]{64}$/D',$expect)) throw new RuntimeException('HF01 apply requires the current reviewed fingerprint.');
            $this->requireHf01Maintenance($service);
            $result=DB::transaction(function()use($service,$role,$expect) {
                $before=$service->plan($role,true);
                if (!hash_equals($expect,Plan::fingerprint($before))) throw new RuntimeException('HF01 plan changed; run dry-run and review again.');
                if (!$service->hasChanges($before)) return ['mode'=>'APPLY','status'=>'ALREADY_MATERIALIZED','database_writes'=>0,'plan'=>$service->summary($before)];
                // Persist verified preimage before the first database write.
                $this->backup=$this->writeHf01Backup(['contract'=>self::CONTRACT,'fingerprint'=>$expect,'before'=>$before]);
                $post=$service->apply($before);
                // Store verified postimage separately; only the complete file supports restore.
                $complete=$this->writeHf01Backup(['contract'=>self::CONTRACT,'fingerprint'=>$expect,'before'=>$before,'post'=>$post,
                    'post_fingerprint'=>Plan::fingerprint($post)]);
                $preimage=basename($this->backup);
                $this->backup=$complete;
                return ['mode'=>'APPLY','status'=>'APPLIED_SHARED_ROLE_MATERIALIZED_UAT_PENDING','database_writes'=>'COMMITTED',
                    'fingerprint'=>$expect,'backup'=>basename($complete),'preimage_backup'=>$preimage,'plan'=>$service->summary($before),
                    'post'=>$service->summary($post),'runtime_http_verified'=>false];
            });
            if ($result['status']==='APPLIED_SHARED_ROLE_MATERIALIZED_UAT_PENDING') {
                $this->committed=true;
                app(PermissionRegistrar::class)->forgetCachedPermissions();
            }
            return $this->emitHf01Json($result);
        } catch (Throwable $e) {
            // Never emit SQL bindings, full stack or raw user ids.
            $message=$e instanceof RuntimeException && !($e instanceof \Illuminate\Database\QueryException)
                && str_starts_with($e->getMessage(),'HF01') ? $e->getMessage()
                : 'Internal validation/database failure ('.get_class($e).'); review private server logs.';
            $this->emitHf01Json(['mode'=>'ERROR','status'=>$this->committed?'COMMITTED_CACHE_RESET_REQUIRED':'SAFE_STOP',
                'database_writes'=>$this->committed?'COMMITTED':'NO_COMMITTED_PATCH_WRITES','message'=>$message,
                'backup'=>$this->backup===null?null:basename($this->backup)]);
            return self::FAILURE;
        }
    }

    private function requireHf01Maintenance(Service $service): void
    {
        if (!$this->option('writers-stopped')) throw new RuntimeException('HF01 stop all other writers, then use --writers-stopped explicitly.');
        $service->assertWritable();
    }

    private function hf01BackupDirectory(): string
    {
        return storage_path('app/private/erp-fix-bug-v1-i01-hf01');
    }

    private function writeHf01Backup(array $data): string
    {
        $dir=$this->hf01BackupDirectory();
        if ((!is_dir($dir) && !mkdir($dir,0700,true)) || is_link($dir)) throw new RuntimeException('HF01 private backup directory invalid.');
        $path=$dir.DIRECTORY_SEPARATOR.'hf01-'.bin2hex(random_bytes(16)).'.json';
        $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
        $fp=fopen($path,'xb');
        if (!$fp) throw new RuntimeException('HF01 cannot create backup.');
        try {
            if (DIRECTORY_SEPARATOR!=='\\' && !chmod($path,0600)) throw new RuntimeException('HF01 private backup permissions failed.');
            if (fwrite($fp,$json)!==strlen($json) || !fflush($fp) || (function_exists('fsync')&&!fsync($fp))) throw new RuntimeException('HF01 backup persistence failed.');
        } finally { fclose($fp); }
        if (file_get_contents($path)!==$json) throw new RuntimeException('HF01 backup verification failed.');
        return $path;
    }

    private function emitHf01Json(array $data): int
    {
        $this->line(json_encode(['contract'=>self::CONTRACT]+$data,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
        return self::SUCCESS;
    }
}
