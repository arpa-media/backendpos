<?php

namespace App\Console\Commands;

use App\Support\ErpV11\I24CutoverPolicy as Policy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class ErpV11I24CutoverCommand extends Command
{
    protected $signature = 'erp-v11:i24-cutover
        {--status : Read-only state and audit summary}
        {--preflight : Read-only schema and I23 readiness}
        {--activate= : Module to enable after signoff}
        {--disable= : Module to lock immediately}
        {--kill-all : Lock all V11 HTTP write modules}
        {--audit= : I23 strict JSON audit file}
        {--signoff= : Approved UAT JSON file}
        {--backup= : Full backup path, verified by SHA256}
        {--backup-sha256= : Expected backup SHA256}
        {--operator= : Authorized operator identifier}
        {--reason= : Auditable business reason}
        {--ack= : Exact activation/disable acknowledgement}
        {--json : JSON output for status}';

    protected $description = 'ERP V11 I24: fail-closed cutover control; status/preflight read-only; audited enable/disable.';

    public function handle(): int
    {
        $actions = (int)$this->option('status')+(int)$this->option('preflight')
            +(int)((string)$this->option('activate')!=='')
            +(int)((string)$this->option('disable')!=='')
            +(int)$this->option('kill-all');
        if ($actions !== 1) return $this->errorOut('Choose exactly one: --status, --preflight, --activate=, --disable=, --kill-all.');
        try {
            if (!Schema::hasTable('finance_v11_i24_cutover_modules')
                || !Schema::hasTable('finance_v11_i24_cutover_events')) {
                return $this->errorOut('I24 schema missing: run php artisan migrate after backup.');
            }
            if ($this->option('preflight')) return $this->preflight();
            if ($this->option('status')) return $this->status();
            $operator = trim((string)$this->option('operator'));
            $reason = trim((string)$this->option('reason'));
            if (mb_strlen($operator)<3 || mb_strlen($operator)>100 || mb_strlen($reason)<15 || mb_strlen($reason)>2000) {
                return $this->errorOut('--operator=3..100 characters and --reason=15..2000 characters are required.');
            }
            if ($this->option('kill-all')) {
                if ($this->option('ack')!=='LOCK-ALL-ERP-V11') return $this->errorOut('Use --ack=LOCK-ALL-ERP-V11.');
                return $this->setModules(Policy::MODULES,false,$operator,$reason,null,'EMERGENCY_LOCK');
            }
            $module = strtolower(trim((string)($this->option('activate') ?: $this->option('disable'))));
            if (!in_array($module,Policy::MODULES,true)) return $this->errorOut('Unknown module. Valid: '.implode(', ',Policy::MODULES));
            if ((string)$this->option('disable')!=='') {
                if ($this->option('ack')!=='LOCK-ERP-V11') return $this->errorOut('Use --ack=LOCK-ERP-V11.');
                return $this->setModules([$module],false,$operator,$reason,null,'LOCK');
            }
            if ($this->option('ack')!=='ACTIVATE-ERP-V11-'.$module) return $this->errorOut('Use --ack=ACTIVATE-ERP-V11-'.$module);
            $check = $this->activationEvidence($module);
            if (is_string($check)) return $this->errorOut($check);
            return $this->setModules([$module],true,$operator,$reason,$check['sha'],'ACTIVATE');
        } catch (Throwable $e) {
            // No private file paths/SQL bindings in output.
            report($e);
            return $this->errorOut('Cutover operation failed ('.get_class($e).'). See Laravel logs; no partial state change is intended.');
        }
    }

    private function preflight(): int
    {
        $checks = [
            'I23 command' => class_exists(\App\Console\Commands\ErpV11I23LedgerIntegrityCommand::class),
            'I10 bridge' => class_exists(\App\Services\ErpV11\I10GeneralPostingBridgeService::class),
            'I24 middleware' => class_exists(\App\Http\Middleware\ErpV11I24CutoverGate::class),
            'I24 rows' => DB::table('finance_v11_i24_cutover_modules')->count() === count(Policy::MODULES),
        ];
        foreach ($checks as $name=>$pass) $this->line(($pass?'PASS ':'FAIL ').$name);
        if (in_array(false,$checks,true)) return self::FAILURE;
        // Preflight does not mutate state or imply UAT has passed.
        $rc = Artisan::call('erp-v11:i23-ledger-audit',[
            '--company'=>'ALL','--preflight'=>true,'--strict'=>true,'--json'=>true,
        ]);
        $report = json_decode(trim(Artisan::output()),true);
        $okay = $rc===0 && is_array($report) && ($report['status']??'')==='CHECKS_PASS';
        $this->line($okay ? 'PASS I23 preflight: no checks flagged'
            : 'FAIL I23 preflight: resolve blockers and rerun I23');
        $this->warn('Preflight is NOT go-live authorization. Strict recent audit + signed UAT + verified backup required per module.');
        return $okay?self::SUCCESS:self::FAILURE;
    }

    private function status(): int
    {
        $rows = DB::table('finance_v11_i24_cutover_modules')->orderBy('module_key')->get();
        $events = DB::table('finance_v11_i24_cutover_events')->count();
        if ($this->option('json')) {
            $this->line(json_encode(['cutover'=>'ERP-V11-I24','modules'=>$rows,'event_count'=>$events],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            foreach ($rows as $r) $this->line(str_pad($r->module_key,20).' '.($r->enabled?'ENABLED':'LOCKED')
                .' updated='.((string)$r->updated_at));
            $this->line("Audit events: {$events}. Locks only guard recognized V11 HTTP mutations.");
        }
        return count($rows)===count(Policy::MODULES)?self::SUCCESS:self::FAILURE;
    }

    /** @return array{sha:string}|string SHA256 evidence or validation failure */
    private function activationEvidence(string $module): array|string
    {
        $signoffPath = (string)$this->option('signoff');
        $auditPath = (string)$this->option('audit');
        $backupPath = (string)$this->option('backup');
        $expected = strtolower(trim((string)$this->option('backup-sha256')));
        foreach ([$signoffPath,$auditPath,$backupPath] as $path) {
            if ($path==='' || !is_file($path) || !is_readable($path)) return 'Missing/unreadable signoff, audit or full backup file.';
        }
        if (!preg_match('/^[a-f0-9]{64}$/',$expected)) return 'Invalid backup SHA256.';
        if ((filesize($backupPath)?:0) < 1024) return 'Backup file unexpectedly small; full database backup required.';
        if (!hash_equals($expected,(string)hash_file('sha256',$backupPath))) return 'Backup SHA256 mismatch.';
        if ((time()-(filemtime($auditPath)?:0)) > 72*3600) return 'I23 audit file older than 72 hours.';
        $audit = json_decode((string)file_get_contents($auditPath),true);
        if (!is_array($audit) || ($audit['version']??null)!=='ERP-V11-I23'
            || ($audit['status']??null)!=='CHECKS_PASS' || ($audit['mode']??null)!=='READ_ONLY'
            || count($audit['checks']??[])<4) return 'I23 strict JSON audit must be CHECKS_PASS with checks.';
        $companies = $audit['scope']['companies']??[];
        sort($companies);
        if ($companies!==['APB','BKJB','MDMF']) return 'I23 audit must cover BKJB, MDMF and APB.';
        $to = $audit['scope']['business_date_to']??'';
        $toTime = is_string($to) ? strtotime($to.' 23:59:59') : false;
        $now = strtotime(now('Asia/Makassar')->toDateString().' 23:59:59');
        if (!$toTime || $toTime>$now || $toTime<$now-14*86400) return 'I23 audit business date must end within last 14 business dates.';
        foreach ($audit['checks'] as $check) {
            if (!is_array($check) || ($check['status']??'')!=='PASS') return 'I23 audit contains unresolved checks.';
        }
        $signoff = json_decode((string)file_get_contents($signoffPath),true);
        if (!is_array($signoff) || ($signoff['version']??null)!=='ERP-V11-I24'
            || ($signoff['uat_passed']??false)!==true
            || ($signoff['backup_restore_tested']??false)!==true
            || !in_array($module,$signoff['approved_modules']??[],true)) return 'UAT/signoff does not approve selected module.';
        $approvedAt = strtotime((string)($signoff['approved_at']??''));
        if (!$approvedAt || $approvedAt>time()+300 || $approvedAt<time()-7*86400) return 'Signoff must be dated within seven days.';
        foreach (['finance','technical','dba','security'] as $role) {
            $item = $signoff['approvals'][$role]??null;
            if (!is_array($item) || ($item['approved']??false)!==true || mb_strlen(trim((string)($item['name']??'')))<3) {
                return 'Missing explicit '.$role.' signoff.';
            }
        }
        if (!DB::table('finance_v11_i24_cutover_modules')->where('module_key','general_posting')
            ->where('enabled',true)->exists() && $module!=='general_posting') {
            return 'Enable general_posting first.';
        }
        if ($module==='settlement' && !DB::table('finance_v11_i24_cutover_modules')->where('module_key','sales_recon')
            ->where('enabled',true)->exists()) return 'Enable sales_recon before settlement.';
        return ['sha'=>hash('sha256',hash_file('sha256',$signoffPath).hash_file('sha256',$auditPath).$expected)];
    }

    /** @param list<string> $modules */
    private function setModules(array $modules,bool $enable,string $operator,string $reason,?string $evidence,string $action): int
    {
        DB::transaction(function()use($modules,$enable,$operator,$reason,$evidence,$action):void{
            $rows=DB::table('finance_v11_i24_cutover_modules')
                ->whereIn('module_key',$modules)->lockForUpdate()->get();
            if ($rows->count()!==count($modules)) throw new \RuntimeException('Cutover control row missing.');
            foreach ($rows as $row) {
                DB::table('finance_v11_i24_cutover_modules')->where('module_key',$row->module_key)
                    ->update(['enabled'=>$enable,'changed_by'=>$operator,
                        'evidence_sha256'=>$evidence,'reason'=>$reason,'updated_at'=>now()]);
                DB::table('finance_v11_i24_cutover_events')->insert([
                    'module_key'=>$row->module_key,'action'=>$action,'actor'=>$operator,
                    'evidence_sha256'=>$evidence,'reason'=>$reason,'created_at'=>now(),
                ]);
            }
        },3);
        $this->line(($enable?'ENABLED ':'LOCKED ').implode(', ',$modules).' — no journals edited or reversed.');
        return self::SUCCESS;
    }

    private function errorOut(string $message): int
    {
        $this->error($message);
        return self::FAILURE;
    }
}
