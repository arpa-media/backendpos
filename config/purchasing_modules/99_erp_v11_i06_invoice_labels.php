<?php

// Display names only. Reuse the original module contract including permission keys.
$definitions = require __DIR__.'/07_invoice_ar_ap.php';
$modules = (array) ($definitions['modules'] ?? []);
foreach ($modules as &$module) {
    $isPayable = (string) ($module['key'] ?? '') === 'account-payables';
    $module['label'] = $isPayable ? 'Incoming Invoice' : 'Outgoing Invoice';
    $module['singular_label'] = $module['label'];
}
unset($module);
return ['modules' => $modules];
