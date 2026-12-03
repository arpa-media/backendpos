<?php

return [
    // Explicit operator opt-in only. No installer, migration or HTTP request enables this.
    'enabled' => (bool) env('FINANCE_F15A_LOCAL_ENABLED', false),
];
