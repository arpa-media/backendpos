<?php

declare(strict_types=1);

return [
    // Read only. No actor, bank, approval or GL mutations from this module.
    'monitor_enabled' => (bool) env('PURCHASING_V2_I17_MONITOR_ENABLED', false),
    'max_page_size' => 40,
    'scan_limit' => 80, // Limit permission checks and query work per HTTP request.
    'max_date_span_days' => 366,
];
