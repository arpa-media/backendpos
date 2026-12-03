<?php

// Default OFF. Only a local dummy database with the F15-A lane enabled may
// expose General Ledger period controls; no production writer switch.
return [
    'local_period_ui_enabled' => filter_var(
        env('FINANCE_F15A_HF08_LOCAL_PERIOD_UI_ENABLED', false), FILTER_VALIDATE_BOOLEAN
    ),
];
