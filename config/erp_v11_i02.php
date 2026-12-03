<?php

return [
    // ERP-FIX-V1-I03: separation of duties is mandatory for EVERY role.
    // Retired compatibility flag remains false even if an old .env sets true.
    'admin_self_approval_enabled' => false,
];
