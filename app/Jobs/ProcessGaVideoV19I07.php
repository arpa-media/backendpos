<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Transcoding never runs in the HTTP request. Requires a real queue worker
 * with --timeout >= 620 and FFmpeg/FFprobe on that worker host.
 */
class ProcessGaVideoV19I07 implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;
    public int $tries = 2;
    public array $backoff = [20, 60];

    public function __construct(public readonly string $videoId)
    {
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('ga-v19-video:'.$this->videoId))->releaseAfter(30)->expireAfter(660)];
    }

    public function handle(): void
    {
        $table = DB::table('ga_v19_videos');
        $video = $table->where('id', $this->videoId)->first();
        if (! $video || ! in_array($video->status, ['QUEUED', 'PROCESSING'], true)) return;
        $changed = $table->where('id', $this->videoId)->whereIn('status', ['QUEUED', 'PROCESSING'])
            ->update(['status' => 'PROCESSING', 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
        if (! $changed) return;

        $disk = Storage::disk((string) config('ga_v19_video.disk', 'local'));
        $base = trim((string) config('ga_v19_video.prefix', 'general-affair-v19/videos'), '/').'/'.$this->videoId;
        $candidate = $base.'/ready.tmp.mp4';
        $ready = $base.'/ready.mp4';
        $poster = $base.'/thumbnail.jpg';

        try {
            if (! $video->source_path || ! $disk->exists((string) $video->source_path)) {
                throw new RuntimeException('SOURCE_MISSING|Sumber video tidak tersedia untuk kompresi ulang.');
            }
            $source = $disk->path((string) $video->source_path);
            $disk->makeDirectory($base);
            $probe = new Process([
                (string) config('ga_v19_video.ffprobe', 'ffprobe'), '-v', 'error',
                '-protocol_whitelist', 'file,pipe,data',
                '-show_entries', 'format=duration:stream=codec_type,width,height',
                '-of', 'json', $source,
            ]);
            $this->runProcess($probe, 30, 'PROBE_ERROR', 'Gagal membaca metadata video. Format mungkin tidak valid.');
            $info = json_decode($probe->getOutput(), true);
            $streams = collect((array) ($info['streams'] ?? []));
            $visual = $streams->first(fn ($row) => ($row['codec_type'] ?? '') === 'video');
            $duration = (float) ($info['format']['duration'] ?? 0);
            $width = (int) ($visual['width'] ?? 0);
            $height = (int) ($visual['height'] ?? 0);
            if (! $visual || $duration <= 0 || $duration > max(1, (int) config('ga_v19_video.max_seconds', 60))) {
                throw new RuntimeException('DURATION_LIMIT|Video wajib memiliki durasi antara 1 sampai '.(int) config('ga_v19_video.max_seconds', 60).' detik.');
            }
            if ($width < 16 || $height < 16
                || $width > (int) config('ga_v19_video.max_width', 3840)
                || $height > (int) config('ga_v19_video.max_height', 2160)) {
                throw new RuntimeException('DIMENSION_LIMIT|Resolusi video melebihi batas atau tidak valid.');
            }
            $table->where('id', $this->videoId)->update([
                'duration_seconds' => round($duration, 2),
                'video_width' => $width, 'video_height' => $height, 'updated_at' => now(),
            ]);

            $output = $disk->path($candidate);
            $disk->delete([$candidate, $ready, $poster]);
            $transcode = new Process([
                (string) config('ga_v19_video.ffmpeg', 'ffmpeg'),
                '-hide_banner', '-loglevel', 'error', '-nostdin', '-y',
                '-protocol_whitelist', 'file,pipe,data',
                '-i', $source, '-map', '0:v:0', '-map', '0:a:0?',
                '-vf', 'scale=1280:720:force_original_aspect_ratio=decrease:force_divisible_by=2',
                '-r', '30', '-c:v', 'libx264', '-preset', 'veryfast',
                '-crf', '29', '-maxrate', '1400k', '-bufsize', '2800k',
                '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '96k',
                '-movflags', '+faststart', $output,
            ]);
            $this->runProcess($transcode, 360, 'FFMPEG_ERROR', 'FFmpeg tidak dapat mengompres video.');

            if (! $disk->exists($candidate)) {
                throw new RuntimeException('TRANSCODE_EMPTY|Hasil kompresi tidak ditemukan.');
            }
            $bytes = (int) $disk->size($candidate);
            $maximum = max(1, (int) config('ga_v19_video.output_mb', 20)) * 1024 * 1024;
            if ($bytes < 1024 || $bytes > $maximum) {
                throw new RuntimeException('OUTPUT_LIMIT|Ukuran hasil kompresi melampaui batas '.(int) config('ga_v19_video.output_mb', 20).' MB. Gunakan video lebih pendek.');
            }

            $thumbnail = new Process([
                (string) config('ga_v19_video.ffmpeg', 'ffmpeg'),
                '-hide_banner', '-loglevel', 'error', '-nostdin', '-y',
                '-ss', (string) min(1, $duration / 2), '-i', $output,
                '-frames:v', '1', '-vf', 'scale=480:-2', '-q:v', '4', $disk->path($poster),
            ]);
            $this->runProcess($thumbnail, 45, 'THUMBNAIL_ERROR', 'Thumbnail gagal dibuat.');
            if (! $disk->exists($poster)) {
                throw new RuntimeException('THUMBNAIL_EMPTY|Thumbnail gagal dibuat.');
            }
            if (! $disk->move($candidate, $ready)) {
                throw new RuntimeException('STORAGE_ERROR|Hasil video tidak bisa dipindahkan ke penyimpanan.');
            }

            $table->where('id', $this->videoId)->update([
                'status' => 'READY', 'ready_path' => $ready, 'poster_path' => $poster,
                'ready_bytes' => $bytes, 'failure_code' => null, 'failure_message' => null,
                'processed_at' => now(), 'updated_at' => now(),
            ]);
            // Source is no longer necessary after successful compression.
            $disk->delete((string) $video->source_path);
        } catch (Throwable $exception) {
            $parts = explode('|', $exception->getMessage(), 2);
            $code = count($parts) === 2 ? $parts[0] : 'PROCESSING_ERROR';
            $message = count($parts) === 2 ? $parts[1] : 'Proses kompresi gagal. Periksa worker dan FFmpeg.';
            $table->where('id', $this->videoId)->where('status', 'PROCESSING')->update([
                'status' => 'FAILED', 'failure_code' => substr($code, 0, 64),
                'failure_message' => substr($message, 0, 500), 'updated_at' => now(),
            ]);
            $disk->delete([$candidate, $ready, $poster]);
        }
    }

    private function runProcess(Process $process, int $seconds, string $code, string $message): void
    {
        try {
            $process->setTimeout($seconds);
            $process->run();
            if ($process->isSuccessful()) return;
        } catch (Throwable) {
            // No raw stderr exposed to end users; may contain private FS paths.
        }
        throw new RuntimeException($code.'|'.$message);
    }
}
