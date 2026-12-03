<?php

declare(strict_types=1);

require __DIR__.'/../app/Support/Spv/ErpV7I11KpiAccessPolicy.php';

use App\Support\Spv\ErpV7I11KpiAccessPolicy as P;

$assertions=0;
$check=static function (bool $test, string $label) use (&$assertions): void {
    if (!$test) throw new RuntimeException('FAIL: '.$label);
    $assertions++;
};
foreach ([false,true] as $view) foreach ([false,true] as $create) foreach ([false,true] as $edit) foreach ([false,true] as $delete) {
    foreach ([false,true] as $lock) foreach ([false,true] as $reopen) foreach ([false,true] as $violation) {
        $caps=P::capabilities(['can_view'=>$view,'can_create'=>$create,'can_edit'=>$edit,'can_delete'=>$delete],$lock,$reopen,$violation);
        $check($caps['view']===$view,'view');
        $check($caps['create']===($view&&$create),'create');
        $check($caps['edit']===($view&&$edit),'edit');
        $check($caps['export']===$view,'export');
        $check($caps['lock']===($view&&$edit&&$lock),'lock requires Matrix+Spatie');
        $check($caps['reopen']===($view&&$delete&&$reopen),'reopen requires Matrix+Spatie');
        $check($caps['violation']===($view&&$create&&$violation),'violation requires Matrix+Spatie');
        $check($caps['import']===false && $caps['master_manage']===false,'never allow import/master');
        $check(P::canSave($caps,false)===($view&&$create),'new review needs create');
        $check(P::canSave($caps,true)===($view&&$edit),'existing review needs edit');
    }
}
foreach(['', 'outlet-1', 'outlet-2', 'outlet-3', 'other'] as $id){
    $check(P::validSelectedOutlet($id,['outlet-1','outlet-2'])===in_array($id,['outlet-1','outlet-2'],true),'scope allowlist');
}
$root=dirname(__DIR__);
$routes=(string)file_get_contents($root.'/routes/erp_v7_i11_spv_kpi.php');
$controller=(string)file_get_contents($root.'/app/Http/Controllers/Api/V1/Spv/SpvV7I11KpiSquadController.php');
$check(str_contains($routes,"'spv/v7-i11/kpi-squad'"),'route prefix');
foreach(['context','daily','period','save','lock','reopen','violation','exportDaily','exportPeriod'] as $action){
    $check(str_contains($routes,"'{$action}'"),'route '.$action);
}
foreach(['viewContext($request, \'kpi-squad\')','reviewInSelectedOutlet','ErpV7I11KpiAccessPolicy','outlet_id',"'import' => false"] as $contract){
    if ($contract === "'import' => false") $check(str_contains((string)file_get_contents($root.'/app/Support/Spv/ErpV7I11KpiAccessPolicy.php'),$contract),'no import');
    else $check(str_contains($controller,$contract),'controller contract '.$contract);
}
$check(!str_contains($routes,"Route::post('/human-resource/kpi-squad"),'no legacy route');
echo "ERP V7 I11 PHP policy: {$assertions} assertions PASS\n";
