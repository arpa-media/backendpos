<?php

return [
    // Explicit local-only opt-in. F15-A master gate and MySQL loopback pos_jaya
    // remain mandatory. Never enables production I11/I12 callbacks or writer.
    'sales_settlement_enabled' => filter_var(env('FINANCE_F15A_HF02_SALES_SETTLEMENT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
];
