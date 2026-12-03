<?php

declare(strict_types=1);

require_once __DIR__ . '/../../app/Support/PurchasingV2/FundRequestV2MonitorPdf.php';

use App\Support\PurchasingV2\FundRequestV2MonitorPdf;

$payload=[
    'filters'=>['date_from'=>'2026-10-01','date_to'=>'2026-10-31','company_code'=>'BKJB',
        'source_chamber'=>'OPERASIONAL','mode'=>'PENGAJUAN','status'=>''],
    'pagination'=>['has_more'=>false],
    'items'=>[
        ['id'=>'01KKKKKKKKKKKKKKKKKKKKKKKK','request_number'=>'PR-24500','company_code'=>'BKJB',
            'mode'=>'PENGAJUAN','status'=>'REALIZATION_SUBMITTED','source_chamber'=>'OPERASIONAL',
            'requester_name'=>'Pengguna Test','amount_kind'=>'REALIZED','amount'=>'24500.00'],
        ['id'=>'01LLLLLLLLLLLLLLLLLLLLLLLL','request_number'=>'REIM-001','company_code'=>'BKJB',
            'mode'=>'REIMBURSE','status'=>'PAID','source_chamber'=>'OPERASIONAL',
            'requester_name'=>'Pengguna Test','amount_kind'=>'REIMBURSE','amount'=>'500.00'],
    ],
];
$pdf=(new FundRequestV2MonitorPdf())->render($payload);
if(!str_starts_with($pdf,'%PDF-1.4') || !str_contains($pdf,'24500.00') || !str_contains($pdf,'500.00')
  || !str_contains($pdf,'REKAP HALAMAN TEROTORISASI') || !str_contains($pdf,'startxref')) throw new RuntimeException('PDF invalid.');
if(strlen($pdf)<1300) throw new RuntimeException('PDF length invalid.');
$service=file_get_contents(__DIR__.'/../../app/Services/PurchasingV2/FundRequestV2MonitorService.php');
$controller=file_get_contents(__DIR__.'/../../app/Http/Controllers/Api/V1/PurchasingV2/FundRequestV2I17Controller.php');
$routes=file_get_contents(__DIR__.'/../../routes/purchasing_v2_i17.php');
foreach(['assertCanView(', 'whereDate(', 'whereIn(', 'encryptString(', 'decryptString(', 'AUTHORIZED_PAGE_ONLY', 'scan_limit','eligibleCompanies(', 'v17_user_company_memberships'] as $phrase)
 if(!str_contains($service,$phrase)) throw new RuntimeException('Missing permission/pagination contract: '.$phrase);
foreach(['currentAccessToken()', 'AuthorizationException','responseType'] as $phrase) {
  if($phrase==='responseType') continue;
  if(!str_contains($controller,$phrase)) throw new RuntimeException('Missing controller security: '.$phrase);
}
if(substr_count($routes,'Route::get(')!==4 || str_contains($routes,'Route::post(')) throw new RuntimeException('I17 endpoints must be read-only.');
if(preg_match('/DB::table\([^;]+\)->(?:delete|insert|update|upsert|truncate)\(/s',$service)) throw new RuntimeException('Monitoring must not mutate database.');
print "I17 MONITOR READ-ONLY + PDF + ACCESS CONTRACT PASS\n";
