<?php

namespace App\Services\Finance;

use LogicException;

/**
 * Intentional deny-by-default boundary. The next approved writer cutover must
 * replace this implementation and atomically switch GP/GL and reversal links.
 */
final class PtJournalPostingSafetyGate
{
    public function assertAllowedToWrite(): never
    {
        throw new LogicException(
            'Jurnal perusahaan masih dalam persiapan. Posting baru menunggu rekonsiliasi dan persetujuan Finance/DBA.'
        );
    }
}
