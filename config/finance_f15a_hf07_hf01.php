<?php

// ONLY a disposable local pos_jaya pilot. Production and staging cannot arm it.
// This flag permits selected native I20B/C/D GP journals via the existing
// F03 atomic PT writer; it does not certify purchasing lifecycle or GL reports.
return [
    'i20_dummy_enabled' => filter_var(
        env('FINANCE_F15A_HF07_HF01_I20_DUMMY_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
];
