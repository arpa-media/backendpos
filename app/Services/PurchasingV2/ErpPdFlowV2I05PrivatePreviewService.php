<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Read-only, per-record Backoffice proof preview. Never creates a public disk URL. */
final class ErpPdFlowV2I05PrivatePreviewService
{
    public function __construct(private readonly FundRequestV2MatrixAccessService $matrix) {}

    public function metadata(User $actor, string $requestId): array
    {
        [$doc, $proof] = $this->authorize($actor, $requestId);
        if (!$proof) return ['available' => false, 'request_id' => $requestId, 'status' => $doc->status];
        $this->validatedPath($requestId, $proof);
        return [
            'available' => true, 'request_id' => $requestId,
            'status' => (string)$doc->status, 'filename' => $this->filename((string)$proof->proof_original_name),
            'mime_type' => (string)$proof->proof_mime_type, 'size_bytes' => (int)$proof->proof_size_bytes,
            'sha256' => strtolower((string)$proof->proof_sha256),
            'transferred_on' => (string)$proof->transferred_on,
        ];
    }

    /** @return array{bytes: string, mime: string, filename: string, sha256: string} */
    public function content(User $actor, string $requestId): array
    {
        [, $proof] = $this->authorize($actor, $requestId);
        if (!$proof) abort(404, 'Bukti transfer belum tersedia.');
        $path = $this->validatedPath($requestId, $proof);
        $disk = Storage::disk('local');
        if (!$disk->exists($path)) abort(404, 'Bukti transfer privat tidak ditemukan.');
        $expectedSize = (int)$proof->proof_size_bytes;
        if ($expectedSize < 5 || $expectedSize > 25 * 1024 * 1024 || $disk->size($path) !== $expectedSize) {
            throw new HttpException(422, 'Ukuran bukti transfer berubah; preview ditolak.');
        }
        $bytes = $disk->get($path);
        if (!is_string($bytes) || strlen($bytes) !== $expectedSize) {
            throw new HttpException(422, 'Bukti transfer tidak dapat diverifikasi.');
        }
        $sha = strtolower((string)$proof->proof_sha256);
        if (!preg_match('/^[a-f0-9]{64}$/D', $sha) || !hash_equals($sha, hash('sha256', $bytes))) {
            throw new HttpException(422, 'Checksum bukti transfer tidak cocok; preview ditolak.');
        }
        $actual = $this->sniff($bytes);
        $declared = strtolower(trim((string)$proof->proof_mime_type));
        if (!$actual || ($actual !== $declared && !($actual === 'image/jpeg' && $declared === 'image/jpg'))) {
            throw new HttpException(422, 'MIME bukti transfer tidak sesuai dengan isi berkas.');
        }
        return ['bytes' => $bytes, 'mime' => $actual, 'filename' => $this->filename((string)$proof->proof_original_name), 'sha256' => $sha];
    }

    private function authorize(User $actor, string $requestId): array
    {
        $doc = FundRequestV2::query()->whereKey($requestId)->firstOrFail();
        // Exactly the same document-level View/HR PT+Outlet policy as PR/PO/GR.
        $this->matrix->assertCanView($doc, $actor);
        if ((string)$doc->mode !== 'PENGAJUAN') throw new AuthorizationException('Bukti release hanya untuk Pengajuan Dana.');
        $row = DB::table('pur_v2_disbursements')->where('request_id', $requestId)->first();
        if (!$row || (string)$row->status !== 'RELEASED') return [$doc, null];
        // A row without the I09 committed release event is not sufficient evidence.
        $valid = DB::table('pur_v2_request_events')->where('id', (string)$row->release_event_id)
            ->where('request_id', $requestId)->where('action_code', 'RECORD_RELEASE')->exists();
        if (!$valid) throw new HttpException(409, 'Event release tidak cocok dengan bukti transfer.');
        if ((string)$row->company_code !== (string)$doc->company_code) {
            throw new HttpException(409, 'PT pada bukti transfer tidak cocok.');
        }
        return [$doc, $row];
    }

    private function validatedPath(string $requestId, object $proof): string
    {
        $path = (string)$proof->proof_storage_path;
        $prefix = 'purchasing-v2/release/'.$requestId.'/';
        if (!str_starts_with($path, $prefix)
            || !preg_match('~^purchasing-v2/release/[0-9A-HJKMNP-TV-Z]{26}/[0-9A-HJKMNP-TV-Z]{26}\.(?:pdf|jpg|png|webp)$~iD', $path)) {
            throw new HttpException(422, 'Path privat bukti transfer tidak valid.');
        }
        return $path;
    }

    private function sniff(string $bytes): ?string
    {
        if (str_starts_with($bytes, '%PDF-')) return 'application/pdf';
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) return 'image/jpeg';
        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) return 'image/png';
        if (substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') return 'image/webp';
        return null;
    }

    private function filename(string $name): string
    {
        $leaf = basename(str_replace('\\', '/', $name));
        $safe = trim(substr(preg_replace('/[^A-Za-z0-9._()-]+/', '_', $leaf) ?: 'bukti-transfer', 0, 160));
        return $safe !== '' ? $safe : 'bukti-transfer';
    }
}
