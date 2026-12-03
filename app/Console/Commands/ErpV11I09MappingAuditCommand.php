<?php

namespace App\Console\Commands;

use App\Services\ErpV11\I05OutletPaymentScope;
use App\Services\ErpV11\I09CompanyCoaMappingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ErpV11I09MappingAuditCommand extends Command
{
    protected $signature = 'erp-v11:i09-mapping-audit {--company=ALL : BKJB, MDMF, APB, ALL} {--strict : Exit nonzero if mandatory payment receivables missing}';
    protected $description = 'Read-only gap and cross-PT validation for I09 CoA/payment mappings.';

    public function handle(): int
    {
        foreach (['finance_v11_coa_mappings','finance_v11_company_coas','finance_outlet_company_mappings','finance_v11_outlet_aliases','payment_methods','outlet_payment_method'] as $table) {
            if (! Schema::hasTable($table)) { $this->error("Missing table: {$table}"); return self::FAILURE; }
        }
        $selected = strtoupper((string) $this->option('company'));
        if (! in_array($selected, ['BKJB','MDMF','APB','ALL'], true)) { $this->error('Invalid company.'); return self::FAILURE; }
        $companies = $selected === 'ALL' ? ['BKJB','MDMF','APB'] : [$selected];
        $gaps = 0;
        foreach ($companies as $company) {
            $coaCount = DB::table('finance_v11_company_coas')->where('company_code', $company)->where('is_postable', true)->where('is_active', true)->count();
            $mapped = DB::table('finance_v11_coa_mappings')->where('company_code', $company)->where('is_active', true)->count();
            $outlets = DB::table('finance_outlet_company_mappings as m')->join('outlets as o', 'o.id', '=', 'm.outlet_id')
                ->where('m.company_code', $company)->where('m.is_active', true)->where('o.is_active', true)
                ->distinct()->get(['m.outlet_id', 'o.code', 'o.name']);
            $this->info("{$company}: postable CoA {$coaCount}, active mappings {$mapped}, outlets {$outlets->count()}");
            if (! $coaCount) { ++$gaps; $this->warn('  CoA belum diimport I08, mapping belum siap.'); }

            // One bounded pivot read for all authorized PT outlets; no payment_methods.outlet_id.
            $available = I05OutletPaymentScope::forOutlets($outlets->pluck('outlet_id')->all())
                ->distinct()->get(['opm.outlet_id', 'pm.id', 'pm.name', 'pm.type']);
            $byOutlet = $available->groupBy('outlet_id');
            $activePairs = [];
            foreach ($available as $p) {
                $activePairs[(string) $p->outlet_id.'|'.(string) $p->id] = true;
            }
            $activeMappings = DB::table('finance_v11_coa_mappings')
                ->where('company_code', $company)->where('is_active', true)
                ->whereIn('mapping_type', I09CompanyCoaMappingService::PAYMENT_ROLES)
                ->get(['outlet_id', 'payment_method_id', 'mapping_type']);
            $mappingKeys = [];
            foreach ($activeMappings as $m) {
                $pair = (string) ($m->outlet_id ?? '').'|'.(string) ($m->payment_method_id ?? '');
                $mappingKeys[$pair.'|'.(string) $m->mapping_type] = true;
                if (! isset($activePairs[$pair])) {
                    ++$gaps;
                    $this->error("  INVALID PAYMENT RELATION {$company} / {$pair} ({$m->mapping_type}): outlet/payment association inactive, absent, or cross-PT");
                }
            }
            foreach ($outlets as $o) {
                foreach ($byOutlet->get($o->outlet_id, collect()) as $p) {
                    $pair = (string) $o->outlet_id.'|'.(string) $p->id;
                    if (! isset($mappingKeys[$pair.'|PAYMENT_RECEIVABLE'])) {
                        ++$gaps; $this->warn("  MISSING RECEIVABLE {$o->code} / {$p->name} ({$p->type})");
                    }
                    if (strtoupper((string) $p->type) !== 'CASH') {
                        if (! isset($mappingKeys[$pair.'|PAYMENT_BANK'])) {
                            ++$gaps; $this->warn("  MISSING BANK {$o->code} / {$p->name} ({$p->type})");
                        }
                    }
                }
            }
            $crossPt = DB::table('finance_v11_coa_mappings as m')
                ->join('finance_v11_company_coas as c', 'c.id', '=', 'm.coa_id')
                ->where('m.company_code', $company)->where('c.company_code', '!=', $company)->count();
            if ($crossPt) { $gaps += $crossPt; $this->error("  CROSS-PT COA: {$crossPt} mapping(s) invalid!"); }
            $mismatchedOutlet = DB::table('finance_v11_coa_mappings as m')
                ->where('m.company_code', $company)->where('m.is_active', true)->whereNotNull('m.outlet_id')
                ->whereNotExists(function ($q) use ($company): void {
                    $q->selectRaw('1')->from('finance_outlet_company_mappings as f')
                        ->join('outlets as o', 'o.id', '=', 'f.outlet_id')
                        ->whereColumn('f.outlet_id', 'm.outlet_id')->where('f.company_code', $company)
                        ->where('f.is_active', true)->where('o.is_active', true);
                })->count();
            if ($mismatchedOutlet) { $gaps += $mismatchedOutlet; $this->error("  OUTLET COMPANY MISMATCH: {$mismatchedOutlet} mapping(s)!"); }
        }
        $this->info("Read-only audit: {$gaps} gap/violation(s). No postings or mappings changed.");
        return $this->option('strict') && $gaps ? self::FAILURE : self::SUCCESS;
    }
}
