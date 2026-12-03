<?php
return [
    'tax_enabled'=>filter_var(env('PURCHASING_V2_I13_TAX_ENABLED',false),FILTER_VALIDATE_BOOLEAN),
    'max_document_bytes'=>10*1024*1024,
    'queue_scan_limit'=>400,
];
