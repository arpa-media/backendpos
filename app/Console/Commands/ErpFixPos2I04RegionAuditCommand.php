<?php

namespace App\Console\Commands;

use App\Services\HumanResource\HrRegionSchema;
use App\Services\HumanResource\HrRegionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ErpFixPos2I04RegionAuditCommand extends Command
{
    protected $signature='erp:fix-pos-2:i04-audit {--json : JSON output}';
    protected $description='Read-only preflight/verify canonical region and access catalog';
    public function handle(HrRegionSchema $schema):int
    {
        try{
            $result=$schema->inspect();
            if(($result['status']??'')==='SCHEMA_CATALOG_READY_UAT_PENDING'){
                $result['counts']=[
                    'regions'=>DB::table(HrRegionService::TABLE)->count(),
                    'regions_active'=>DB::table(HrRegionService::TABLE)->where('is_active',true)->count(),
                    'outlets_assigned'=>DB::table('outlets')->whereNotNull('region_id')->count(),
                    'outlets_unassigned'=>DB::table('outlets')->whereNull('region_id')->count(),
                ];
            }
            $this->line(json_encode(['contract'=>'ERP-FIX-POS-2-V1-I04-HR-REGIONS','mode'=>'READ_ONLY','database_writes'=>0]+$result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE));
            return str_starts_with($result['status'],'SAFE_STOP')?self::FAILURE:self::SUCCESS;
        }catch(Throwable $e){
            $this->line(json_encode(['contract'=>'ERP-FIX-POS-2-V1-I04-HR-REGIONS','mode'=>'READ_ONLY','status'=>'SAFE_STOP_AUDIT_ERROR','error_type'=>get_class($e),'database_writes'=>0],JSON_PRETTY_PRINT));
            return self::FAILURE;
        }
    }
}
