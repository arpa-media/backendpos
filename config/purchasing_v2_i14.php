<?php
return [
    'final_approval_enabled'=>filter_var(env('PURCHASING_V2_I14_FINAL_ENABLED',false),FILTER_VALIDATE_BOOLEAN),
    // Explicit second gate: finance journal posting is NOT enabled by turning on final approval.
    'posting_enabled'=>filter_var(env('PURCHASING_V2_I14_GL_ENABLED',false),FILTER_VALIDATE_BOOLEAN),
    'queue_scan_limit'=>400,
];
