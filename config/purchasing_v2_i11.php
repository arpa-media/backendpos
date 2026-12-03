<?php
return [
    // Defaults off until the migration and I11 role/UAT checks are complete.
    'shortfall_enabled' => filter_var(env('PURCHASING_V2_I11_SHORTFALL_ENABLED',false),FILTER_VALIDATE_BOOLEAN),
    'max_proof_bytes' => 10 * 1024 * 1024,
    'max_document_bytes' => 10 * 1024 * 1024,
    'queue_scan_limit' => 400,
];
