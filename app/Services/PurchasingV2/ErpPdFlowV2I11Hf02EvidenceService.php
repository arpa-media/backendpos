<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Models\PurchasingV2\FundRequestV2;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\{DB, Schema, Storage};
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Read-only final evidence. Reviewer and Approver have DISTINCT process grants;
 * never reuse the I08 FINANCE_REVIEWER-only View scope for an Approver.
 */
final class ErpPdFlowV2I11Hf02EvidenceService
{
    public function __construct(
        private readonly ErpPdFlowV2I11FinalService $final,
        private readonly FundRequestV2TaxService $taxService
    ) {}

    private function authorize(User $actor, string $id, string $role): FundRequestV2
    {
        if (!in_array($role, ['reviewer', 'approver', 'tax_approver'], true)) {
            throw new AuthorizationException('Peran preview final tidak dikenal.');
        }
        // I11 and I13 independently validate document scope, Matrix/Spatie,
        // role/level, PT and task stage; the URL role is never trusted as a grant.
        $state = $role === 'tax_approver'
            ? $this->taxService->show($actor, $id)
            : $this->final->show($actor, $id, $role);
        $document = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $status = (string) $document->status;
        if ((string) $document->mode !== 'PENGAJUAN'
            || ($role === 'reviewer' && !in_array($status, ['REALIZATION_SUBMITTED', 'FINAL_REVIEW', 'FINAL_APPROVAL'], true))
            || ($role === 'approver' && $status !== 'FINAL_APPROVAL')
            || ($role === 'tax_approver' && (!in_array($status, ['REALIZATION_SUBMITTED', 'FINAL_REVIEW'], true)
                || !(bool) ($state['can_decide'] ?? false)
                || (string) ($state['tax']['status'] ?? '') !== 'PENDING_APPROVAL'))) {
            throw new AuthorizationException('Tahap request tidak berhak membuka bukti final.');
        }
        if ($role === 'approver') {
            $review = DB::table('pur_v2_i11_final_reviews')->where('request_id', $id)
                ->where('status', 'PENDING_APPROVAL')->orderByDesc('round_no')->first();
            if (!$review || (string) $review->reviewer_user_id === (string) $actor->getKey()
                || !($state['can_decide'] ?? false)) {
                throw new AuthorizationException('Belum ada final review terkunci yang terotorisasi untuk Approver ini.');
            }
        }
        return $document;
    }

    public function listing(User $actor, string $id, string $role): array
    {
        $doc = $this->authorize($actor, $id, $role);
        $this->schema();
        $real = DB::table('pur_v2_realizations')->where('request_id', $id)
            ->where('company_code', (string) $doc->company_code)->first();
        $tax = DB::table('pur_v2_tax_reviews')->where('request_id', $id)
            ->where('company_code', (string) $doc->company_code)->first();
        $items = [];
        if ($real) {
            foreach (DB::table('pur_v2_realization_documents')->where('realization_id', $real->id)
                ->whereIn('document_type', ['INVOICE', 'SUPPORT'])->orderBy('document_type')->get() as $file) {
                $items[] = $this->metadata($file, 'REALIZATION');
            }
        }
        if ($tax) {
            $latest = [];
            foreach (DB::table('pur_v2_tax_documents')->where('tax_review_id', $tax->id)
                ->where('review_round', $tax->review_round)
                ->orderBy('document_type')->orderBy('version_no')->get() as $file) {
                $latest[(string) $file->document_type] = $file;
            }
            foreach ($latest as $file) {
                // Approver only receives reviewer-accepted evidence; no drafts or rejected revisions.
                if ($role === 'reviewer' || (string) $file->status === 'ACCEPTED') {
                    $items[] = $this->metadata($file, 'TAX');
                }
            }
        }
        $types = array_column(array_filter($items, static fn(array $f): bool => $f['group'] === 'REALIZATION'), 'type');
        return ['contract' => 'ERP-PD-FLOW-V2-I11-HF02', 'mode' => 'READ_ONLY',
            'request_id' => $id, 'role' => $role, 'items' => $items,
            'missing_realization_types' => array_values(array_diff(['INVOICE', 'SUPPORT'], $types)),
            'database_writes' => 0];
    }

    /** @return array{bytes:string,mime:string,filename:string} */
    public function content(User $actor, string $id, string $role, string $fileId): array
    {
        $doc = $this->authorize($actor, $id, $role);
        $this->schema();
        $real = DB::table('pur_v2_realizations')->where('request_id', $id)
            ->where('company_code', (string) $doc->company_code)->first();
        $tax = DB::table('pur_v2_tax_reviews')->where('request_id', $id)
            ->where('company_code', (string) $doc->company_code)->first();
        $file = null;
        $prefix = '';
        if ($real) {
            $file = DB::table('pur_v2_realization_documents')->where('realization_id', $real->id)
                ->where('id', $fileId)->whereIn('document_type', ['INVOICE', 'SUPPORT'])->first();
            if ($file) $prefix = 'purchasing-v2/realization/'.$id.'/';
        }
        if (!$file && $tax) {
            $file = DB::table('pur_v2_tax_documents')->where('tax_review_id', $tax->id)
                ->where('review_round', $tax->review_round)->where('id', $fileId)->first();
            if ($file) {
                // Never preview stale or rejected tax revisions on a final approver screen.
                $newest = DB::table('pur_v2_tax_documents')->where('tax_review_id', $tax->id)
                    ->where('review_round', $tax->review_round)
                    ->where('document_type', $file->document_type)->max('version_no');
                if ((int) $file->version_no !== (int) $newest
                    || ($role !== 'reviewer' && (string) $file->status !== 'ACCEPTED')) {
                    abort(404, 'Lampiran pajak ini tidak tersedia pada review final.');
                }
                $prefix = 'purchasing-v2/tax/'.$id.'/'.(int) $tax->review_round.'/';
            }
        }
        if (!$file) abort(404, 'Bukti final tidak tersedia pada request ini.');
        $path = (string) $file->storage_path;
        if ((string) $file->storage_disk !== 'local' || !str_starts_with($path, $prefix)
            || !preg_match('~^'.preg_quote($prefix, '~').'[0-9A-HJKMNP-TV-Z]{26}\.(?:pdf|jpg|png|webp)$~iD', $path)) {
            throw new HttpException(422, 'Path dokumen privat tidak valid.');
        }
        $disk = Storage::disk('local');
        if (!$disk->exists($path)) abort(404, 'Bukti privat tidak ditemukan.');
        $size = (int) $file->size_bytes;
        if ($size < 1 || $size > 10485760 || (int) $disk->size($path) !== $size) {
            throw new HttpException(422, 'Ukuran bukti tidak sesuai.');
        }
        $bytes = $disk->get($path);
        if (!is_string($bytes) || strlen($bytes) !== $size
            || !preg_match('/^[a-f0-9]{64}$/iD', (string) $file->sha256)
            || !hash_equals(strtolower((string) $file->sha256), hash('sha256', $bytes))) {
            throw new HttpException(422, 'Checksum bukti tidak cocok.');
        }
        $mime = match (true) {
            str_starts_with($bytes, '%PDF-') => 'application/pdf',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'image/png',
            substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
        if ($mime === null || $mime !== strtolower((string) $file->mime_type)) {
            throw new HttpException(422, 'MIME bukti tidak sesuai isi.');
        }
        $leaf = basename(str_replace('\\', '/', (string) $file->original_name));
        $name = substr(preg_replace('/[^A-Za-z0-9._()-]+/', '_', $leaf) ?: 'bukti-final', 0, 150);
        return ['bytes' => $bytes, 'mime' => $mime, 'filename' => $name];
    }

    private function metadata(object $f, string $group): array
    {
        return ['id' => (string) $f->id, 'group' => $group, 'type' => (string) $f->document_type,
            'name' => (string) $f->original_name, 'mime_type' => (string) $f->mime_type,
            'size_bytes' => (int) $f->size_bytes,
            'status' => $group === 'TAX' ? (string) $f->status : 'SUBMITTED'];
    }

    private function schema(): void
    {
        foreach (['pur_v2_realizations', 'pur_v2_realization_documents', 'pur_v2_tax_reviews',
            'pur_v2_tax_documents', 'pur_v2_i11_final_reviews'] as $table) {
            if (!Schema::hasTable($table)) throw new DomainException('Schema I11/I13 belum tersedia: '.$table);
        }
    }
}
