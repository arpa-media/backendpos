<?php

return [
    // Always disabled by default; execute only against isolated loopback test/clone databases.
    'allow_execute' => (bool) env('PURCHASING_V2_I18_RESET_EXECUTION_ENABLED', false),
];
