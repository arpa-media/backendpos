<?php

namespace App\Console\Commands;

use App\Services\Finance\FinanceF03Hf06StagingPtWriter;
use Illuminate\Console\Command;
use LogicException;
use Throwable;

/** Explicit DBA-only test DB CLI; not an HTTP entrypoint or live GL writer. */
final class FinanceF03Hf06StagingWriterCommand extends Command
{
    protected $signature = 'finance:f03-hf06-stage
        {--company=BKJB : BKJB or MDMF}
        {--action=post : period-open | period-lock | post | reverse}
        {--expected-db= : REQUIRED exact DB name; local pos_jaya requires explicit opt-in}
        {--allow-local-pos-jaya : Allow only APP_ENV=local, MySQL loopback, exact pos_jaya database}
        {--period= : YYYY-MM for period-open or period-lock}
        {--posting= : GP ULID for post or reverse}
        {--journal-date= : YYYY-MM-DD for reversal journal date}
        {--approval= : Test database change approval/reference, required for --apply}
        {--actor= : Existing user ULID, required for --apply}
        {--expected-lines= : Exact planned line count, required to apply post/reverse}
        {--plan-sha256= : SHA from prior read-only preview}
        {--ack= : Exact action-specific apply acknowledgement}
        {--apply : Explicitly write to validated local or staging DB ONLY}
        {--json : JSON only}';

    protected $description = 'Preview-first SHA/ACK test database PT journal/period control; local pos_jaya is opt-in only.';

    public function handle(FinanceF03Hf06StagingPtWriter $writer): int
    {
        try {
            $company = strtoupper(trim((string) $this->option('company')));
            $action = strtolower(trim((string) $this->option('action')));
            $opts = [
                'expected_db' => trim((string) $this->option('expected-db')),
                'allow_local_pos_jaya' => (bool) $this->option('allow-local-pos-jaya'),
                'period' => trim((string) $this->option('period')),
                'posting' => trim((string) $this->option('posting')),
                'journal_date' => trim((string) $this->option('journal-date')),
                'approval' => trim((string) $this->option('approval')),
            ];
            $plan = $writer->plan($company, $action, $opts);
            if ($this->option('apply')) {
                if ($plan['blockers'] !== []) {
                    throw new LogicException('TEST_DB_PLAN_BLOCKED: '.implode(',', $plan['blockers']));
                }
                if (in_array($action, ['post','reverse'], true)) {
                    $count = filter_var($this->option('expected-lines'), FILTER_VALIDATE_INT);
                    if ($count === false || $count !== (int) ($plan['evidence']['line_count'] ?? 0)) {
                        throw new LogicException('Expected line count wajib sama dengan plan terbaru.');
                    }
                }
                $result = $writer->apply($company, $action, $opts,
                    strtolower(trim((string) $this->option('plan-sha256'))),
                    trim((string) $this->option('ack')),
                    strtoupper(trim((string) $this->option('actor'))));
            } else {
                $result = $plan;
            }
            $result['production_gl_posted'] = false;
            $result['production_single_writer_armed'] = false;
            $result['test_database_only'] = true;
            $exit = in_array($result['status'] ?? '', ['STAGING_PLAN_BLOCKED', 'LOCAL_PLAN_BLOCKED'], true)
                ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $error) {
            $isLocal = (bool) $this->option('allow-local-pos-jaya');
            $result = [
                'contract' => 'ERP-FIX-FINANCE-F03-HF06-HF01',
                'mode' => ($isLocal ? 'LOCAL' : 'STAGING').($this->option('apply')
                    ? '_APPLY_SAFE_STOP' : '_READ_ONLY_SAFE_STOP'),
                'status' => 'SAFE_STOP_TEST_DATABASE_WRITER',
                'findings' => [substr($error->getMessage(), 0, 260)],
                'database_writes' => 0,
                'production_gl_posted' => false,
                'production_single_writer_armed' => false,
            ];
            $exit = self::FAILURE;
        }
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $exit;
    }
}
