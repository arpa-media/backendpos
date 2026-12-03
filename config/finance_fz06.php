<?php

return [
    // Batch cutover must be explicitly certified by the operator after all FZ ZIPs are deployed.
    // Nothing scans or creates drafts by default.
    'enabled' => (bool) env('ERP_FZ06_AUTOMATION_ENABLED', false),
    'cutover_at' => env('ERP_FZ06_CUTOVER_AT'),
];
