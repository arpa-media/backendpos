<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Rehomes only the two pre-existing invoice Access Matrix rows.
 * Does not grant roles, create permissions, change document IDs or touch ledgers.
 */
final class ErpV11I06InvoiceNavigationCommand extends Command
{
    protected $signature = 'erp-v11:i06-invoice-navigation {--apply : Commit navigation ownership and display labels} {--verify : Assert I06 state without writes}';
    protected $description = 'ERP V11 I06: safe AP/AR navigation rehome to Purchasing (dry-run by default)';

    private const MENUS = [
        'purchasing-account-payables' => ['/purchasing/account-payables', 'Incoming Invoice'],
        'purchasing-account-receivables' => ['/purchasing/account-receivables', 'Outgoing Invoice'],
    ];

    public function handle(): int
    {
        if ($this->option('apply') && $this->option('verify')) {
            $this->error('Select either --apply or --verify, not both.');
            return self::FAILURE;
        }
        foreach (['access_portals', 'access_menus', 'access_role_menu_permissions'] as $table) {
            if (!Schema::hasTable($table)) {
                $this->error("Missing table {$table}. No writes executed.");
                return self::FAILURE;
            }
        }
        try {
            $run = function (): void {
                $finance = DB::table('access_portals')->where('code', 'finance')->first();
                $purchasing = DB::table('access_portals')->where('code', 'purchasing')->first();
                if (!$finance || !$purchasing || !(bool) $finance->is_active || !(bool) $purchasing->is_active) {
                    throw new RuntimeException('Both Finance and Purchasing Access Matrix portals must exist and be active.');
                }
                $planned = [];
                foreach (self::MENUS as $code => [$path, $label]) {
                    $query = DB::table('access_menus')->where('code', $code);
                    if ($query->count() !== 1) throw new RuntimeException("Missing or duplicate menu {$code}.");
                    $menu = $this->option('apply') ? $query->lockForUpdate()->first() : $query->first();
                    if ((string) $menu->path !== $path || !(bool) $menu->is_active) {
                        throw new RuntimeException("Unexpected path/inactive menu {$code}; stop for manual review.");
                    }
                    if (!in_array((string) $menu->portal_id, [(string) $finance->id, (string) $purchasing->id], true)) {
                        throw new RuntimeException("Menu {$code} belongs to a different portal; refusing override.");
                    }
                    $collision = DB::table('access_menus')
                        ->where('portal_id', $purchasing->id)
                        ->where('path', $path)
                        ->where('id', '!=', $menu->id)
                        ->exists();
                    if ($collision) throw new RuntimeException("Path collision on Purchasing: {$path}.");
                    if ($this->option('verify') && ((string) $menu->portal_id !== (string) $purchasing->id || (string) $menu->name !== $label)) {
                        throw new RuntimeException("VERIFY_FAIL: {$code} is not yet Purchasing / {$label}.");
                    }
                    $this->line(sprintf('%s: %s → Purchasing, label "%s", permission=%s',
                        $code, (string) $menu->portal_id === (string) $finance->id ? 'Finance' : 'Purchasing',
                        $label, (string) ($menu->permission_view ?? 'none')));
                    $planned[] = [$menu->id, $label, (string) $menu->portal_id !== (string) $purchasing->id || (string) $menu->name !== $label];
                }
                if ($this->option('apply')) {
                    foreach ($planned as [$id, $label, $changed]) {
                        if (!$changed) continue;
                        DB::table('access_menus')->where('id', $id)->update([
                            'portal_id' => $purchasing->id,
                            'name' => $label,
                            'updated_at' => now(),
                        ]);
                    }
                }
            };
            // Apply is all-or-nothing. Dry-run and verify execute zero writes.
            $this->option('apply') ? DB::transaction($run, 3) : $run();
            $this->info($this->option('apply') ? 'APPLY PASS — no role, permission or invoice records modified.'
                : ($this->option('verify') ? 'VERIFY PASS — ownership and labels correct.'
                    : 'DRY-RUN PASS — no writes. Run with --apply after DB backup.'));
            $this->warn('Reminder: users need the existing Purchasing portal/menu grants in Access Matrix. No access is auto-granted.');
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('I06 FAILED CLOSED: '.$e->getMessage());
            return self::FAILURE;
        }
    }
}
