<?php

/**
 * I06 approval endpoints only. Does not activate generic I02 transition writes,
 * PO creation, finance posting, GA review or reimburse workflows.
 */
return [
    'executive_decisions_enabled' => env('PURCHASING_V2_I06_EXECUTIVE_ENABLED', true),
    'requester_revision_enabled' => env('PURCHASING_V2_I06_REVISION_ENABLED', true),
    'queue_scan_limit' => 500,
];
