<?php

// Independent second switch. The F15-A local writer must already be enabled.
// No domain GP is posted merely by installing this patch.
return [
    'petty_cash_enabled' => (bool) env('FINANCE_F15A_HF01_PETTY_CASH_ENABLED', false),
];
