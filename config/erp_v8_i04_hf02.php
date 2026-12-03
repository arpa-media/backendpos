<?php

return [
    // true (default): do NOT overwrite Executive direct Spatie grants on GET /auth/me.
    // false: restore legacy /auth/me full sync behavior without reverting code.
    'executive_me_read_only' => env('ERP_V8_EXECUTIVE_ME_READ_ONLY', true),
];
