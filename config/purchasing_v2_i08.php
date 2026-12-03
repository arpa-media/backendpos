<?php

declare(strict_types=1);

return [
    'finance_approver_enabled' => env('PURCHASING_V2_I08_FINANCE_APPROVER_ENABLED', true),
    'reviewer_rework_enabled' => env('PURCHASING_V2_I08_REVIEWER_REWORK_ENABLED', true),
    'queue_scan_limit' => (int) env('PURCHASING_V2_I08_QUEUE_SCAN_LIMIT', 400),
    'gl_posting_enabled' => false, // Intentionally reserved for controlled, reconciled I14 bridge.
    'treasury_disbursement_enabled' => false, // I09.
];
