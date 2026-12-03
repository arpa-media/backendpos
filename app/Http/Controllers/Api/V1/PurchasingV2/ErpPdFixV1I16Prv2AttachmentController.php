<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\PurchasingV2;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use App\Services\PurchasingV2\FundRequestV2MatrixAccessService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * I16: PRv2 attachment preview for the Purchasing read-only workspace.
 * Matrix document gate is identical to I06 PRv2 bridge and I12 lines.
 * Never use a legacy purchasing/document-attachments lookup as a fallback.
 */
final class ErpPdFixV1I16Prv2AttachmentController extends Controller
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $matrix) {}

    public function index(Request $request, string $id)
    {
        return $this->safe(function () use ($request, $id) {
            $this->document($request, $id);
            if (!Schema::hasTable('pur_v2_request_attachments')) {
                throw new DomainException('Tabel lampiran PRv2 belum tersedia; periksa migration Purchasing V2.');
            }
            $rows = DB::table('pur_v2_request_attachments')->where('request_id', $id)
                ->orderBy('created_at')->orderBy('id')->limit(101)
                ->get(['id', 'original_name', 'mime_type', 'size_bytes', 'document_type']);
            if ($rows->count() > 100) throw new DomainException('Lampiran melebihi batas tampilan 100 berkas.');
            return ApiResponse::ok([
                'record_id' => $id,
                'items' => $rows->map(static fn ($row) => [
                    'id' => (string) $row->id,
                    'original_name' => (string) $row->original_name,
                    'mime_type' => (string) $row->mime_type,
                    'size_bytes' => (int) $row->size_bytes,
                    'document_type' => (string) $row->document_type,
                ])->all(),
            ])->header('Cache-Control', 'private, no-store');
        });
    }

    public function content(Request $request, string $id, string $attachmentId)
    {
        // Always authorize the PRv2 document before looking up an attachment ID.
        $this->document($request, $id);
        if (!Schema::hasTable('pur_v2_request_attachments')) throw new NotFoundHttpException();
        $file = DB::table('pur_v2_request_attachments')
            ->where('request_id', $id)->where('id', $attachmentId)->first();
        if (!$file || (string) $file->storage_disk !== 'local') throw new NotFoundHttpException();
        $storagePath = (string) $file->storage_path;
        $prefix = 'purchasing_v2/' . $id . '/';
        if (!str_starts_with($storagePath, $prefix)
            || str_contains($storagePath, '\\')
            || in_array('..', explode('/', $storagePath), true)
            || !Storage::disk('local')->exists($storagePath)) {
            throw new NotFoundHttpException('Berkas privat tidak ditemukan.');
        }
        $name = basename(str_replace('\\', '/', (string) $file->original_name));
        $name = trim((string) preg_replace('/[\x00-\x1f\x7f"<>:|?*]+/', '_', $name));
        if ($name === '') $name = 'lampiran';
        $mime = strtolower(trim((string) $file->mime_type));
        if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)) {
            $mime = 'application/octet-stream';
        }
        // Stream private bytes; Axios receives a Blob and previews only after MIME + magic-byte checks.
        return Storage::disk('local')->download($storagePath, $name, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Pragma' => 'no-cache',
        ]);
    }

    private function document(Request $request, string $id): FundRequestV2
    {
        $actor = $this->actor($request);
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->matrix->assertCanView($doc, $actor);
        return $doc;
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        if (!$user || !(bool) $user->is_active) throw new AuthorizationException('Akun Backoffice tidak aktif.');
        $name = strtolower((string) ($user->currentAccessToken()?->name ?? ''));
        if ($name === 'pos' || str_starts_with($name, 'pos:')) {
            throw new AuthorizationException('Token Android POS tidak dapat mengakses lampiran Purchasing.');
        }
        return $user;
    }

    private function safe(callable $callback)
    {
        try { return $callback(); }
        catch (DomainException $e) { return ApiResponse::error($e->getMessage(), 'ERP_PD_I16_PREVIEW_VALIDATION', 422); }
    }
}
