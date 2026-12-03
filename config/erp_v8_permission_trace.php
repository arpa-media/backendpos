<?php

return [
    // Disabled by default. Enable temporarily on a controlled environment.
    'enabled' => (bool) env('ERP_V8_PERMISSION_TRACE_ENABLED', false),
    'user_id' => (string) env('ERP_V8_PERMISSION_TRACE_USER', ''),
];
