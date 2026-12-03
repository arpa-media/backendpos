<?php

declare(strict_types=1);

return [
    'enabled' => filter_var(env('PURCHASING_V2_I16_REIMBURSE_ENABLED',false),FILTER_VALIDATE_BOOLEAN),
    'max_upload_bytes' => 10*1024*1024,
    'queue_scan_limit' => 300,
    // No implicit GL write for bank transfer. Finance must reconcile/publish later.
    'auto_gl_posting' => false,
];
