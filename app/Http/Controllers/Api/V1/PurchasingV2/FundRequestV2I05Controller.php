<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Services\PurchasingV2\FundRequestV2DraftService;
use App\Support\PurchasingV2\FundRequestV2PrPdf;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/** Sanctum protected via existing v1 api group; never accepts actor/chamber from JSON. */
final class FundRequestV2I05Controller extends Controller
{
    public function __construct(private readonly FundRequestV2DraftService $service) {}

    public function mine(Request $request, string $chamberSlug)
    {
        return ApiResponse::ok($this->service->mine($this->actor($request), $chamberSlug));
    }

    public function show(Request $request, string $chamberSlug, string $requestId)
    {
        return ApiResponse::ok($this->service->show($this->actor($request), $chamberSlug, $requestId));
    }

    public function create(Request $request, string $chamberSlug)
    {
        $input = $this->draftInput($request);
        $input['client_request_key'] = $request->validate(['client_request_key' => 'required|string|min:8|max:120'])['client_request_key'];
        return $this->safe(fn () => ApiResponse::ok(
            $this->service->create($this->actor($request), $chamberSlug, $input), 'Draft Pengajuan Dana tersimpan.', 201));
    }

    public function update(Request $request, string $chamberSlug, string $requestId)
    {
        $input = $this->draftInput($request);
        $input = [...$input, ...$request->validate([
            'idempotency_key' => 'required|string|min:8|max:120',
            'expected_version' => 'required|integer|min:0',
        ])];
        return $this->safe(fn () => ApiResponse::ok(
            $this->service->update($this->actor($request), $chamberSlug, $requestId, $input), 'Draft diperbarui.'));
    }

    public function submit(Request $request, string $chamberSlug, string $requestId)
    {
        $data = $request->validate(['idempotency_key' => 'required|string|min:8|max:120',
            'expected_version' => 'required|integer|min:0']);
        return $this->safe(fn () => ApiResponse::ok(
            $this->service->submit($this->actor($request), $chamberSlug, $requestId, $data),
            'Pengajuan dikirim ke antrean Executive Chamber.'));
    }

    public function upload(Request $request, string $chamberSlug, string $requestId)
    {
        $data = $request->validate([
            'document' => 'required|file|max:10240|mimetypes:application/pdf,image/jpeg,image/png,image/webp',
            'document_type' => 'required|in:QUOTATION,SUPPORT',
            'idempotency_key' => 'required|string|min:8|max:120',
            'expected_version' => 'required|integer|min:0',
        ]);
        return $this->safe(fn () => ApiResponse::ok($this->service->upload(
            $this->actor($request), $chamberSlug, $requestId, $request->file('document'), $data),
            'Dokumen tersimpan secara privat.'));
    }

    public function removeDocument(Request $request, string $chamberSlug, string $requestId, string $documentId)
    {
        $data = $request->validate(['idempotency_key' => 'required|string|min:8|max:120',
            'expected_version' => 'required|integer|min:0']);
        return $this->safe(fn () => ApiResponse::ok($this->service->removeDocument(
            $this->actor($request), $chamberSlug, $requestId, $documentId, $data), 'Dokumen dihapus.'));
    }

    public function downloadDocument(Request $request, string $chamberSlug, string $requestId, string $documentId)
    {
        $row = $this->service->document($this->actor($request), $chamberSlug, $requestId, $documentId);
        return Storage::disk('local')->download($row->storage_path, $row->original_name, [
            'Content-Type' => $row->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function downloadPr(Request $request, string $chamberSlug, string $requestId, FundRequestV2PrPdf $pdf)
    {
        $doc = $this->service->pr($this->actor($request), $chamberSlug, $requestId);
        return response($pdf->render($doc), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $doc->request_number . '.pdf"',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    private function draftInput(Request $request): array
    {
        return $request->validate([
            'company_code' => 'required|string|max:32',
            'scope_type' => 'required|in:COMPANY,OUTLET',
            'outlet_id' => 'nullable|string|max:26',
            'category_code' => 'required|string|max:40',
            'request_note' => 'nullable|string|max:2000',
            'ga_ticket_reference' => 'nullable|string|max:80',
            'needed_on' => 'nullable|date_format:Y-m-d',
            'items' => 'required|array|min:1|max:40',
            'items.*.item_name' => 'required|string|max:255',
            'items.*.qty' => 'required',
            'items.*.uom' => 'required|string|max:64',
            'items.*.estimated_unit_price' => 'nullable',
            'items.*.notes' => 'nullable|string|max:1000',
        ]);
    }

    private function actor(Request $request): \App\Models\User
    {
        $user = $request->user();
        if (!$user || !(bool) $user->is_active) throw new AuthorizationException('Akun Backoffice tidak aktif.');
        $tokenName = strtolower((string) ($user->currentAccessToken()?->name ?? ''));
        if ($tokenName === 'pos' || str_starts_with($tokenName, 'pos:')) {
            throw new AuthorizationException('Pengajuan Dana V2 hanya menerima token Backoffice.');
        }
        return $user;
    }

    private function safe(callable $callback)
    {
        try {
            return $callback();
        } catch (DomainException|InvalidArgumentException $exception) {
            $message = $exception->getMessage();
            $conflict = str_contains($message, 'Versi draft') || str_contains($message, 'key sudah');
            return ApiResponse::error($message, $conflict ? 'PUR_V2_CONFLICT' : 'PUR_V2_VALIDATION', $conflict ? 409 : 422);
        }
    }
}
