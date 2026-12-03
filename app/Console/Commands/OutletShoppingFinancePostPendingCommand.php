<?php

namespace App\Console\Commands;

use App\Services\OutletShopping\OutletShoppingFinancePostingService;
use Illuminate\Console\Command;

/** F12-D: retained signature for safe-stop compatibility; not scheduled. */
final class OutletShoppingFinancePostPendingCommand extends Command
{
    protected $signature = 'fnb-os:finance-post-pending {--limit=40 : Max economic events per run (1..200)}';
    protected $description = 'Legacy Outlet Shopping Finance POST locked; no journal or outbox writes';

    public function handle(OutletShoppingFinancePostingService $service): int
    {
        // F12-D: an operator running the old command manually must not bypass
        // the disabled scheduler or produce a legacy posted journal.
        $this->warn('F12-D SAFE STOP: Outlet Shopping legacy Finance auto-post terkunci. Periksa Finance GP DRAFT V11. Tidak ada write.');
        return self::SUCCESS;
    }
}
