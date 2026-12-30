<?php

namespace App\Console\Commands;

use App\Services\HumanResource\FixPos3I03RegionCatalog;
use Illuminate\Console\Command;
use Throwable;

final class ErpFixPos3I03RegionCatalogCommand extends Command
{
    protected $signature='erp:fix-pos-3:i03-catalog
        {--apply : Explicit canonical catalog correction}
        {--confirm= : SHA256 fingerprint from preview}';
    protected $description='Preview or repair only Data Wilayah catalog; preserve Matrix flags and existing menu ID';

    public function handle(FixPos3I03RegionCatalog $catalog):int
    {
        $apply=(bool)$this->option('apply');
        $mode=$apply?'APPLY':'PREVIEW';
        try{
            if($apply){
                $confirm=(string)$this->option('confirm');
                if(!preg_match('/^[a-f0-9]{64}$/D',$confirm))return $this->result($mode,['status'=>'SAFE_STOP_CONFIRMATION_REQUIRED','database_writes'=>0]);
                return $this->result($mode,$catalog->apply($confirm));
            }
            $plan=$catalog->plan();
            return $this->result($mode,['status'=>$plan['status'],'database_writes'=>0,'plan'=>$plan,
                'fingerprint'=>str_starts_with($plan['status'],'SAFE_STOP')?null:FixPos3I03RegionCatalog::fingerprint($plan)]);
        }catch(Throwable $e){
            // A commit may have succeeded before permission cache invalidation
            // threw. Do not assert rollback or encourage blind reapply.
            return $this->result($mode,['status'=>'SAFE_STOP_ERROR','error_type'=>get_class($e),
                'database_writes'=>$apply?null:0,'note'=>'Re-run read-only audit before retry; no automatic retry after unknown state.']);
        }
    }
    private function result(string $mode,array $body):int
    {
        $this->line(json_encode(['contract'=>'ERP-FIX-POS-3-V1-I03-DATA-WILAYAH-NAV','mode'=>$mode]+$body,
            JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE));
        return str_starts_with($body['status'],'SAFE_STOP')?self::FAILURE:self::SUCCESS;
    }
}
