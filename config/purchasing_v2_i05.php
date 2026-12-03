<?php

/** I05 only. No activation of I02 generic transitions or Finance/PO/GR. */
return [
    'drafts_enabled' => env('PURCHASING_V2_I05_ENABLED', true),
    'submissions_enabled' => env('PURCHASING_V2_I05_SUBMIT_ENABLED', true),
    'max_document_bytes' => 10 * 1024 * 1024,
];
