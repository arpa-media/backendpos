<?php

namespace App\Services\Finance;

use LogicException;

/** Intentionally unarmable until a separately reviewed atomic writer replaces it. */
final class PtSingleWriterCutoverLockedGate
{
    public function assertCanSwitchWriter(): never
    {
        throw new LogicException('CoA per PT single-writer production cutover is not authorized by U04-P04.');
    }
}
