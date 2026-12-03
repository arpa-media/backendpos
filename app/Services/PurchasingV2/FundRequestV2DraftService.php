<?php

declare(strict_types=1);

namespace App\Services\PurchasingV2;

use App\Domain\PurchasingV2\FundRequestV2StateMachine as Machine;
use App\Models\PurchasingV2\FundRequestV2;
use App\Models\PurchasingV2\FundRequestV2ApprovalTask;
use App\Models\PurchasingV2\FundRequestV2Event;
use App\Models\PurchasingV2\FundRequestV2Item;
use App\Models\User;
use App\Support\PurchasingV2\FundRequestV2DraftInput;
use App\Support\PurchasingV2\FundRequestV2Estimate;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** I05 scoped draft/submit only; does not enable generic I02 transitions. */
final class FundRequestV2DraftService
{
    public function __construct(
        private readonly FundRequestV2LauncherContextService $launcher,
        private readonly FundRequestV2MatrixAccessService $matrix,
    ) {}

    public function create(User $user, string $slug, array $payload): array
    {
        $this->assertEnabled();
        $data = FundRequestV2DraftInput::normalize($payload);
        $ctx = $this->assertScope($user, $slug, $data);
        $key = $this->key((string) ($payload['client_request_key'] ?? ''));
        $sourceKey = 'I05:' . $user->getKey() . ':' . $key;
        $fingerprint = $this->fingerprint($data);
        $existing = FundRequestV2::query()->where('external_source_key', $sourceKey)->first();
        if ($existing) return $this->replayCreate($user, $slug, $existing, $fingerprint);

        try {
            $created = DB::transaction(function () use ($user, $ctx, $data, $sourceKey, $fingerprint, $key): FundRequestV2 {
                $id = (string) Str::ulid();
                $doc = new FundRequestV2();
                $doc->forceFill([
                    'id' => $id,
                    'request_number' => app(ErpFixPrI04DocumentNumberService::class)
                        ->next('PR', 'PENGAJUAN', $data['category_code'], $ctx['source_chamber']),
                    'external_source_key' => $sourceKey,
                    'mode' => 'PENGAJUAN', 'category_code' => $data['category_code'],
                    'source_chamber' => $ctx['source_chamber'],
                    'filter_chamber' => $ctx['filter_chamber'],
                    'approval_chamber' => $ctx['approval_chamber'],
                    'scope_type' => $data['scope_type'], 'company_code' => $data['company_code'],
                    'outlet_id' => $data['outlet_id'], 'requester_user_id' => (string) $user->getKey(),
                    'requester_name_snapshot' => $ctx['requester']['name'],
                    'requester_nisj_snapshot' => $ctx['requester']['nisj'],
                    'status' => 'DRAFT', 'lock_version' => 0, 'status_changed_at' => now(),
                    'context_snapshot' => [
                        'request_note' => $data['request_note'],
                        'ga_ticket_reference' => $data['ga_ticket_reference'],
                        'needed_on' => $data['needed_on'],
                        'create_fingerprint' => $fingerprint, 'created_by' => 'PURCHASING_V2_I05',
                    ],
                ]);
                $doc->save();
                $this->replaceItems($doc, $data['items']);
                $this->event($doc, 0, 'CREATE_DRAFT', 'NONE', 'DRAFT', $user, $key, $fingerprint,
                    ['category_code' => $data['category_code'], 'item_count' => count($data['items'])]);
                return $doc;
            }, 3);
        } catch (QueryException $exception) {
            // A concurrent retry may win unique external_source_key race.
            $retry = FundRequestV2::query()->where('external_source_key', $sourceKey)->first();
            if (!$retry) throw $exception;
            return $this->replayCreate($user, $slug, $retry, $fingerprint);
        }
        return $this->serialize($created, true);
    }

    public function update(User $user, string $slug, string $id, array $payload): array
    {
        $this->assertEnabled();
        $data = FundRequestV2DraftInput::normalize($payload);
        $key = $this->key((string) ($payload['idempotency_key'] ?? ''));
        $version = $this->version($payload['expected_version'] ?? null);
        $fingerprint = $this->fingerprint($data);
        $doc = DB::transaction(function () use ($user, $slug, $id, $data, $key, $version, $fingerprint): FundRequestV2 {
            $doc = $this->lockedOwner($user, $slug, $id);
            $old = $this->previous($doc, $key, $fingerprint);
            if ($old) return $doc;
            $this->assertDraftVersion($doc, $version);
            if ($data['company_code'] !== $doc->company_code || $data['scope_type'] !== $doc->scope_type
                || $data['outlet_id'] !== $doc->outlet_id) {
                throw new AuthorizationException('Scope/PT pengajuan tidak boleh diubah setelah draft dibuat.');
            }
            $doc->category_code = $data['category_code'];
            $snap = (array) ($doc->context_snapshot ?? []);
            $snap['request_note'] = $data['request_note'];
            $snap['ga_ticket_reference'] = $data['ga_ticket_reference'];
            $snap['needed_on'] = $data['needed_on'];
            $doc->context_snapshot = $snap;
            $before = (int) $doc->lock_version;
            $doc->lock_version = $before + 1;
            $doc->save();
            $this->replaceItems($doc, $data['items']);
            $this->event($doc, $before + 1, 'UPDATE_DRAFT', 'DRAFT', 'DRAFT', $user, $key, $fingerprint,
                ['category_code' => $data['category_code'], 'item_count' => count($data['items'])]);
            return $doc;
        }, 3);
        return $this->serialize($doc, true);
    }

    public function submit(User $user, string $slug, string $id, array $payload): array
    {
        $this->assertEnabled(true);
        $key = $this->key((string) ($payload['idempotency_key'] ?? ''));
        $version = $this->version($payload['expected_version'] ?? null);
        $fingerprint = hash('sha256', 'SUBMIT|' . $id . '|' . $user->getKey());
        $doc = DB::transaction(function () use ($user, $slug, $id, $key, $version, $fingerprint): FundRequestV2 {
            $doc = $this->lockedOwner($user, $slug, $id, true);
            if ($this->previous($doc, $key, $fingerprint)) return $doc;
            $this->assertDraftVersion($doc, $version);
            $neededOn = (string) (((array) ($doc->context_snapshot ?? []))['needed_on'] ?? '');
            if (\App\Services\PurchasingV2\FundRequestV2FinanceReviewerService::date($neededOn) === null) {
                throw new DomainException('Tanggal kebutuhan wajib diisi requester sebelum mengirim persetujuan.');
            }
            $items = FundRequestV2Item::query()->where('request_id', $doc->id)->orderBy('line_no')->get();
            if ($items->isEmpty()) throw new DomainException('Isi minimal satu item sebelum submit.');
            foreach ($items as $item) {
                if (in_array($doc->category_code, ['ASSET','SERVICE'], true)) {
                    if ($item->estimated_unit_price !== null || $item->estimated_total !== null) {
                        throw new DomainException('Requester Aset/Service tidak boleh mengisi estimasi.');
                    }
                } elseif ($item->estimated_unit_price === null || $item->estimated_total === null) {
                    throw new DomainException('Estimasi wajib lengkap sebelum submit.');
                }
            }
            $documents = DB::table('pur_v2_request_attachments')->where('request_id', $doc->id)
                ->get(['storage_disk', 'storage_path']);
            $hasEvidence = false;
            foreach ($documents as $document) {
                if ($document->storage_disk === 'local' && Storage::disk('local')->exists($document->storage_path)) {
                    $hasEvidence = true;
                    break;
                }
            }
            if (!$hasEvidence) throw new DomainException('Upload minimal satu dokumen pendukung/quotation sebelum submit.');
            $next = Machine::next('DRAFT', 'SUBMIT', (string) $doc->category_code, 'PENGAJUAN');
            $sequence = (int) $doc->lock_version + 1;
            $doc->status = $next;
            $doc->lock_version = $sequence;
            $doc->status_changed_at = now();
            $doc->submitted_at = now();
            $doc->save();
            // ERP V7 I04: exactly one pending Executive task, with canonical
            // EXECUTIVE/<chamber level> assignment; old rounds stay auditable.
            if (FundRequestV2ApprovalTask::query()->where('request_id', $doc->id)
                ->where('step_code', 'EXECUTIVE')->where('status', 'PENDING')->exists()) {
                throw new DomainException('Masih ada task Executive aktif pada pengajuan ini.');
            }
            $taskAssignment = \App\Domain\PurchasingV2\FundRequestV2V7I04ExecutiveTaskContract::assignment($doc);
            $round = (int) FundRequestV2ApprovalTask::query()->where('request_id', $doc->id)
                ->where('step_code', 'EXECUTIVE')->max('round_no') + 1;
            if ($round > 65535) throw new DomainException('Putaran approval Executive mencapai batas.');
            $task = new FundRequestV2ApprovalTask();
            $task->forceFill([
                'request_id' => $doc->id, 'step_code' => 'EXECUTIVE', 'round_no' => $round,
                'status' => 'PENDING', ...$taskAssignment,
            ]);
            $task->save();
            $this->event($doc, $sequence, 'SUBMIT', 'DRAFT', $next, $user, $key, $fingerprint,
                ['approval_task_id' => (string) $task->getKey()]);
            return $doc;
        }, 3);
        return $this->serialize($doc, true);
    }

    public function upload(User $user, string $slug, string $id, UploadedFile $file, array $payload): array
    {
        $this->assertEnabled();
        $key = $this->key((string) ($payload['idempotency_key'] ?? ''));
        $version = $this->version($payload['expected_version'] ?? null);
        $type = strtoupper(trim((string) ($payload['document_type'] ?? 'SUPPORT')));
        if (!in_array($type, ['QUOTATION', 'SUPPORT'], true)) throw new DomainException('Jenis dokumen tidak valid.');
        $mime = (string) $file->getMimeType();
        $extensions = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!isset($extensions[$mime]) || !$file->isValid() || $file->getSize() < 1
            || $file->getSize() > (int) config('purchasing_v2_i05.max_document_bytes', 10485760)) {
            throw new DomainException('Dokumen hanya PDF/JPG/PNG/WebP maksimal 10 MB.');
        }
        $sha = hash_file('sha256', $file->getRealPath());
        if (!is_string($sha)) throw new RuntimeException('Tidak dapat membaca file upload.');
        $fingerprint = hash('sha256', 'UPLOAD|' . $type . '|' . $sha);
        $storedPath = null;
        try {
            return DB::transaction(function () use ($user, $slug, $id, $key, $version, $file,
                $type, $mime, $extensions, $sha, $fingerprint, &$storedPath): array {
                $doc = $this->lockedOwner($user, $slug, $id, true);
                $existing = $this->previous($doc, $key, $fingerprint);
                if ($existing) return ['request' => $this->serialize($doc, false), 'document' =>
                    $this->documentById((string) ($existing->metadata['document_id'] ?? ''))];
                $this->assertDraftVersion($doc, $version);
                $storedPath = 'purchasing_v2/' . $doc->id . '/' . Str::ulid() . '.' . $extensions[$mime];
                $disk = Storage::disk('local');
                $result = $disk->put($storedPath, file_get_contents($file->getRealPath()));
                if ($result !== true) throw new RuntimeException('Gagal menyimpan dokumen privat.');
                $documentId = (string) Str::ulid();
                DB::table('pur_v2_request_attachments')->insert([
                    'id' => $documentId, 'request_id' => $doc->id, 'document_type' => $type,
                    'original_name' => substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255),
                    'mime_type' => $mime, 'storage_disk' => 'local', 'storage_path' => $storedPath,
                    'size_bytes' => $file->getSize(), 'sha256' => $sha,
                    'uploaded_by_user_id' => (string) $user->getKey(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $seq = (int) $doc->lock_version + 1;
                $doc->lock_version = $seq;
                $doc->save();
                $this->event($doc, $seq, 'UPLOAD_DOCUMENT', 'DRAFT', 'DRAFT', $user, $key, $fingerprint,
                    ['document_id' => $documentId, 'document_type' => $type, 'sha256' => $sha]);
                return ['request' => $this->serialize($doc, false), 'document' => $this->documentById($documentId)];
            }, 3);
        } catch (Throwable $exception) {
            // Compensate DB rollback: no public or orphaned blob exposed.
            if ($storedPath !== null) Storage::disk('local')->delete($storedPath);
            throw $exception;
        }
    }

    public function removeDocument(User $user, string $slug, string $id, string $documentId, array $payload): array
    {
        $this->assertEnabled();
        $key = $this->key((string) ($payload['idempotency_key'] ?? ''));
        $version = $this->version($payload['expected_version'] ?? null);
        $fingerprint = hash('sha256', 'DELETE_DOCUMENT|' . $id . '|' . $documentId);
        $toDelete = null;
        $doc = DB::transaction(function () use ($user, $slug, $id, $documentId, $key, $version, $fingerprint, &$toDelete): FundRequestV2 {
            $doc = $this->lockedOwner($user, $slug, $id, true);
            if ($this->previous($doc, $key, $fingerprint)) return $doc;
            $this->assertDraftVersion($doc, $version);
            $file = DB::table('pur_v2_request_attachments')
                ->where('request_id', $doc->id)->where('id', $documentId)->first();
            if (!$file) throw new DomainException('Dokumen tidak ditemukan pada draft ini.');
            $toDelete = (string) $file->storage_path;
            DB::table('pur_v2_request_attachments')->where('id', $documentId)->delete();
            $seq = (int) $doc->lock_version + 1;
            $doc->lock_version = $seq;
            $doc->save();
            $this->event($doc, $seq, 'DELETE_DOCUMENT', 'DRAFT', 'DRAFT', $user, $key, $fingerprint,
                ['document_id' => $documentId, 'sha256' => (string) $file->sha256]);
            return $doc;
        }, 3);
        if ($toDelete && str_starts_with($toDelete, 'purchasing_v2/' . $doc->id . '/')) {
            Storage::disk('local')->delete($toDelete);
        }
        return $this->serialize($doc, true);
    }

    public function show(User $user, string $slug, string $id): array
    {
        $this->assertEnabled();
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->assertOwner($user, $slug, $doc, false);
        return $this->serialize($doc, true);
    }

    public function mine(User $user, string $slug): array
    {
        $this->assertEnabled();
        $ctx = $this->launcher->resolve($user, $slug);
        $codes = array_column($ctx['companies'], 'code');
        $documents = FundRequestV2::query()
            ->where('requester_user_id', (string) $user->getKey())
            ->where('source_chamber', $ctx['source_chamber'])
            ->where('mode', 'PENGAJUAN')
            ->whereIn('company_code', $codes)
            ->orderByDesc('created_at')->limit(40)->get();
        $visible = [];
        foreach ($documents as $doc) {
            try {
                $this->matrix->assertCanView($doc, $user);
                $visible[] = $this->serialize($doc, false);
            } catch (AuthorizationException) { /* Revoked membership must not disclose record. */ }
        }
        return $visible;
    }

    public function document(User $user, string $slug, string $id, string $documentId): object
    {
        $this->assertEnabled();
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->assertOwner($user, $slug, $doc, false);
        $file = DB::table('pur_v2_request_attachments')
            ->where('request_id', $doc->id)->where('id', $documentId)->first();
        if (!$file || $file->storage_disk !== 'local'
            || !str_starts_with((string) $file->storage_path, 'purchasing_v2/' . $doc->id . '/')
            || !Storage::disk('local')->exists($file->storage_path)) {
            throw new DomainException('File dokumen tidak ditemukan.');
        }
        return $file;
    }

    public function pr(User $user, string $slug, string $id): FundRequestV2
    {
        $this->assertEnabled();
        $doc = FundRequestV2::query()->whereKey($id)->firstOrFail();
        $this->assertOwner($user, $slug, $doc, false);
        if ($doc->status === 'DRAFT') throw new DomainException('PR hanya tersedia setelah permohonan disubmit.');
        $doc->load(['items' => fn ($q) => $q->orderBy('line_no')]);
        return $doc;
    }

    private function assertScope(User $user, string $slug, array $data): array
    {
        $context = $this->launcher->resolve($user, $slug);
        $company = collect($context['companies'])->firstWhere('code', $data['company_code']);
        if (!$company || $company['can_create'] !== true) throw new AuthorizationException('PT tidak memiliki hak Create Pengajuan Dana.');
        if ($data['scope_type'] === 'OUTLET') {
            if ($context['source_chamber'] !== 'OPERASIONAL') throw new AuthorizationException('Hanya Operasional boleh memilih Outlet.');
            $outlet = collect($company['outlets'] ?? [])->first(fn ($o) => (string) $o['id'] === (string) $data['outlet_id']);
            if (!$outlet || $outlet['can_create'] !== true) throw new AuthorizationException('Outlet tidak terotorisasi.');
        }
        $this->matrix->assertCanCreate($user, $context['source_chamber'], $data['company_code'],
            $data['scope_type'], $data['outlet_id']);
        return $context;
    }

    private function assertOwner(User $user, string $slug, FundRequestV2 $doc, bool $requireCreate): void
    {
        $context = $this->launcher->resolve($user, $slug);
        if ((string) $doc->requester_user_id !== (string) $user->getKey()
            || $doc->source_chamber !== $context['source_chamber']
            || !in_array((string) $doc->company_code, array_column($context['companies'], 'code'), true)) {
            throw new AuthorizationException('Pengajuan tidak terotorisasi.');
        }
        $this->matrix->assertCanView($doc, $user);
        if ($requireCreate) {
            $this->matrix->assertCanCreate($user, $doc->source_chamber, $doc->company_code,
                $doc->scope_type, $doc->outlet_id);
        }
    }

    private function lockedOwner(User $user, string $slug, string $id, bool $requireCreate = true): FundRequestV2
    {
        $doc = FundRequestV2::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        $this->assertOwner($user, $slug, $doc, $requireCreate);
        return $doc;
    }

    private function assertDraftVersion(FundRequestV2 $doc, int $version): void
    {
        if ($doc->status !== 'DRAFT') throw new DomainException('Pengajuan tidak lagi berstatus DRAFT.');
        if ((int) $doc->lock_version !== $version) throw new DomainException('Versi draft berubah. Muat ulang sebelum melanjutkan.');
    }

    private function replayCreate(User $user, string $slug, FundRequestV2 $doc, string $fingerprint): array
    {
        $this->assertOwner($user, $slug, $doc, true);
        $snap = (array) $doc->context_snapshot;
        if (!hash_equals((string) ($snap['create_fingerprint'] ?? ''), $fingerprint)) {
            throw new DomainException('Create key sudah dipakai untuk payload yang berbeda.');
        }
        return $this->serialize($doc, true);
    }

    private function previous(FundRequestV2 $doc, string $key, string $fingerprint): ?FundRequestV2Event
    {
        $old = FundRequestV2Event::query()->where('request_id', $doc->id)->where('idempotency_key', $key)->first();
        if ($old && !hash_equals((string) $old->operation_fingerprint, $fingerprint)) {
            throw new DomainException('Idempotency key sudah digunakan untuk aksi berbeda.');
        }
        return $old;
    }

    private function replaceItems(FundRequestV2 $doc, array $items): void
    {
        FundRequestV2Item::query()->where('request_id', $doc->id)->delete();
        foreach ($items as $item) {
            $line = new FundRequestV2Item();
            $line->forceFill(['request_id' => $doc->id, ...$item, 'metadata' => []]);
            $line->save();
        }
    }

    private function event(FundRequestV2 $doc, int $sequence, string $action,
        string $from, string $to, User $actor, string $key, string $fingerprint, array $metadata): void
    {
        $event = new FundRequestV2Event();
        $event->forceFill([
            'request_id' => $doc->id, 'sequence_no' => $sequence,
            'action_code' => $action, 'from_status' => $from, 'to_status' => $to,
            'actor_user_id' => (string) $actor->getKey(),
            'actor_snapshot' => ['user_id' => (string) $actor->getKey(),
                'name' => (string) $doc->requester_name_snapshot, 'nisj' => (string) $doc->requester_nisj_snapshot],
            'idempotency_key' => $key, 'operation_fingerprint' => $fingerprint,
            'metadata' => $metadata, 'occurred_at' => now(),
        ]);
        $event->save();
    }

    private function serialize(FundRequestV2 $doc, bool $details): array
    {
        $result = [
            'id' => (string) $doc->id, 'request_number' => (string) $doc->request_number,
            'category_code' => (string) $doc->category_code, 'mode' => (string) $doc->mode,
            'status' => (string) $doc->status, 'lock_version' => (int) $doc->lock_version,
            'source_chamber' => (string) $doc->source_chamber, 'filter_chamber' => (string) $doc->filter_chamber,
            'approval_chamber' => (string) $doc->approval_chamber, 'scope_type' => (string) $doc->scope_type,
            'company_code' => (string) $doc->company_code, 'outlet_id' => $doc->outlet_id,
            'requester' => ['name' => (string) $doc->requester_name_snapshot, 'nisj' => (string) $doc->requester_nisj_snapshot],
            'submitted_at' => $doc->submitted_at?->toIso8601String(),
            'created_at' => $doc->created_at?->toIso8601String(),
        ];
        if ($details) {
            $items = FundRequestV2Item::query()->where('request_id', $doc->id)->orderBy('line_no')->get();
            $documents = DB::table('pur_v2_request_attachments')->where('request_id', $doc->id)->orderBy('created_at')->get();
            $result['items'] = $items->map(static fn ($line) => [
                'line_no' => (int) $line->line_no, 'item_name' => (string) $line->item_name,
                'qty' => (string) $line->qty, 'uom' => (string) $line->uom,
                'estimated_unit_price' => $line->estimated_unit_price === null ? null : (string) $line->estimated_unit_price,
                'estimated_total' => $line->estimated_total === null ? null : (string) $line->estimated_total,
                'notes' => (string) ($line->notes ?? ''),
            ])->all();
            $result['documents'] = $documents->map(static fn ($row) => [
                'id' => (string) $row->id, 'document_type' => (string) $row->document_type,
                'original_name' => (string) $row->original_name, 'mime_type' => (string) $row->mime_type,
                'size_bytes' => (int) $row->size_bytes,
            ])->all();
            $result['total_estimate'] = FundRequestV2Estimate::sum(array_values(array_filter(
                array_column($result['items'], 'estimated_total'), static fn ($v) => $v !== null
            )));
            $snap = (array) ($doc->context_snapshot ?? []);
            $result['request_note'] = (string) ($snap['request_note'] ?? '');
            $result['ga_ticket_reference'] = (string) ($snap['ga_ticket_reference'] ?? '');
            $result['needed_on'] = (string) ($snap['needed_on'] ?? '');
            $result['timeline'] = FundRequestV2Event::query()->where('request_id', $doc->id)
                ->orderBy('sequence_no')->get(['action_code','to_status','occurred_at'])
                ->map(static fn ($event) => ['action' => (string) $event->action_code,
                    'status' => (string) $event->to_status, 'at' => $event->occurred_at?->toIso8601String()])->all();
        }
        return $result;
    }

    private function documentById(string $id): ?array
    {
        $file = DB::table('pur_v2_request_attachments')->where('id', $id)->first();
        return $file ? ['id' => (string) $file->id, 'document_type' => (string) $file->document_type,
            'original_name' => (string) $file->original_name, 'size_bytes' => (int) $file->size_bytes] : null;
    }

    private function fingerprint(array $normalized): string
    {
        return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function key(string $key): string
    {
        if (preg_match('/^[A-Za-z0-9:_.-]{8,120}$/D', $key) !== 1) {
            throw new DomainException('Idempotency key 8–120 karakter wajib diisi.');
        }
        return $key;
    }

    private function version(mixed $value): int
    {
        if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
            throw new DomainException('Expected version wajib bilangan bulat non-negatif.');
        }
        return (int) $value;
    }

    private function assertEnabled(bool $submit = false): void
    {
        if (config('purchasing_v2_i05.drafts_enabled') !== true
            || ($submit && config('purchasing_v2_i05.submissions_enabled') !== true)) {
            throw new AuthorizationException('Form Pengajuan Dana belum diaktifkan.');
        }
    }
}
