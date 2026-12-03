<?php

// Dependency-free contract tests for V19-I05; can also run inside Laravel project.
namespace Illuminate\Support {
    class Str {
        public static function startsWith(string $haystack, string $needle): bool { return str_starts_with($haystack, $needle); }
    }
}
namespace Illuminate\Http {
    class UploadedFile {
        public function __construct(private string $name, private string $mime, private int $bytes) {}
        public function isValid(): bool { return true; }
        public function getMimeType(): string { return $this->mime; }
        public function getClientOriginalExtension(): string { return pathinfo($this->name, PATHINFO_EXTENSION); }
        public function getSize(): int { return $this->bytes; }
    }
}
namespace App\Http\Controllers { class Controller {} }
namespace {
    class FakeApp { public function bound(string $name): bool { return false; } }
    function app(): FakeApp { return new FakeApp(); }
    function config(string $name, mixed $default = null): mixed {
        return match ($name) { 'app.key' => 'v19-test-key', 'app.url' => 'http://localhost:8000', default => $default };
    }
    function t(bool $condition, string $description): void {
        if (! $condition) throw new \RuntimeException('FAIL: '.$description);
        echo "PASS: {$description}\n";
    }
    $root = dirname(__DIR__);
    require $root.'/app/Support/GeneralAffair/V19GaUploadPolicy.php';
    require $root.'/app/Services/GeneralAffair/GeneralAffairMediaUrlService.php';
    require $root.'/app/Http/Controllers/Api/V1/GeneralAffair/GeneralAffairMediaController.php';
    $policy = \App\Support\GeneralAffair\V19GaUploadPolicy::class;
    $file = static fn($name, $mime, $size) => new \Illuminate\Http\UploadedFile($name, $mime, $size);
    $valid = static function ($value, bool $video = true) use ($policy): bool {
        $failures=[];
        foreach ($policy::rules($video) as $rule) if ($rule instanceof \Closure) $rule('photos.0', $value, function ($m) use (&$failures) { $failures[]=$m; });
        return count($failures) === 0;
    };
    t($valid($file('photo.png', 'image/png', 1024)), 'Image PNG remains valid');
    t($valid($file('video.mp4', 'video/mp4', 20*1024*1024)), 'MP4 at 20 MB allowed');
    t($valid($file('video.webm', 'video/webm', 100)), 'WebM allowed');
    t(! $valid($file('video.mp4', 'video/mp4', 20*1024*1024+1)), 'Video over 20 MB rejected');
    t(! $valid($file('video.mp4', 'video/mp4', 1024), false), 'Video rejected in CCTV location/customer');
    t(! $valid($file('video.jpg', 'video/mp4', 1024)), 'Forged video extension rejected');
    t(! $valid($file('foo.mp4', 'image/png', 1024)), 'MIME/extension mismatch rejected');
    t(! $valid($file('huge.jpg', 'image/jpeg', 4*1024*1024+1)), 'Image over 4MB rejected');
    t(! $valid($file('evil.svg', 'image/svg+xml', 1024)), 'SVG rejected');
    $svc=new \App\Services\GeneralAffair\GeneralAffairMediaUrlService();
    $url=$svc->url('local', 'general-affair/cctv/A/supporting/clip.mp4');
    t(is_string($url) && str_contains($url, 'general-affair/media/'), 'Private media URL generated');
    $token=rawurldecode(basename($url));
    t(($svc->decode($token)['disk'] ?? '') === 'local', 'Signed private URL decodes');
    t($svc->url('public', 'general-affair/cctv/A/location/photo.jpg') !== null, 'Legacy public image URL preserved');
    t($svc->url('local', '../.env') === null, 'Traversal path blocked');
    $payload=rtrim(strtr(base64_encode(json_encode(['d'=>'local','p'=>'general-affair/cctv/A/supporting/a.mp4','e'=>0])), '+/', '-_'), '=');
    $sig=rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, 'v19-test-key', true)), '+/', '-_'), '=');
    try { $svc->decode($payload.'.'.$sig); throw new \RuntimeException('Expired token accepted'); }
    catch (\InvalidArgumentException) { echo "PASS: Expired private token rejected\n"; }
    $controller=\App\Http\Controllers\Api\V1\GeneralAffair\GeneralAffairMediaController::class;
    $ranges=['bytes=0-0'=>[0,0], 'bytes=0-99'=>[0,99], 'bytes=5-'=>[5,99], 'bytes=-10'=>[90,99], 'bytes=98-999'=>[98,99], 'bytes=100-'=>null, 'bytes=20-10'=>null, 'bytes=1-4,5-8'=>null];
    foreach ($ranges as $raw=>$expected) t($controller::parseRange($raw,100)===$expected, 'Range '.$raw);
    echo "V19-I05 PHP contract tests PASSED\n";
}
