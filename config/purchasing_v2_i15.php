<?php
return [
    'ga_enabled' => filter_var(env('PURCHASING_V2_I15_GA_ENABLED',false),FILTER_VALIDATE_BOOLEAN),
    'ga_delegated_realization_enabled' => filter_var(env('PURCHASING_V2_I15_DELEGATED_REALIZATION_ENABLED',false),FILTER_VALIDATE_BOOLEAN),
    // Asset posting is locked until capitalization COA has been signed off by Finance.
    'asset_gl_enabled'=>filter_var(env('PURCHASING_V2_I15_ASSET_GL_ENABLED',false),FILTER_VALIDATE_BOOLEAN),
    'queue_scan_limit'=>300,
];
