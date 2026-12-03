<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2I13EvidenceReleasePolicy;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Two document types from one committed I10 realization; no ledger mutations. */
final class ErpPdFlowV2I08Hf01RealizationEvidenceService
{
    public function __construct(
        private readonly FundRequestV2MatrixAccessService $matrix,
        private readonly FundRequestV2V7I05ChamberApprovalGate $reviewGate
    ) {}

    public function listing(User $actor, string $requestId, string $scope): array
    {
        $doc = $this->authorize($actor, $requestId, $scope);
        // ERP-FIX-PR-I13: never disclose metadata before a real Fund Release.
        if (! $this->isReleased($doc)) {
            return [
                'request_id' => $requestId, 'available' => false, 'funds_released' => false,
                'items' => [], 'missing_types' => [], 'status' => 'NOT_RELEASED',
                'expected_count' => 2, 'actual_count' => 0,
            ];
        }
        $this->schema();
        $real = DB::table('pur_v2_realizations')->where('request_id', $requestId)->first();
        if (! $real) {
            return [
                'request_id' => $requestId, 'available' => false,
                'items' => [], 'missing_types' => ['INVOICE', 'SUPPORT'],
                'status' => 'NOT_SUBMITTED', 'expected_count' => 2, 'actual_count' => 0,
            ];
        }
        $rows = DB::table('pur_v2_realization_documents')
            ->where('realization_id', (string) $real->id)
            ->whereIn('document_type', ['INVOICE', 'SUPPORT'])
            ->orderBy('document_type')->orderBy('id')
            ->get(['id', 'document_type', 'original_name', 'mime_type', 'size_bytes']);
        $types = $rows->pluck('document_type')->map(static fn ($type) => (string) $type)->all();
        $missing = array_values(array_diff(['INVOICE', 'SUPPORT'], $types));
        $duplicates = count($types) !== count(array_unique($types));
        $items = $rows->map(static fn ($row): array => [
            'id' => (string) $row->id,
            'type' => (string) $row->document_type,
            'name' => (string) $row->original_name,
            'mime_type' => (string) $row->mime_type,
            'size_bytes' => (int) $row->size_bytes,
        ])->all();
        return [
            'request_id' => $requestId, 'available' => $items !== [],
            'items' => $items, 'missing_types' => $missing,
            'status' => $duplicates ? 'DUPLICATE_TYPE_REVIEW_REQUIRED'
                : ($missing !== [] ? 'PARTIAL_EVIDENCE_REVIEW_REQUIRED' : 'BOTH_DOCUMENTS_PRESENT'),
            'expected_count' => 2, 'actual_count' => count($items),
        ];
    }

    /** @return array{bytes:string,mime:string,filename:string} */
    public function content(User $actor, string $requestId, string $documentId, string $scope): array
    {
        $doc = $this->authorize($actor, $requestId, $scope);
        // ERP-FIX-PR-I13: direct document URL cannot bypass the monitor UI.
        if (! $this->isReleased($doc)) {
            throw new AuthorizationException('Bukti realisasi belum tersedia sebelum Fund Released.');
        }
        $this->schema();
        $row = DB::table('pur_v2_realization_documents as d')
            ->join('pur_v2_realizations as r', 'r.id', '=', 'd.realization_id')
            ->where('r.request_id', $requestId)
            ->where('d.id', $documentId)
            ->whereIn('d.document_type', ['INVOICE', 'SUPPORT'])
            ->first(['d.storage_disk', 'd.storage_path', 'd.original_name',
                'd.mime_type', 'd.size_bytes', 'd.sha256']);
        if (! $row) abort(404, 'Bukti realisasi tidak tersedia.');
        $path = (string) $row->storage_path;
        $prefix = 'purchasing-v2/realization/'.$requestId.'/';
        if ((string) $row->storage_disk !== 'local' || ! str_starts_with($path, $prefix)
            || ! preg_match('~^purchasing-v2/realization/[0-9A-HJKMNP-TV-Z]{26}/[0-9A-HJKMNP-TV-Z]{26}\.(?:pdf|jpg|png|webp)$~iD', $path)) {
            throw new HttpException(422, 'Path bukti realisasi privat tidak valid.');
        }
        $disk = Storage::disk('local');
        if (! $disk->exists($path)) abort(404, 'Berkas realisasi privat tidak ditemukan.');
        $size = (int) $row->size_bytes;
        if ($size < 1 || $size > 10485760 || (int) $disk->size($path) !== $size) {
            throw new HttpException(422, 'Ukuran bukti realisasi tidak cocok.');
        }
        $bytes = $disk->get($path);
        if (! is_string($bytes) || strlen($bytes) !== $size) {
            throw new HttpException(422, 'Isi bukti realisasi tidak dapat diverifikasi.');
        }
        $sha = strtolower((string) $row->sha256);
        if (! preg_match('/^[a-f0-9]{64}$/D', $sha)
            || ! hash_equals($sha, hash('sha256', $bytes))) {
            throw new HttpException(422, 'Checksum bukti realisasi tidak cocok.');
        }
        $mime = $this->sniff($bytes);
        if ($mime === null || $mime !== strtolower((string) $row->mime_type)) {
            throw new HttpException(422, 'MIME bukti realisasi tidak cocok dengan isi berkas.');
        }
        return ['bytes' => $bytes, 'mime' => $mime, 'filename' => $this->filename((string) $row->original_name)];
    }

    private function authorize(User $actor, string $id, string $scope): FundRequestV2
    {
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        if ((string) $doc->mode !== 'PENGAJUAN') {
            throw new AuthorizationException('Lampiran ini hanya untuk realisasi Pengajuan Dana.');
        }
        if ($scope === 'FINANCE_REVIEWER') {
            // Dedicated Finance Reviewer View; no generic Owner/Executive fallback.
            $this->matrix->assertCanViewFinanceReviewerDocument($doc, $actor);
            return $doc;
        }
        if ($scope === 'MINE') {
            if ((string) $doc->requester_user_id !== (string) $actor->getKey()) {
                throw new AuthorizationException('Bukan dokumen milik requester ini.');
            }
        } elseif ($scope === 'REVIEW') {
            $self = (string) $doc->requester_user_id === (string) $actor->getKey();
            if ($self && !(app(FundRequestV2V7I03DataScopeService::class)->isAdmin($actor)
                && (bool) config('erp_v11_i02.admin_self_approval_enabled', false))) {
                throw new AuthorizationException('Requester tidak dapat membaca sebagai reviewer sendiri.');
            }
            $this->reviewGate->assertView($actor, $doc);
        } else {
            throw new AuthorizationException('Scope preview realisasi tidak valid.');
        }
        $this->matrix->assertCanView($doc, $actor);
        return $doc;
    }

    /** Read-only, source-of-truth release check. Status alone never grants access. */
    private function isReleased(FundRequestV2 $doc): bool
    {
        if (! FundRequestV2I13EvidenceReleasePolicy::hasReachedFundsReleased((string) $doc->status)
            || ! Schema::hasTable('pur_v2_disbursements')) {
            return false;
        }
        return DB::table('pur_v2_disbursements')
            ->where('request_id', (string) $doc->getKey())
            ->where('company_code', (string) $doc->company_code)
            ->where('status', 'RELEASED')
            ->exists();
    }

    private function schema(): void
    {
        foreach (['pur_v2_realizations', 'pur_v2_realization_documents'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new DomainException('Schema bukti realisasi belum terpasang: '.$table);
            }
        }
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
        $value = substr(preg_replace('/[^A-Za-z0-9._()-]+/', '_', $leaf) ?: 'bukti-realisasi', 0, 150);
        return $value !== '' ? $value : 'bukti-realisasi';
    }
}
