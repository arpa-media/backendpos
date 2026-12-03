<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2FinanceApproverService;
use App\Support\PurchasingV2\FundRequestV2PoPdf;
use App\Support\PurchasingV2\FundRequestV2PrPdf;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class FundRequestV2I08Controller extends Controller
{
    public function __construct(
        private readonly FundRequestV2FinanceApproverService $service,
    ) {}

    public function queue(Request $request)
    {
        $f=$request->validate(['company_code'=>'nullable|string|max:32','chamber_code'=>'nullable|string|max:40']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->queue($this->actor($request),
            $f['company_code']??null,$f['chamber_code']??null)));
    }
    public function show(Request $request,string $requestId)
    {
        return $this->safe(fn()=>ApiResponse::ok($this->service->show($this->actor($request),$requestId)));
    }
    public function decide(Request $request,string $requestId)
    {
        $d=$request->validate([
            'decision'=>'required|in:APPROVE,REJECT',
            'expected_version'=>'required|integer|min:0',
            'idempotency_key'=>'required|string|min:8|max:100',
            'reason'=>'nullable|string|max:2000',
        ]);
        return $this->safe(fn()=>ApiResponse::ok($this->service->decide($this->actor($request),$requestId,$d),
            'Keputusan Finance Approver berhasil dicatat.'));
    }
    public function reworkQueue(Request $request)
    {
        $f=$request->validate(['company_code'=>'nullable|string|max:32','chamber_code'=>'nullable|string|max:40']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->queue($this->actor($request),
            $f['company_code']??null,$f['chamber_code']??null,true)));
    }
    public function reworkShow(Request $request,string $requestId)
    {
        return $this->safe(fn()=>ApiResponse::ok($this->service->show($this->actor($request),$requestId,true)));
    }
    public function rework(Request $request,string $requestId)
    {
        $d=$request->validate(['expected_version'=>'required|integer|min:0',
            'idempotency_key'=>'required|string|min:8|max:100','note'=>'nullable|string|max:2000']);
        return $this->safe(fn()=>ApiResponse::ok($this->service->reviewerRework($this->actor($request),$requestId,
            (int)$d['expected_version'],(string)$d['idempotency_key'],(string)($d['note']??'')),
            'Pengajuan dikembalikan ke antrean Finance Reviewer.'));
    }
    public function pr(Request $request,string $requestId,FundRequestV2PrPdf $pdf)
    {
        $actor=$this->actor($request);
        $doc=$this->service->sourcePr($actor,$requestId);
        return $this->file($pdf->render($doc),\App\Support\PurchasingV2\FundRequestV2PdfName::forType('pr', $doc));
    }
    public function po(Request $request,string $requestId,FundRequestV2PoPdf $pdf)
    {
        $order=$this->service->purchaseOrder($this->actor($request),$requestId);
        return $this->file($pdf->render($order),\App\Support\PurchasingV2\FundRequestV2PdfName::forType('po', $order));
    }
    private function file(string $pdf,string $filename)
    {
        return response($pdf,200,['Content-Type'=>'application/pdf',
            'Content-Disposition'=>'attachment; filename="'.preg_replace('/[^A-Za-z0-9.\-_]/','_',$filename).'"',
            'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }
    public function attachment(Request $request,string $requestId,string $attachmentId)
    {
        // Reuse I07's private attachment access as a strict viewer guard.
        $actor=$this->actor($request);
        $file=$this->service->privateAttachment($actor,$requestId,$attachmentId);
        return Storage::disk('local')->download($file->storage_path,$file->original_name,
            ['Content-Type'=>$file->mime_type,'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }
    private function actor(Request $request): User
    {
        $actor=$request->user();
        if (!$actor || !(bool)$actor->is_active) throw new AuthorizationException('User tidak aktif.');
        $name=strtolower((string)($actor->currentAccessToken()?->name??''));
        if ($name==='pos' || str_starts_with($name,'pos:')) {
            throw new AuthorizationException('Hanya sesi Backoffice diizinkan.');
        }
        return $actor;
    }
    private function safe(callable $callback)
    {
        try {return $callback();}
        catch (DomainException $e) {
            $message=$e->getMessage();
            $conflict=str_contains($message,'Versi')||str_contains($message,'Idempotency')
                ||str_contains($message,'sudah')||str_contains($message,'tidak berada');
            return ApiResponse::error($message,$conflict?'PUR_V2_CONFLICT':'PUR_V2_VALIDATION',$conflict?409:422);
        }
    }
}
