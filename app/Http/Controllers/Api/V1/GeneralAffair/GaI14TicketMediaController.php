<?php

namespace App\Http\Controllers\Api\V1\GeneralAffair;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\GeneralAffair\TicketAttachment;
use App\Services\GeneralAffair\GaVideoV19I07Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** I14: media from the scoped REQUESTER, never manager Ticketing or arbitrary URLs. */
final class GaI14TicketMediaController extends Controller
{
    public function __construct(
        private readonly GaI13ChamberRequestController $gateway,
        private readonly GaVideoV19I07Service $videos,
    ) {}

    public function configuration(Request $request, string $chamber): JsonResponse
    {
        $this->gateway->meta($request, $chamber, 'ticketing');
        return ApiResponse::ok($this->videos->configuration());
    }

    public function index(Request $request, string $chamber, string $id): JsonResponse
    {
        $this->gateway->assertI14TicketScope($request, $chamber, $id);
        $photos = TicketAttachment::query()->where('ticket_id', $id)->where('kind', 'ISSUE')->pluck('id')->map('strval')->all();
        $videos = $this->videos->list('TICKET', $id);
        $videoIds = array_map(fn (array $row): string => (string) $row['id'], $videos);
        $notes = DB::table('ga_i14_ticket_media_notes')->where('ticket_id', $id)
            ->where(function ($q) use ($photos, $videoIds): void {
                $q->where(fn ($sub) => $sub->where('media_type', 'PHOTO')->whereIn('media_id', $photos))
                    ->orWhere(fn ($sub) => $sub->where('media_type', 'VIDEO')->whereIn('media_id', $videoIds));
            })->get(['media_type', 'media_id', 'description']);
        $lookup = [];
        foreach ($notes as $row) $lookup[(string) $row->media_type.':'.(string) $row->media_id] = (string) $row->description;
        foreach ($videos as &$row) $row['description'] = $lookup['VIDEO:'.(string) $row['id']] ?? '';
        unset($row);
        return ApiResponse::ok(['videos' => $videos, 'photo_descriptions' => collect($photos)->mapWithKeys(
            fn (string $photo) => [$photo => $lookup['PHOTO:'.$photo] ?? '']
        )->all(), 'config' => $this->videos->configuration()]);
    }

    /** Read-only notes for the existing GA management ticket detail; no upload permission granted. */
    public function managerNotes(Request $request, string $id): JsonResponse
    {
        \App\Models\GeneralAffair\Ticket::query()->findOrFail($id);
        $photos = DB::table('ga_ticket_attachments')->where('ticket_id', $id)->pluck('original_name', 'id');
        $videos = DB::table('ga_v19_videos')->where('module', 'TICKET')->where('ticket_id', $id)->pluck('original_name', 'id');
        $result = ['photos' => [], 'videos' => []];
        foreach (DB::table('ga_i14_ticket_media_notes')->where('ticket_id', $id)->get(['media_type','media_id','description']) as $row) {
            $name = (string) (($row->media_type === 'PHOTO' ? $photos : $videos)[$row->media_id] ?? '');
            if ($name === '') continue;
            $result[$row->media_type === 'PHOTO' ? 'photos' : 'videos'][] = [
                'id' => (string) $row->media_id, 'name' => $name, 'description' => (string) $row->description,
            ];
        }
        return ApiResponse::ok($result);
    }

    public function uploadVideo(Request $request, string $chamber, string $id): JsonResponse
    {
        $this->gateway->assertI14TicketScope($request, $chamber, $id, true, true);
        $max = max(1, (int) config('ga_v19_video.input_mb', 100));
        $data = $request->validate([
            'video' => ['required', 'file', 'mimes:mp4,mov,webm', 'max:'.($max * 1024)],
            'client_upload_id' => ['required', 'uuid'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);
        $video = $this->videos->upload('TICKET', $id, (string) $request->user()->id, (string) $data['client_upload_id'], $request->file('video'));
        // Idempotent if the same upload UUID was retried; store note only after a successful upload.
        $this->persistNote($id, 'VIDEO', (string) $video['id'], trim((string) ($data['description'] ?? '')), (string) $request->user()->id);
        $video['description'] = trim((string) ($data['description'] ?? ''));
        return ApiResponse::ok($video, 'Video diterima, diproses pada antrean ga-media.', 202);
    }

    public function retryVideo(Request $request, string $chamber, string $id, string $video): JsonResponse
    {
        $this->gateway->assertI14TicketScope($request, $chamber, $id, true);
        return ApiResponse::ok($this->videos->retry('TICKET', $id, $video), 'Kompresi video dijadwalkan ulang.', 202);
    }

    public function saveNote(Request $request, string $chamber, string $id): JsonResponse
    {
        $this->gateway->assertI14TicketScope($request, $chamber, $id, true);
        $data = $request->validate([
            'media_type' => ['required', Rule::in(['PHOTO', 'VIDEO'])],
            'media_id' => ['required', 'ulid'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);
        $type = (string) $data['media_type'];
        $mediaId = (string) $data['media_id'];
        if ($type === 'PHOTO') {
            $exists = TicketAttachment::query()->where('ticket_id', $id)->where('kind', 'ISSUE')->whereKey($mediaId)->exists();
        } else {
            $exists = DB::table('ga_v19_videos')->where('module', 'TICKET')->where('ticket_id', $id)->where('id', $mediaId)->exists();
        }
        if (! $exists) throw ValidationException::withMessages(['media_id' => ['Media tidak termasuk ticket ini.']]);
        $this->persistNote($id, $type, $mediaId, trim((string) ($data['description'] ?? '')), (string) $request->user()->id);
        return ApiResponse::ok(['media_type' => $type, 'media_id' => $mediaId, 'description' => trim((string) ($data['description'] ?? ''))]);
    }

    /** Invoked by I13 store inside its DB transaction, mapping notes to the returned photo IDs. */
    public function persistInitialPhotoNotes(Request $request, string $ticketId, array $issuePhotos): void
    {
        if (! $request->exists('issue_photo_descriptions')) return;
        $notes = $request->input('issue_photo_descriptions');
        if (! is_array($notes) || count($notes) > 5 || count($notes) !== count($issuePhotos)) {
            throw ValidationException::withMessages(['issue_photo_descriptions' => ['Keterangan harus sesuai urutan dan jumlah foto yang diunggah.']]);
        }
        foreach ($issuePhotos as $i => $row) {
            $id = (string) ($row['id'] ?? '');
            $note = trim((string) ($notes[$i] ?? ''));
            if ($id !== '' && $note !== '') {
                $this->persistNote($ticketId, 'PHOTO', $id, $note, (string) $request->user()->id);
            }
        }
    }

    private function persistNote(string $ticketId, string $type, string $mediaId, string $note, string $actorId): void
    {
        // Uses the database unique key to make repeated media writes race-safe.
        DB::table('ga_i14_ticket_media_notes')->upsert([[ 
            'id' => (string) Str::ulid(), 'ticket_id' => $ticketId,
            'media_type' => $type, 'media_id' => $mediaId, 'description' => $note,
            'created_by_user_id' => $actorId, 'updated_by_user_id' => $actorId,
            'created_at' => now(), 'updated_at' => now(),
        ]], ['media_type', 'media_id'], ['description', 'updated_by_user_id', 'updated_at']);
    }
}
