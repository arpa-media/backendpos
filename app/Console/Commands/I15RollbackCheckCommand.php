<?php

declare(strict_types=1);
namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Installed code cannot be rolled back once it protects real posted/reversed GL history. */
final class I15RollbackCheckCommand extends Command
{
    protected $signature = 'hpp:v10-i15-rollback-check';
    protected $description = 'Fail closed if ERP V10 I15 GL history exists; run before code rollback.';
    public function handle(): int
    {
        try {
            if (!Schema::hasTable('cogs_v10_i15_hpp_postings')) {
                $this->info('I15 rollback safe: database table not yet migrated.');
                return self::SUCCESS;
            }
            $count=DB::table('cogs_v10_i15_hpp_postings')->count();
            if ($count>0) {
                $this->error('I15 rollback BLOCKED: '.$count.' HPP posted/reversed records exist. Preserve GL bridge and legacy duplicate-posting guard.');
                return self::FAILURE;
            }
            // Orphan F04 source keys must also prevent disabling the protective hunk.
            $orphans=Schema::hasTable('finance_general_postings') ?
                DB::table('finance_general_postings')->where('source_code','HPP_V10')->count():0;
            if ($orphans>0) {
                $this->error('I15 rollback BLOCKED: '.$orphans.' HPP_V10 General Posting rows still exist.');
                return self::FAILURE;
            }
            $this->info('I15 rollback safe: zero HPP posting and General Posting rows.');
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('I15 rollback audit unavailable: '.$e->getMessage());
            return self::FAILURE;
        }
    }
}
