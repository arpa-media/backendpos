<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class ErpV11I09OutletAliasCommand extends Command
{
    protected $signature = 'erp-v11:i09-outlet-aliases
        {--company=ALL : BKJB, MDMF, or ALL}
        {--apply : Write matching, approved outlet aliases}
        {--verify : Verify live aliases against approved source}
        {--resolution= : Optional JSON file: company -> OUTxx -> actual outlet ULID}
        {--ack-production : Confirm explicitly when APP_ENV=production}';
    protected $description = 'Preview/apply/verify company-specific OUTxx aliases without changing legacy PT mapping.';

    private const SOURCE = [
        'BKJB' => ['OUT01'=>'CFT','OUT02'=>'KJN','OUT03'=>'SWJ','OUT04'=>'MDC','OUT05'=>'BGN','OUT06'=>'FEB','OUT07'=>'DPN','OUT08'=>'IJN','OUT09'=>'KPD','OUT10'=>'MOG','OUT11'=>'SMR','OUT12'=>'SHT','OUT13'=>'SKN'],
        'MDMF' => ['OUT01'=>'TNS','OUT02'=>'KTA','OUT03'=>'FIA','OUT04'=>'BJ','OUT05'=>'BD','OUT06'=>'MCP','OUT07'=>'MTS','OUT08'=>'BGE','OUT09'=>'BJB'],
    ];

    public function handle(): int
    {
        foreach (['outlets', 'finance_outlet_company_mappings', 'finance_v11_outlet_aliases'] as $table) {
            if (! Schema::hasTable($table)) { $this->error("Missing {$table}; run I08/I09 migrations first."); return self::FAILURE; }
        }
        $company = strtoupper((string) $this->option('company'));
        if (! in_array($company, ['ALL','BKJB','MDMF'], true)) { $this->error('Company must be BKJB, MDMF or ALL. APB has no approved OUTxx list.'); return self::FAILURE; }
        $resolution = [];
        if ($path = $this->option('resolution')) {
            if (! is_file((string) $path)) { $this->error('Resolution file not found.'); return self::FAILURE; }
            $resolution = json_decode((string) file_get_contents((string) $path), true);
            if (! is_array($resolution)) { $this->error('Resolution JSON must be an object.'); return self::FAILURE; }
        }
        $companies = $company === 'ALL' ? ['BKJB','MDMF'] : [$company];
        $plans = [];
        $blockers = [];
        $outlets = DB::table('outlets')->where('is_active', true)->get(['id','code','name'])->groupBy(fn ($o) => strtoupper((string) $o->code));
        $mapped = DB::table('finance_outlet_company_mappings')->where('is_active', true)->get(['outlet_id', 'company_code'])->keyBy('outlet_id');
        $allAliases = DB::table('finance_v11_outlet_aliases')->get();
        $aliasRows = $allAliases->keyBy(fn ($a) => $a->company_code.'|'.$a->company_outlet_code);
        $outletAliases = $allAliases->keyBy('outlet_id');
        foreach ($companies as $c) {
            foreach (self::SOURCE[$c] as $outCode => $short) {
                $id = $resolution[$c][$outCode] ?? null;
                $found = $id
                    ? DB::table('outlets')->where('id', $id)->where('is_active', true)->first(['id','code','name'])
                    : (($outlets[$short] ?? collect())->count() === 1 ? ($outlets[$short] ?? collect())->first() : null);
                if (! $found) { $blockers[] = "{$c} {$outCode} ({$short}): outlet absent or ambiguous; provide approved resolution."; continue; }
                $id = (string) $found->id;
                if (! isset($mapped[$id]) || strtoupper((string) $mapped[$id]->company_code) !== $c) {
                    $blockers[] = "{$c} {$outCode}: Finance outlet→PT for {$found->code} is not {$c}."; continue;
                }
                $existing = $aliasRows[$c.'|'.$outCode] ?? null;
                $other = $outletAliases[$id] ?? null;
                if ($other && ($other->company_code !== $c || $other->company_outlet_code !== $outCode)) {
                    $blockers[] = "{$c} {$outCode}: outlet already assigned to {$other->company_code}/{$other->company_outlet_code}."; continue;
                }
                if ($existing && (string) $existing->outlet_id !== $id) {
                    $blockers[] = "{$c} {$outCode}: existing alias points to different outlet; manual review required."; continue;
                }
                $plans[] = ['company' => $c, 'alias' => $outCode, 'short' => $short, 'outlet_id' => $id,
                    'action' => $existing ? 'UNCHANGED' : 'CREATE'];
            }
        }
        foreach ($plans as $plan) $this->line(implode(' | ', $plan));
        foreach ($blockers as $b) $this->warn('BLOCKED: '.$b);
        $this->info('Resolved '.count($plans).' aliases; blockers '.count($blockers).'.');
        if ($blockers) return self::FAILURE;
        if ($this->option('verify')) {
            $missing = count(array_filter($plans, fn ($p) => $p['action'] !== 'UNCHANGED'));
            $this->info($missing ? "VERIFY FAILED: {$missing} aliases missing." : 'VERIFY PASS.');
            return $missing ? self::FAILURE : self::SUCCESS;
        }
        if (! $this->option('apply')) { $this->info('DRY-RUN only. Use --apply after review and database backup.'); return self::SUCCESS; }
        if (app()->environment('production') && ! $this->option('ack-production')) {
            $this->error('Production requires --ack-production and a verified database backup.'); return self::FAILURE;
        }
        DB::transaction(function () use ($plans): void {
            foreach ($plans as $plan) {
                if ($plan['action'] === 'UNCHANGED') continue;
                DB::table('finance_v11_outlet_aliases')->insert([
                    'id' => (string) Str::ulid(), 'company_code' => $plan['company'], 'company_outlet_code' => $plan['alias'],
                    'outlet_id' => $plan['outlet_id'], 'outlet_short_code' => $plan['short'],
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }, 3);
        $this->info('Aliases applied. No finance_outlet_company_mappings row changed.');
        return self::SUCCESS;
    }
}
