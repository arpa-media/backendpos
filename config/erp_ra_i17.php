<?php

declare(strict_types=1);

return [
    // Independent kill-switch; OFF in fresh installs. Never controls GP/GL POST.
    'reader_pilot_enabled' => (bool) env('ERP_RA_I17_READER_PILOT_ENABLED', false),
    'reader_pilot_ttl_hours' => min(24, max(1, (int) env('ERP_RA_I17_PILOT_TTL_HOURS', 4))),
];
