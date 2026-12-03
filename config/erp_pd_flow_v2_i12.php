<?php

declare(strict_types=1);

return [
    // SAFE DEFAULT. Enable only after I06 accounting policy has written approval.
    'gp_draft_enabled'=>filter_var(env('ERP_PD_I12_GP_DRAFT_ENABLED',false),FILTER_VALIDATE_BOOLEAN),
    'accounting_model'=>strtoupper(trim((string)env('ERP_PD_I12_ACCOUNTING_MODEL','UNDECIDED'))),
    'policy_reference'=>trim((string)env('ERP_PD_I12_POLICY_REFERENCE','')),
];
