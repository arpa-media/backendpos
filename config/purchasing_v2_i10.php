<?php

declare(strict_types=1);

return [
    'realization_enabled'=>env('PURCHASING_V2_I10_REALIZATION_ENABLED', true),
    'max_document_bytes'=>10485760,
    'storage_disk'=>'local',
    'finance_gl_posting_enabled'=>false,
    'settlement_enabled'=>false,
];
