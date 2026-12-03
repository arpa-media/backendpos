<?php
require_once __DIR__.'/../../app/Services/PurchasingV2/FundRequestV2V4I01Hf01Scope.php';
use App\Services\PurchasingV2\FundRequestV2V4I01Hf01Scope as S;
foreach ([['HR','HUMAN_RESOURCE'],['Operasional','OPERASIONAL'],['General Affair','GENERAL_AFFAIR'],['Finance','FINANCE'],['FNB Purchasing & Procurement','PURCHASING'],['Brand','BRAND'],['Warehouse','WAREHOUSE']] as [$level,$chamber]) {
 if (!S::matches('EXECUTIVE',$level,$chamber)) throw new Exception("Expected $level/$chamber");
 foreach (['OPERASIONAL','HUMAN_RESOURCE','GENERAL_AFFAIR','FINANCE','PURCHASING','BRAND','WAREHOUSE'] as $other)
  if ($other !== $chamber && S::matches('EXECUTIVE',$level,$other)) throw new Exception("Leaked $level to $other");
}
if (S::matches('ADMIN','DEFAULT','FINANCE')) throw new Exception('admin cannot impersonate EXECUTIVE level');
echo "PASS HF01 department isolation\n";
