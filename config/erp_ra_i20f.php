<?php

declare(strict_types=1);

// Must remain OFF until independent per-PT accounting/UAT sign-off.
return [
    'post_enabled' => env('ERP_RA_I20F_POST_ENABLED', false) === true
        || in_array(strtolower((string) env('ERP_RA_I20F_POST_ENABLED', 'false')), ['1', 'true'], true),
    'post_companies' => strtoupper((string) env('ERP_RA_I20F_POST_COMPANIES', '')),
];
