<?php

return [
    // OFF by default. Activate only after Finance Controller sign-off and negative HTTP UAT.
    'post_enabled' => (bool) env('ERP_RA_HF06B_POST_ENABLED', false),
    'post_companies' => (string) env('ERP_RA_HF06B_POST_COMPANIES', ''),
];
