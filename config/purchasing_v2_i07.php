<?php

declare(strict_types=1);

return [
    // Separate, narrowly scoped I07 kill switches. No PO/GL/transfer operations.
    'finance_review_enabled' => env('PURCHASING_V2_I07_FINANCE_REVIEW_ENABLED', true),
    'reviewer_reopen_enabled' => env('PURCHASING_V2_I07_REVIEWER_REOPEN_ENABLED', true),
    'queue_scan_limit' => (int) env('PURCHASING_V2_I07_QUEUE_SCAN_LIMIT', 500),
    'bank_only' => true,
];
