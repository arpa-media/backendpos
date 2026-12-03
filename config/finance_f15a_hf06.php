<?php

return [
    // Read-only HTTP readiness only; never an I15, GP, GL, or report writer switch.
    'local_http_audit_enabled' => filter_var(env('FINANCE_F15A_HF06_HTTP_AUDIT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
];
