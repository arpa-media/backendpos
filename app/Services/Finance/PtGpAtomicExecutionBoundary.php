<?php

namespace App\Services\Finance;

use LogicException;

/**
 * A single-writer cutover MUST NOT be reachable from an HTTP route, Artisan
 * posting command or current FinanceGeneralPostingService until finance/DBA
 * signoff, period/reversal/callback compatibility and ledger migration exist.
 */
final class PtGpAtomicExecutionBoundary
{
    public function execute(string $companyCode, string $generalPostingId, ?string $actorId): never
    {
        // Hard stop before any DB read/write or callback. No environment toggle.
        throw new LogicException('PT single-writer execution remains disabled pending Finance/DBA signoff and GP/GL cutover.');
    }
}
