<?php

return [
    // OFF by default. Requires F15-A master flag and APP_ENV=local on
    // loopback MySQL pos_jaya; never a production GP/GL cutover.
    'payroll_purchasing_enabled' => filter_var(
        env('FINANCE_F15A_HF03_PAYROLL_PURCHASING_ENABLED', false), FILTER_VALIDATE_BOOLEAN
    ),
];
