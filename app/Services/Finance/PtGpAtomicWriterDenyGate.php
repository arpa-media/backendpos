<?php

namespace App\Services\Finance;

use LogicException;

/** P05 contains no runnable writer. Explicitly rejects any attempt to activate. */
final class PtGpAtomicWriterDenyGate
{
    public function assertPostingAllowed(): never
    {
        throw new LogicException('One-writer PT cutover is not authorized by U04-P05.');
    }
}
