<?php

namespace App\Console\Commands;

use App\Services\ErpV11\I08CompanyCoaService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** I06 read-only readiness check; never writes to the database. */
final class ErpAfV1I06CompanyCoaPreflightCommand extends Command
{
    protected $signature = 'erp-af:i06-coa-preflight
        {--company=ALL : ALL|BKJB|MDMF|APB}
        {--resolutions= : Approved duplicate-code resolution JSON}
        {--apb-name-source= : hierarchy|mirror (explicit accounting decision)}
        {--verify-db : Compare imported CoA against approved workbook plan}
        {--out= : Optional unique report path in an existing directory}';

    protected $description = 'ERP-AF I06 read-only CoA preflight: duplicate codes, APB naming and live V11 import readiness';

    public function handle(I08CompanyCoaService $service): int
    {
        try {
            $source = $service->source();
            $company = strtoupper(trim((string) $this->option('company')));
            $names = $company === 'ALL' ? I08CompanyCoaService::COMPANIES : [$company];
            if (count(array_diff($names, I08CompanyCoaService::COMPANIES)) > 0) {
                $this->error('Unknown PT: choose ALL, BKJB, MDMF or APB.');
                return self::FAILURE;
            }
            $rawPolicy = trim((string) ($this->option('apb-name-source') ?? ''));
            $policy = $rawPolicy !== '' ? strtolower($rawPolicy) : null;
            if ($policy !== null && ! in_array($policy, ['hierarchy', 'mirror'], true)) {
                $this->error('APB name policy must be hierarchy or mirror.');
                return self::FAILURE;
            }
            $path = trim((string) $this->option('resolutions'));
            $resolved = $service->resolutions($path === '' ? null : $path, $source['workbook_sha256']);
            $report = [
                'iteration' => 'ERP-AF-V1-I06',
                'mode' => 'READ_ONLY',
                'workbook_sha256' => $source['workbook_sha256'],
                'resolution_sha256' => $resolved['sha256'],
                'apb_name_source' => $policy,
                'companies' => [],
            ];
            $ready = true;
            $this->line('WORKBOOK SHA256 '.$source['workbook_sha256']);
            foreach ($names as $name) {
                $plan = $service->build($source, $name, (array) ($resolved['companies'][$name] ?? []), $policy);
                $row = [
                    'accounts' => count($plan['rows']),
                    'duplicate_groups' => $plan['duplicate_count'],
                    'apb_name_differences' => $plan['mirror_conflict_count'],
                    'blockers' => $plan['errors'],
                    'warnings' => $plan['warnings'],
                    'database' => 'NOT_CHECKED',
                ];
                if ($plan['errors'] !== []) $ready = false;
                if ($this->option('verify-db')) {
                    if (! Schema::hasTable('finance_v11_company_coas')) {
                        $row['database'] = 'MIGRATION_REQUIRED';
                        $ready = false;
                    } elseif ($plan['errors'] !== []) {
                        $row['database'] = 'VALIDATION_BLOCKED';
                        $ready = false;
                    } else {
                        $verified = $service->verify([$plan], $source);
                        $data = $verified[$name] ?? ['status' => 'FAIL', 'count' => 0, 'differences' => []];
                        $row['database'] = $data;
                        if (($data['status'] ?? 'FAIL') !== 'PASS') $ready = false;
                    }
                    if (Schema::hasTable('finance_v11_coa_mappings') && Schema::hasTable('finance_v11_company_coas')) {
                        $row['mapping_count'] = DB::table('finance_v11_coa_mappings')->where('company_code', $name)->count();
                        $row['mismatched_mapping_company_count'] = DB::table('finance_v11_coa_mappings as m')
                            ->join('finance_v11_company_coas as a', 'a.id', '=', 'm.coa_id')
                            ->where('m.company_code', $name)->where('a.company_code', '!=', $name)->count();
                        if ($row['mismatched_mapping_company_count'] > 0) $ready = false;
                    }
                }
                $report['companies'][$name] = $row;
                $this->line("{$name}: accounts={$row['accounts']} duplicate_groups={$row['duplicate_groups']} blockers=".count($row['blockers']).' db='.($row['database']['status'] ?? $row['database']));
                foreach (array_slice($row['blockers'], 0, 9) as $message) $this->warn('  BLOCKED '.$message);
            }
            $out = trim((string) ($this->option('out') ?? ''));
            if ($out !== '') {
                if (is_file($out) || ! is_dir(dirname($out)) || ! is_writable(dirname($out))) {
                    $this->error('Report path must be a new file in an existing writable directory.');
                    return self::FAILURE;
                }
                $bytes = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                // Exclusive create: never overwrite an earlier audit report.
                $f = @fopen($out, 'x');
                if (! $f) throw new \RuntimeException('Cannot create report: '.$out);
                try { fwrite($f, $bytes); } finally { fclose($f); }
                $this->info('Read-only audit report: '.$out);
            }
            if (! $ready) {
                $this->warn('BLOCKED: review code resolution, APB naming, migration/import state, and mapping scope. No writes performed.');
                return self::FAILURE;
            }
            $this->info('PASS: validated approved CoA plan'.($this->option('verify-db') ? ' and imported master' : '').'. No writes performed.');
            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('I06 PREFLIGHT STOP: '.$error->getMessage());
            return self::FAILURE;
        }
    }
}
