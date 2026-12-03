<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2MonitorService;
use App\Support\PurchasingV2\FundRequestV2MonitorPdf;
use App\Support\PurchasingV2\FundRequestV2PrPdf;
use App\Support\PurchasingV2\FundRequestV2PoPdf;
use App\Support\PurchasingV2\FundRequestV2GrPdf;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

final class FundRequestV2I17Controller extends Controller
{
    public function __construct(private readonly FundRequestV2MonitorService $monitor) {}

    public function index(Request $request)
    {
        return $this->safe(fn() => ApiResponse::ok($this->monitor->listing($this->actor($request), $this->filters($request))));
    }

    public function detail(Request $request,string $id)
    {
        return $this->safe(fn() => ApiResponse::ok($this->monitor->detail($this->actor($request), $id)));
    }

    public function report(Request $request,FundRequestV2MonitorPdf $pdf)
    {
        // Identical authorization and filters to listing, never bypass permission checks for PDF.
        return $this->safe(function() use($request,$pdf) {
            $data = $this->monitor->listing($this->actor($request), $this->filters($request));
            return response($pdf->render($data), 200, [
                'Content-Type'=>'application/pdf',
                'Content-Disposition'=>'attachment; filename="purchasing-v2-monitor-page.pdf"',
                'X-Content-Type-Options'=>'nosniff',
                'Cache-Control'=>'private, no-store',
            ]);
        });
    }

    public function document(Request $request,string $id,string $type,
        FundRequestV2PrPdf $pr,FundRequestV2PoPdf $po,FundRequestV2GrPdf $gr)
    {
        return $this->safe(function()use($request,$id,$type,$pr,$po,$gr) {
            $doc=$this->monitor->document($this->actor($request),$id,$type);
            $bytes=match($type){'pr'=>$pr->render($doc),'po'=>$po->render($doc),'gr'=>$gr->render($doc)};
            return response($bytes,200,[
                'Content-Type'=>'application/pdf',
                // ERP_RA_V1_I19A: PR/PO carry business number and PT.
                'Content-Disposition' => in_array($type, ['pr', 'po'], true)
                    ? 'inline; filename="' . \App\Support\PurchasingV2\FundRequestV2PdfName::forType($type, $doc) . '"'
                    : 'attachment; filename="purchasing-v2-gr-' . $id . '.pdf"',
                'X-Content-Type-Options'=>'nosniff',
                'Cache-Control'=>'private, no-store',
            ]);
        });
    }

    private function filters(Request $request):array
    {
        return $request->validate([
            'date_from'=>'nullable|date_format:Y-m-d','date_to'=>'nullable|date_format:Y-m-d',
            'page_size'=>'nullable|integer|between:1,40',
            'mine_only'=>'nullable|boolean',
            'company_code'=>'nullable|in:BKJB,MDMF,APB',
            'source_chamber'=>'nullable|in:OPERASIONAL,HUMAN_RESOURCE,FINANCE,GENERAL_AFFAIR,PURCHASING,BRAND,EXECUTIVE',
            'category_code'=>'nullable|in:PURCHASE,ASSET,SERVICE,TRANSPORT_ACCOMMODATION,RESEARCH_TRAINING',
            'mode'=>'nullable|in:PENGAJUAN,REIMBURSE',
            'status'=>'nullable|string|max:48|regex:/^[A-Z_]+$/',
            'scope_type'=>'nullable|in:COMPANY,OUTLET',
            'outlet_id'=>'nullable|string|max:26|regex:/^[0-9A-HJKMNP-TV-Z]+$/',
            'search'=>'nullable|string|max:64|regex:/^[A-Za-z0-9_\-\/\.]+$/',
            'cursor'=>'nullable|string|max:2048',
        ]);
    }

    private function actor(Request $request):User
    {
        $user=$request->user();
        if (!$user || !$user->is_active) throw new AuthorizationException('Akun tidak aktif.');
        $tokenName=strtolower((string)($user->currentAccessToken()?->name??''));
        if ($tokenName==='pos'||str_starts_with($tokenName,'pos:')) throw new AuthorizationException('Token Android POS tidak diizinkan.');
        return $user;
    }

    private function safe(callable $callback)
    {
        try {return $callback();}
        catch(DomainException $e){return ApiResponse::error($e->getMessage(),'PUR_V2_MONITOR_VALIDATION',422);}
    }
}
