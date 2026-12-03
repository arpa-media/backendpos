<?php

declare(strict_types=1);
/** ERP V7 I10 safe patch: preflight all hunks/checksums, backup and rollback on error. */
$root=dirname(__DIR__, 2);
$check=in_array('--check',$argv,true);
$apply=in_array('--apply',$argv,true);
try {
 if (PHP_SAPI!=='cli' || $check===$apply) throw new RuntimeException('Gunakan --check atau --apply.');
 $folder='ERP_V7_I10';$patch='ERP-V7-I10-STAKEHOLDER-OBSERVER-ISOLATION';
 $manifest=json_decode((string)file_get_contents($root.'/'.$folder.'/MANIFEST.json'),true,512,JSON_THROW_ON_ERROR);
 $changes=json_decode((string)file_get_contents($root.'/'.$folder.'/replacements.json'),true,512,JSON_THROW_ON_ERROR);
 if (($manifest['patch_id']??'')!==$patch || ($changes['patch_id']??'')!==$patch) throw new RuntimeException('ID patch tidak cocok.');
 $targets=["frontend - Backoffice/src/router/index.js", "frontend - Backoffice/src/pages/LoginAdminPage.vue", "frontend - Backoffice/src/layouts/AppLayout.vue", "backend/app/Support/Auth/UserAuthContextResolver.php", "backend/app/Http/Controllers/Api/V1/AuthController.php", "backend/bootstrap/app.php"];
 $inventory=["backend/app/Support/Auth/ErpV7I10ReportOnlyPolicy.php", "backend/app/Http/Middleware/ErpV7I10ReportOnlyGate.php", "backend/tools/erp_v7_i10_policy_smoke.php", "frontend - Backoffice/src/lib/erpV7I10ReportOnly.mjs", "frontend - Backoffice/src/lib/erpV7I10ReportOnly.test.mjs", "frontend - Backoffice/src/pages/V7I10ReportOnlyHomePage.vue", "ERP_V7_I10/replacements.json", "APPLY_ERP_V7_I10_SAFE.ps1", "ERP_V7_I10/README_APPLY.md", "backend/tools/erp_v7_i10_apply.php"];
 if (array_keys((array)($manifest['sha256']??[]))!==$inventory) throw new RuntimeException('Inventory SHA tidak cocok.');
 foreach ($inventory as $relative) {
   $p=$root.'/'.$relative;
   if (!is_file($p) || is_link($p) || !hash_equals((string)$manifest['sha256'][$relative],(string)hash_file('sha256',$p))) throw new RuntimeException('Checksum mismatch/missing: '.$relative);
 }
 $actualTargets=array_map(static fn($r)=>(string)($r['path']??''),(array)($changes['target_files']??[]));
 if ($actualTargets!==$targets) throw new RuntimeException('Daftar target diubah.');
 // I10 is based on I01-I09; do not override earlier iteration changes.
 foreach ([
  'backend/app/Domain/PurchasingV2/FundRequestV2V7I01ApprovalPolicy.php',
  'backend/app/Services/PurchasingV2/FundRequestV2V7I05ChamberApprovalGate.php',
  'frontend - Backoffice/src/modules/purchasing-v2/v7I08ApprovalCards.mjs',
  'backend/app/Http/Middleware/ErpV7I09RetiredHierarchyEndpoint.php',
 ] as $dep) if (!is_file($root.'/'.$dep)) throw new RuntimeException('Dependency I01-I09 missing: '.$dep);
 $out=[];$pending=0;$already=0;
 foreach ($changes['target_files'] as $entry) {
  $relative=(string)($entry['path']??'');
  if (!in_array($relative,$targets,true) || str_contains($relative,'..')) throw new RuntimeException('Target ilegal: '.$relative);
  $path=$root.'/'.$relative;
  if (!is_file($path) || is_link($path)) throw new RuntimeException('Target missing/symlink: '.$relative);
  $before=file_get_contents($path);if(!is_string($before)) throw new RuntimeException('Read error '.$relative);
  $after=$before;
  foreach ($entry['replacements'] as $hunk) {
   $old=$hunk['old']??null;$new=$hunk['new']??null;
   if (!is_string($old)||!is_string($new)||$old===''||$old===$new) throw new RuntimeException('Invalid hunk '.$relative);
   $a=substr_count($after,$old);$b=substr_count($after,$new);
   if ($a===1 && $b===0) { $after=str_replace($old,$new,$after);$pending++; }
   elseif ($b===1 && ($a===0||($a===1&&str_contains($new,$old)))) { $already++; }
   else throw new RuntimeException('CONFLICT '.$relative.' old='.$a.' new='.$b.'; no writes.');
  }
  if($before!==$after) $out[$relative]=['before'=>$before,'after'=>$after];
 }
 if($pending>0 && $already>0) throw new RuntimeException('Partial install detected; no writes.');
 echo "I10 PREFLIGHT PASS: pending={$pending}, already={$already}, files=".count($targets)."\n";
 if($check || !$pending) { echo $pending?'Check-only.\n':'Already applied.\n';exit(0); }
 $backupRoot=$root.'/.erp_v7_i10_backups/'.gmdate('Ymd_His').'_'.getmypid();
 $written=[];
 try {
  foreach($out as $relative=>$bytes) {
   $path=$root.'/'.$relative;
   if(!hash_equals(hash('sha256',$bytes['before']),(string)hash_file('sha256',$path))) throw new RuntimeException('Concurrent edit '.$relative);
   $backup=$backupRoot.'/'.$relative;
   if(!is_dir(dirname($backup))&&!mkdir(dirname($backup),0770,true)&&!is_dir(dirname($backup))) throw new RuntimeException('Backup mkdir failed');
   if(file_put_contents($backup,$bytes['before'],LOCK_EX)!==strlen($bytes['before'])) throw new RuntimeException('Backup write failed');
   $written[]=$relative;
   if(file_put_contents($path,$bytes['after'],LOCK_EX)!==strlen($bytes['after'])) throw new RuntimeException('Apply write failed');
   echo 'PATCHED '.$relative."\n";
  }
 }catch(Throwable $e){
  foreach(array_reverse($written) as $relative){$backup=$backupRoot.'/'.$relative;if(is_file($backup))file_put_contents($root.'/'.$relative,(string)file_get_contents($backup),LOCK_EX);}
  throw new RuntimeException('Apply failed, rollback attempted: '.$e->getMessage(),0,$e);
 }
 echo "I10 APPLY PASS. Backup: {$backupRoot}\n";
}catch(Throwable $e){fwrite(STDERR,'ERP V7 I10 ERROR: '.$e->getMessage()."\n");exit(1);}
