<?php

/**
 * ERP Purchasing V2 foundation. I01 does not register new routes or alter
 * existing Fund Request / Finance / General Affair workflows.
 *
 * Keep disabled until later iterations have migrations, permissions,
 * server-side scope guards, release/settlement and regression tests.
 */
return [
    'version' => 'I01',
    'enabled' => false,
    'feature_key' => 'ERP_PURCHASING_V2',
    'legacy_api_compatibility' => true,
    'allow_legacy_android_pos' => true,
    'writes_enabled' => false,
];
