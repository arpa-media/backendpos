<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ErpFixPostingPurchasing\I04Hf04c02ReviewerBankCoaService;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/** Explicit master association. Never stages GP and never posts GL. */
final class ErpFixPurchasingI04UatHf04c02BankCommand extends Command
{
    protected $signature = 'erp:fix-purchasing-i04-uat-hf04c02-bank
        {--company= : BKJB or MDMF}
        {--treasury= : Reviewer-selected physical Treasury ULID}
        {--coa= : Exact bank COA V11 code of the same PT}
        {--apply : Create the one-time explicit bank association}
        {--plan-id= : SHA-256 from immediate preview}
        {--actor-nisj= : Finance actor permitted to update Treasury bank}
        {--ack-bank-identity : Confirm physical bank and V11 ledger account identity}
        {--ack-production : Explicitly acknowledge production master write}
        {--confirm= : Exact preview confirm phrase}
        {--json : JSON output}';

    protected $description = 'HF04C02: reviewer-selected Treasury bank to V11 bank COA, no GL/GP write.';

    public function handle(I04Hf04c02ReviewerBankCoaService $service): int
    {
        try {
            $company = strtoupper(trim((string) $this->option('company')));
            $treasury = trim((string) $this->option('treasury'));
            $coa = trim((string) $this->option('coa'));
            if (!in_array($company, ['BKJB', 'MDMF'], true)
                || !preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D', $treasury)
                || !preg_match('/^[A-Za-z0-9_.-]{2,32}$/D', $coa)) {
                throw new InvalidArgumentException('Gunakan --company=BKJB|MDMF --treasury=ULID26 --coa=KODE_V11.');
            }
            if (!$this->option('apply')) {
                $result = $service->preview($company, $treasury, $coa);
            } else {
                $plan = (string) $this->option('plan-id');
                if (!preg_match('/^[a-f0-9]{64}$/D', $plan)
                    || !$this->option('ack-bank-identity') || !$this->option('ack-production')) {
                    throw new InvalidArgumentException('Apply memerlukan plan-id valid, ack-bank-identity dan ack-production.');
                }
                $result = $service->assign($company, $treasury, $coa, $plan,
                    trim((string) $this->option('actor-nisj')), (string) $this->option('confirm'));
            }
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            return empty($result['blockers']) ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $exception) {
            $this->line(json_encode(['contract' => 'ERP-FIX-POSTING-PURCHASING-I04-UAT-HF04C02',
                'mode' => $this->option('apply') ? 'APPLY' : 'READ_ONLY', 'status' => 'SAFE_STOP',
                'message' => $exception->getMessage(), 'database_writes' => 0,
                'gp_drafts_created' => 0, 'gl_posted' => false],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            return self::FAILURE;
        }
    }
}
