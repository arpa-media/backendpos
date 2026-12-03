<?php

declare(strict_types=1);
namespace App\Console\Commands;

use App\Services\Cogs\V10\I15HppPostingService;
use App\Services\Cogs\V10\I15PeriodService;
use Illuminate\Console\Command;

/** CLI-only: accounting periods must never be auto-opened by an HTTP request. */
final class I15HppPeriodControlCommand extends Command
{
    protected $signature = 'hpp:v10-i15-period {company : BKJB, MDMF, or APB} {month : YYYY-MM} {action : status|open|lock} {--reason= : Mandatory for changes} {--actor= : Operator identifier for immutable audit}';
    protected $description = 'Control ERP V10 HPP posting monthly gate (default locked, audited).';
    public function handle(I15PeriodService $period,I15HppPostingService $posting): int
    {
        try {
            $posting->assertReady();
            $company=strtoupper(trim((string)$this->argument('company')));
            $month=trim((string)$this->argument('month'));
            if (!in_array($company,['BKJB','MDMF','APB'],true)) throw new \DomainException('Unsupported company');
            if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$month)) throw new \DomainException('Invalid YYYY-MM');
            $action=strtolower((string)$this->argument('action'));
            if ($action==='status') $result=$period->status($company,$month.'-01');
            elseif (in_array($action,['open','lock'],true)) {
                if (trim((string)$this->option('actor'))==='') throw new \DomainException('Provide --actor for audit');
                $result=$period->change($company,$month,$action,(string)$this->option('reason'),(string)$this->option('actor'));
            } else throw new \DomainException('Invalid action');
            $this->line(json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('I15 PERIOD: '.$e->getMessage());
            return self::FAILURE;
        }
    }
}
