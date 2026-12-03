<?php

declare(strict_types=1);

return [
    // OFF by default; enabled only after sign-off, backups, migrations and HTTP UAT.
    'consumer_cutover_enabled' => (bool) env('ERP_RA_I14B_CONSUMER_ENABLED', false),
];
