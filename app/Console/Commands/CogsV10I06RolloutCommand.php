<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Outlet;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class CogsV10I06RolloutCommand extends Command
{
    protected $signature = 'cogs:v10-i06-rollout
        {outlet : ULID outlet}
        {action=status : status|enable|disable}
        {--effective-from= : Future outlet-local business date YYYY-MM-DD for enable}
        {--reason= : Mandatory audit reason for state changes}
        {--accept-modifier-exceptions : Acknowledge legacy APK has no structured modifier ID}
        {--confirm : Required for state changes}';
    protected $description = 'Safely stage or deactivate ERP V10 I06 sale consumption for one outlet; absent mode defaults to legacy.';

    public function handle(): int
    {
        foreach (['cogs_v10_i06_outlet_rollouts', 'cogs_v10_i06_rollout_audits', 'cogs_v10_ingredient_mappings'] as $table) {
            if (! Schema::hasTable($table)) { $this->error('I06 migration missing: '.$table); return self::FAILURE; }
        }
        $outletId = (string) $this->argument('outlet');
        $outlet = Outlet::query()->find($outletId);
        if (! $outlet) { $this->error('Outlet not found.'); return self::FAILURE; }
        $action = (string) $this->argument('action');
        if (! in_array($action, ['status', 'enable', 'disable'], true)) {
            $this->error('Action must be status, enable or disable.'); return self::FAILURE;
        }
        $table = 'cogs_v10_i06_outlet_rollouts';
        $current = DB::table($table)->where('outlet_id', $outletId)->first();
        if ($action === 'status') {
            $this->line(json_encode(['outlet_id' => $outletId,
                'mode' => $current && $current->is_enabled ? 'v10' : 'legacy',
                'effective_from' => $current->effective_from ?? null], JSON_PRETTY_PRINT));
            return self::SUCCESS;
        }
        $reason = trim((string) $this->option('reason'));
        if (! $this->option('confirm') || strlen($reason) < 12) {
            $this->error('Changes require --confirm and --reason with at least 12 characters.'); return self::FAILURE;
        }
        $effective = null;
        if ($action === 'enable') {
            $effective = (string) $this->option('effective-from');
            try { $parsed = $effective !== '' ? CarbonImmutable::createFromFormat('!Y-m-d', $effective) : null; }
            catch (\Throwable) { $parsed = null; }
            if (! $parsed || $parsed->format('Y-m-d') !== $effective) {
                $this->error('Use --effective-from=YYYY-MM-DD.'); return self::FAILURE;
            }
            $timezone = \App\Support\TransactionDate::normalizeTimezone((string) ($outlet->timezone ?? ''), \App\Support\TransactionDate::appTimezone());
            $tomorrow = CarbonImmutable::now($timezone)->addDay()->toDateString();
            if ($effective < $tomorrow) {
                $this->error('Activation must start at least tomorrow (outlet timezone) to avoid mixed same-day recipe accounting.');
                return self::FAILURE;
            }
            $baseExists = DB::table('cogs_v10_ingredient_mappings')
                ->where('outlet_id', $outletId)->whereNull('modifier_id')
                ->where('effective_from', '<=', $effective)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $effective))->exists();
            if (! $baseExists) {
                $this->error('No effective base Ingredient mapping exists for this outlet on activation date.');
                return self::FAILURE;
            }
            $modifierRows = DB::table('cogs_v10_ingredient_mappings')
                ->where('outlet_id', $outletId)->whereNotNull('modifier_id')
                ->where('effective_from', '<=', $effective)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $effective))->count();
            if ($modifierRows && ! $this->option('accept-modifier-exceptions')) {
                $this->error('Modifier mappings exist: legacy APK lacks IDs. Use --accept-modifier-exceptions only after accepting COGS exceptions.');
                return self::FAILURE;
            }
        }
        if ($current && (bool) $current->is_enabled === ($action === 'enable')
            && ($action === 'disable' || (string) $current->effective_from === $effective)) {
            $this->info('NO-OP: outlet rollout already matches request.'); return self::SUCCESS;
        }
        DB::transaction(function () use ($table, $outletId, $action, $effective, $reason): void {
            $locked = DB::table('outlets')->where('id', $outletId)->lockForUpdate()->first();
            if (! $locked) throw new \RuntimeException('Outlet disappeared during rollout.');
            $before = DB::table($table)->where('outlet_id', $outletId)->first();
            $new = [
                'is_enabled' => $action === 'enable',
                'effective_from' => $action === 'enable' ? $effective : ($before->effective_from ?? null),
                'reason' => $reason, 'updated_at' => now(),
            ];
            DB::table($table)->updateOrInsert(['outlet_id' => $outletId], array_merge($new, [
                'created_at' => $before->created_at ?? now(),
            ]));
            DB::table('cogs_v10_i06_rollout_audits')->insert([
                'id' => (string) Str::ulid(), 'outlet_id' => $outletId,
                'previous_state' => $before ? json_encode($before, JSON_THROW_ON_ERROR) : null,
                'new_state' => json_encode($new, JSON_THROW_ON_ERROR),
                'reason' => $reason, 'created_at' => now(),
            ]);
        }, 3);
        $this->info('ERP V10 I06 '.$action.' saved for outlet '.$outletId.' (new worker/CLI process sees current mode).');
        return self::SUCCESS;
    }
}
