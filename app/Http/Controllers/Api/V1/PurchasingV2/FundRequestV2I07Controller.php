<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2FinanceReviewerService;
use App\Support\PurchasingV2\FundRequestV2PrPdf;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class FundRequestV2I07Controller extends Controller
{
    public function __construct(private readonly FundRequestV2FinanceReviewerService $service) {}

    public function queue(Request $request)
    {
        $filters = $request->validate(['company_code' => 'nullable|string|max:32', 'chamber_code' => 'nullable|string|max:40']);
        return $this->safe(fn () => ApiResponse::ok($this->service->queue(
            $this->actor($request), $filters['company_code'] ?? null, $filters['chamber_code'] ?? null)));
    }

    public function show(Request $request, string $requestId)
    {
        return $this->safe(fn () => ApiResponse::ok($this->service->show($this->actor($request), $requestId)));
    }

    public function decide(Request $request, string $requestId)
    {
        $data = $request->validate([
            'decision' => 'required|in:APPROVE,REJECT',
            'expected_version' => 'required|integer|min:0',
            'idempotency_key' => 'required|string|min:8|max:100',
            'reason' => 'nullable|string|max:2000',
            // I03: needed_on is read from the locked request snapshot, never from reviewer input.
            'estimated_payment_on' => 'nullable|date_format:Y-m-d',
            'funding_treasury_account_id' => 'nullable|string|size:26',
        ]);
        return $this->safe(fn () => ApiResponse::ok($this->service->decide(
            $this->actor($request), $requestId, $data), 'Keputusan Finance Reviewer tersimpan.'));
    }

    public function reopen(Request $request, string $requestId)
    {
        $input = $request->validate([
            'expected_version' => 'required|integer|min:0',
            'idempotency_key' => 'required|string|min:8|max:100',
        ]);
        return $this->safe(fn () => ApiResponse::ok($this->service->reopen(
            $this->actor($request), $requestId, (int) $input['expected_version'],
            $input['idempotency_key']), 'Draft dibuka kembali untuk perbaikan.'));
    }

    public function downloadPr(Request $request, string $requestId, FundRequestV2PrPdf $pdf)
    {
        $doc = $this->service->pr($this->actor($request), $requestId);
        return response($pdf->render($doc), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $doc->request_number . '.pdf"',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function downloadAttachment(Request $request, string $requestId, string $attachmentId)
    {
        $file = $this->service->privateAttachment($this->actor($request), $requestId, $attachmentId);
        return Storage::disk('local')->download($file->storage_path, $file->original_name, [
            'Content-Type' => $file->mime_type, 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        if (!$actor || !(bool) $actor->is_active) throw new AuthorizationException('Akun Backoffice tidak aktif.');
        $name = strtolower((string) ($actor->currentAccessToken()?->name ?? ''));
        if ($name === 'pos' || str_starts_with($name, 'pos:')) {
            throw new AuthorizationException('Finance Reviewer hanya dapat diakses lewat Backoffice.');
        }
        return $actor;
    }

    private function safe(callable $fn)
    {
        try { return $fn(); }
        catch (DomainException $e) {
            $message = $e->getMessage();
            $conflict = str_contains($message, 'Versi') || str_contains($message, 'Idempotency')
                || str_contains($message, 'sudah diproses') || str_contains($message, 'tidak sedang');
            return ApiResponse::error($message, $conflict ? 'PUR_V2_CONFLICT' : 'PUR_V2_VALIDATION', $conflict ? 409 : 422);
        }
    }
}
