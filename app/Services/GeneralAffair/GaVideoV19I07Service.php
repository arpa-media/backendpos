<?php

namespace App\Services\GeneralAffair;

use App\Jobs\ProcessGaVideoV19I07;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Isolated video subsystem. Existing GA image tables/endpoints remain unchanged.
 * All caller authorization is performed by GaVideoV19I07Controller before access.
 */
class GaVideoV19I07Service
{
    private const TABLE = 'ga_v19_videos';

    public function configuration(): array
    {
        $queue = (string) config('ga_v19_video.connection', 'reporting');
        $driver = (string) config('queue.connections.'.$queue.'.driver', '');
        $retryAfter = (int) config('queue.connections.'.$queue.'.retry_after', 0);
        $ffmpegPath = (string) config('ga_v19_video.ffmpeg', 'ffmpeg');
        $ffprobePath = (string) config('ga_v19_video.ffprobe', 'ffprobe');
        // Video panel polls while waiting. Avoid two process spawns per poll.
        try {
            [$ffmpeg, $ffprobe] = Cache::remember(
                'ga_v19_video_binary_ready_'.sha1($ffmpegPath.'|'.$ffprobePath),
                now()->addMinutes(5),
                fn () => [$this->binaryWorks($ffmpegPath), $this->binaryWorks($ffprobePath)]
            );
        } catch (Throwable) {
            $ffmpeg = $this->binaryWorks($ffmpegPath);
            $ffprobe = $this->binaryWorks($ffprobePath);
        }
        $queueSafe = in_array($driver, ['database', 'redis', 'beanstalkd', 'sqs'], true)
            && ($retryAfter === 0 || $retryAfter > 660);
        $ready = $queueSafe && $ffmpeg && $ffprobe;

        return [
            'ready' => $ready,
            'input_mb' => $this->positive('input_mb', 100),
            'output_mb' => $this->positive('output_mb', 20),
            'max_seconds' => $this->positive('max_seconds', 60),
            'queue_connection' => $queue,
            'queue_driver' => $driver,
            'retry_after' => $retryAfter,
            'queue_name' => (string) config('ga_v19_video.queue', 'ga-media'),
            'ffmpeg_available' => $ffmpeg,
            'ffprobe_available' => $ffprobe,
            'message' => $ready
                ? 'Transcode video berjalan di worker background; periksa status sampai READY.'
                : 'Upload video belum aktif: koneksi queue asinkron dengan retry_after >660 detik, FFmpeg dan FFprobe wajib siap.',
        ];
    }

    public function list(string $module, string $parentId): array
    {
        $column = $module === 'TICKET' ? 'ticket_id' : 'cctv_request_id';
        // Repair interrupted uploads or killed workers; affected rows become
        // explicitly retryable instead of being stuck PROCESSING indefinitely.
        foreach ([['UPLOADING', 15], ['PROCESSING', 30], ['QUEUED', 120]] as [$status, $minutes]) {
            DB::table(self::TABLE)->where('module', $module)->where($column, $parentId)
                ->where('status', $status)->where('updated_at', '<', now()->subMinutes($minutes))
                ->update(['status' => 'FAILED', 'failure_code' => 'STALE_'.$status,
                    'failure_message' => 'Proses berhenti/terlalu lama; coba Retry atau unggah ulang.',
                    'updated_at' => now()]);
        }
        return DB::table(self::TABLE)->where('module', $module)->where($column, $parentId)
            ->orderByDesc('created_at')->limit(100)->get()
            ->map(fn ($row) => $this->serialize($row))->all();
    }

    public function upload(string $module, string $parentId, string $actorId, string $clientId, UploadedFile $file): array
    {
        $config = $this->configuration();
        if (! $config['ready']) {
            throw ValidationException::withMessages(['video' => [$config['message']]]);
        }
        $realPath = $file->getRealPath();
        if (! is_string($realPath) || ! is_file($realPath)) {
            throw ValidationException::withMessages(['video' => ['Video sementara tidak ditemukan. Silakan pilih file lagi.']]);
        }
        $hash = hash_file('sha256', $realPath);
        $existing = DB::table(self::TABLE)->where('uploaded_by_user_id', $actorId)
            ->where('client_upload_id', $clientId)->first();
        if ($existing) return $this->duplicateResponse($existing, $module, $parentId, $hash);

        $parentColumn = $module === 'TICKET' ? 'ticket_id' : 'cctv_request_id';
        $parentVideos = DB::table(self::TABLE)->where('module', $module)->where($parentColumn, $parentId);
        if ((clone $parentVideos)->where('status', '!=', 'FAILED')->count()
            >= max(1, (int) config('ga_v19_video.max_per_record', 5))) {
            throw ValidationException::withMessages(['video' => ['Maksimal '.(int) config('ga_v19_video.max_per_record', 5).' video aktif pada satu ticket/request.']]);
        }
        if ($parentVideos->count() >= 30) {
            throw ValidationException::withMessages(['video' => ['Riwayat percobaan video pada record ini telah mencapai batas. Hubungi admin GA.']]);
        }

        $id = (string) Str::ulid();
        $column = $module === 'TICKET' ? 'ticket_id' : 'cctv_request_id';
        $now = now();
        try {
            DB::table(self::TABLE)->insert([
                'id' => $id, 'module' => $module, $column => $parentId,
                'uploaded_by_user_id' => $actorId, 'client_upload_id' => $clientId,
                'original_name' => Str::limit(basename($file->getClientOriginalName()), 240, ''),
                'source_mime' => (string) $file->getMimeType(),
                'source_bytes' => (int) $file->getSize(),
                'sha256' => $hash, 'status' => 'UPLOADING',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $exception) {
            $existing = DB::table(self::TABLE)->where('uploaded_by_user_id', $actorId)
                ->where('client_upload_id', $clientId)->first();
            if ($existing) return $this->duplicateResponse($existing, $module, $parentId, $hash);
            throw $exception;
        }

        $disk = Storage::disk((string) config('ga_v19_video.disk', 'local'));
        $prefix = trim((string) config('ga_v19_video.prefix', 'general-affair-v19/videos'), '/');
        $ext = match (strtolower((string) $file->extension())) {
            'mov', 'qt' => 'mov', 'webm' => 'webm', default => 'mp4',
        };
        $folder = $prefix.'/'.$id;
        $path = $folder.'/source.'.$ext;
        try {
            if (! $disk->putFileAs($folder, $file, 'source.'.$ext)) {
                throw new \RuntimeException('Storage gagal menyimpan video.');
            }
            DB::table(self::TABLE)->where('id', $id)->update([
                'source_path' => $path, 'status' => 'QUEUED', 'updated_at' => now(),
            ]);
            ProcessGaVideoV19I07::dispatch($id)
                ->onConnection((string) config('ga_v19_video.connection', 'reporting'))
                ->onQueue((string) config('ga_v19_video.queue', 'ga-media'));
        } catch (Throwable $exception) {
            $disk->delete($path);
            DB::table(self::TABLE)->where('id', $id)->update([
                'status' => 'FAILED', 'failure_code' => 'UPLOAD_ERROR',
                'failure_message' => 'Upload gagal diselesaikan; silakan unggah ulang menggunakan ID baru.',
                'updated_at' => now(),
            ]);
            throw $exception;
        }
        return $this->serialize(DB::table(self::TABLE)->where('id', $id)->first());
    }

    public function retry(string $module, string $parentId, string $id): array
    {
        $column = $module === 'TICKET' ? 'ticket_id' : 'cctv_request_id';
        $row = DB::table(self::TABLE)->where('id', $id)->where('module', $module)
            ->where($column, $parentId)->first();
        if (! $row) abort(404, 'Video tidak ditemukan.');
        if ($row->status !== 'FAILED') {
            throw ValidationException::withMessages(['video' => ['Retry hanya tersedia untuk video berstatus FAILED.']]);
        }
        if ((int) $row->attempts >= 5) {
            throw ValidationException::withMessages(['video' => ['Batas retry tercapai. Unggah video baru.']]);
        }
        if (! $row->source_path || ! Storage::disk((string) config('ga_v19_video.disk', 'local'))->exists($row->source_path)) {
            throw ValidationException::withMessages(['video' => ['File sumber tidak tersedia. Unggah video baru.']]);
        }
        if (! $this->configuration()['ready']) {
            throw ValidationException::withMessages(['video' => ['Worker/FFmpeg belum siap. Periksa konfigurasi server.']]);
        }
        $changed = DB::table(self::TABLE)->where('id', $id)->where('status', 'FAILED')
            ->update(['status' => 'QUEUED', 'failure_code' => null, 'failure_message' => null, 'updated_at' => now()]);
        if ($changed) ProcessGaVideoV19I07::dispatch($id)
            ->onConnection((string) config('ga_v19_video.connection', 'reporting'))
            ->onQueue((string) config('ga_v19_video.queue', 'ga-media'));
        return $this->serialize(DB::table(self::TABLE)->where('id', $id)->first());
    }

    public function serialize(object $row): array
    {
        $ready = $row->status === 'READY';
        $params = ['video' => (string) $row->id];
        $ttl = now()->addMinutes(max(1, (int) config('ga_v19_video.signed_minutes', 10)));
        return [
            'id' => (string) $row->id,
            'name' => (string) $row->original_name,
            'status' => (string) $row->status,
            'source_bytes' => (int) $row->source_bytes,
            'ready_bytes' => $row->ready_bytes === null ? null : (int) $row->ready_bytes,
            'duration_seconds' => $row->duration_seconds === null ? null : (float) $row->duration_seconds,
            'width' => $row->video_width === null ? null : (int) $row->video_width,
            'height' => $row->video_height === null ? null : (int) $row->video_height,
            'failure_code' => $row->failure_code,
            'failure_message' => $row->failure_message,
            'created_at' => $row->created_at,
            'stream_url' => $ready ? URL::temporarySignedRoute('ga.v19.video.stream', $ttl, $params + ['variant' => 'video']) : null,
            'poster_url' => $ready && $row->poster_path
                ? URL::temporarySignedRoute('ga.v19.video.stream', $ttl, $params + ['variant' => 'poster']) : null,
        ];
    }

    private function duplicateResponse(object $existing, string $module, string $parentId, string $hash): array
    {
        $column = $module === 'TICKET' ? 'ticket_id' : 'cctv_request_id';
        if ((string) $existing->module !== $module
            || (string) $existing->{$column} !== $parentId
            || ! hash_equals((string) $existing->sha256, $hash)) {
            throw ValidationException::withMessages(['client_upload_id' => [
                'ID unggahan sudah dipakai untuk video/record berbeda. Buat ID baru untuk file lain.',
            ]]);
        }
        if ($existing->status === 'FAILED' && ! $existing->source_path) {
            throw ValidationException::withMessages(['client_upload_id' => [
                'Upload sebelumnya terputus sebelum file sumber tersimpan. Pilih file kembali agar UUID unggahan baru dibuat.',
            ]]);
        }
        return $this->serialize($existing);
    }

    private function binaryWorks(string $executable): bool
    {
        if ($executable === '') return false;
        try {
            $process = new Process([$executable, '-version']);
            $process->setTimeout(4);
            $process->run();
            return $process->isSuccessful();
        } catch (Throwable) {
            return false;
        }
    }

    private function positive(string $key, int $default): int
    {
        return max(1, (int) config('ga_v19_video.'.$key, $default));
    }
}
