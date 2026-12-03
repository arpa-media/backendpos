<?php

namespace App\Http\Controllers\Api\V1\GeneralAffair;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Common\ApiResponse;
use App\Models\GeneralAffair\CctvRequest;
use App\Models\GeneralAffair\Ticket;
use App\Services\GeneralAffair\GaVideoV19I07Service;
use App\Services\GeneralAffair\TicketWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class GaVideoV19I07Controller extends Controller
{
    public function __construct(private readonly GaVideoV19I07Service $videos)
    {
    }

    public function ticketManagerList(Request $r, string $id): JsonResponse { return $this->listing($r, 'TICKET', $id, false); }
    public function ticketRequesterList(Request $r, string $id): JsonResponse { return $this->listing($r, 'TICKET', $id, true); }
    public function cctvManagerList(Request $r, string $id): JsonResponse { return $this->listing($r, 'CCTV', $id, false); }
    public function cctvRequesterList(Request $r, string $id): JsonResponse { return $this->listing($r, 'CCTV', $id, true); }
    public function ticketManagerUpload(Request $r, string $id): JsonResponse { return $this->upload($r, 'TICKET', $id, false); }
    public function ticketRequesterUpload(Request $r, string $id): JsonResponse { return $this->upload($r, 'TICKET', $id, true); }
    public function cctvManagerUpload(Request $r, string $id): JsonResponse { return $this->upload($r, 'CCTV', $id, false); }
    public function cctvRequesterUpload(Request $r, string $id): JsonResponse { return $this->upload($r, 'CCTV', $id, true); }
    public function ticketManagerRetry(Request $r, string $id, string $video): JsonResponse { return $this->retry($r, 'TICKET', $id, $video, false); }
    public function ticketRequesterRetry(Request $r, string $id, string $video): JsonResponse { return $this->retry($r, 'TICKET', $id, $video, true); }
    public function cctvManagerRetry(Request $r, string $id, string $video): JsonResponse { return $this->retry($r, 'CCTV', $id, $video, false); }
    public function cctvRequesterRetry(Request $r, string $id, string $video): JsonResponse { return $this->retry($r, 'CCTV', $id, $video, true); }

    public function configuration(Request $request): JsonResponse
    {
        return ApiResponse::ok($this->videos->configuration());
    }

    private function listing(Request $request, string $module, string $id, bool $requester): JsonResponse
    {
        $this->authorizeParent($request, $module, $id, $requester, false);
        return ApiResponse::ok(['items' => $this->videos->list($module, $id), 'config' => $this->videos->configuration()]);
    }

    private function upload(Request $request, string $module, string $id, bool $requester): JsonResponse
    {
        $this->authorizeParent($request, $module, $id, $requester, true);
        $max = max(1, (int) config('ga_v19_video.input_mb', 100));
        $data = $request->validate([
            'video' => ['required', 'file', 'mimes:mp4,mov,webm', 'max:'.($max * 1024)],
            'client_upload_id' => ['required', 'uuid'],
        ], [
            'video.max' => 'Batas video sebelum kompres adalah '.$max.' MB.',
            'video.mimes' => 'Format video yang didukung: MP4, MOV, WebM.',
        ]);
        return ApiResponse::ok(
            $this->videos->upload($module, $id, (string) $request->user()->id, (string) $data['client_upload_id'], $request->file('video')),
            'Video diterima; kompresi berlangsung di worker.', 202
        );
    }

    private function retry(Request $request, string $module, string $id, string $video, bool $requester): JsonResponse
    {
        $this->authorizeParent($request, $module, $id, $requester, true);
        return ApiResponse::ok($this->videos->retry($module, $id, $video), 'Video dijadwalkan diproses ulang.', 202);
    }

    private function authorizeParent(Request $request, string $module, string $id, bool $requester, bool $write): void
    {
        $userId = (string) $request->user()->id;
        if ($module === 'TICKET') {
            $query = Ticket::query();
            if ($requester) $query->where('requester_user_id', $userId);
            $ticket = $query->find($id);
            if (! $ticket) abort(404, 'Ticket tidak ditemukan.');
            if ($requester && $write) {
                $resume = app(TicketWorkflowService::class)->resumeStatus($ticket);
                $editable = (string) $ticket->status === 'PENINJAUAN'
                    || ((string) $ticket->status === 'PENDING' && $resume === 'PENINJAUAN');
                if (! $editable) throw ValidationException::withMessages(['video' => ['Pemohon hanya dapat menambah video selama Ticket masih dapat diedit.']]);
            }
            return;
        }
        $query = CctvRequest::query();
        if ($requester) $query->where('requester_user_id', $userId);
        $cctv = $query->find($id);
        if (! $cctv) abort(404, 'Request CCTV tidak ditemukan.');
        if ($requester && $write && (string) $cctv->status !== 'DIAJUKAN') {
            throw ValidationException::withMessages(['video' => ['Pemohon hanya dapat menambah video saat status CCTV Diajukan.']]);
        }
    }

    /**
     * Only ephemeral Laravel signed URLs minted after bearer authorization.
     * No user-supplied filesystem paths. Symfony BinaryFileResponse supports Range.
     */
    public function stream(string $video, string $variant): BinaryFileResponse
    {
        if (! in_array($variant, ['video', 'poster'], true)) abort(404);
        $row = DB::table('ga_v19_videos')->where('id', $video)->where('status', 'READY')->first();
        if (! $row) abort(404);
        $path = $variant === 'video' ? (string) $row->ready_path : (string) $row->poster_path;
        $prefix = trim((string) config('ga_v19_video.prefix', 'general-affair-v19/videos'), '/').'/'.$video.'/';
        if ($path === '' || ! str_starts_with($path, $prefix) || str_contains($path, '..') || str_contains($path, '\\')) abort(404);
        $disk = Storage::disk((string) config('ga_v19_video.disk', 'local'));
        if (! $disk->exists($path)) abort(404);
        return response()->file($disk->path($path), [
            'Content-Type' => $variant === 'video' ? 'video/mp4' : 'image/jpeg',
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, max-age=120, no-transform',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
