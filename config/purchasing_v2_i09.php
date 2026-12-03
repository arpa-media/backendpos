<?php

declare(strict_types=1);

return [
    'release_enabled' => env('PURCHASING_V2_I09_RELEASE_ENABLED', true),
    'requester_readiness_enabled' => env('PURCHASING_V2_I09_REQUESTER_READINESS_ENABLED', true),
    'queue_scan_limit' => (int) env('PURCHASING_V2_I09_QUEUE_SCAN_LIMIT', 400),
    'proof_disk' => 'local', // private, never public; do not expose raw storage paths
    'max_proof_bytes' => 10485760,
    'gl_posting_enabled' => false,
];
