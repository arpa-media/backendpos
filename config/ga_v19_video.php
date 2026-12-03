<?php

return [
    // PHP upload_max_filesize/post_max_size and proxy body limit must also comply.
    'input_mb' => (int) env('GA_VIDEO_INPUT_MB', 100),
    'output_mb' => (int) env('GA_VIDEO_OUTPUT_MB', 20),
    'max_seconds' => (int) env('GA_VIDEO_MAX_SECONDS', 60),
    'max_per_record' => (int) env('GA_VIDEO_MAX_PER_RECORD', 5),
    'max_width' => (int) env('GA_VIDEO_MAX_WIDTH', 3840),
    'max_height' => (int) env('GA_VIDEO_MAX_HEIGHT', 2160),
    'ffmpeg' => (string) env('GA_FFMPEG_BIN', 'ffmpeg'),
    'ffprobe' => (string) env('GA_FFPROBE_BIN', 'ffprobe'),
    // Existing ERP POS reporting connection: DB retry_after=3600 and after_commit=true.
    // Dedicated queue name keeps video work separate from reporting jobs.
    'connection' => (string) env('GA_VIDEO_QUEUE_CONNECTION', 'reporting'),
    'queue' => (string) env('GA_VIDEO_QUEUE', 'ga-media'),
    'disk' => 'local',
    'prefix' => 'general-affair-v19/videos',
    'signed_minutes' => 10,
];
