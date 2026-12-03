<?php

return [
    // Local-only read-only HTTP diagnosis; CLI works without this flag.
    // Never changes an active writer, accounting report or callback.
    'http_readiness_enabled' => filter_var(
        env('FINANCE_F15A_HF07_HTTP_READINESS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
];
