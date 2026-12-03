<?php
return [
    'surplus_enabled' => filter_var(env('PURCHASING_V2_I12_SURPLUS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'max_proof_bytes' => 10 * 1024 * 1024,
    'queue_scan_limit' => 400,
    'max_proof_attempts' => 10,
];
