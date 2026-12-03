<?php

declare(strict_types=1);

/**
 * ERP-FIX-V1-I11-P03: intentionally OFF until a reviewed staging canary.
 *
 * Example .env (ONLY after `erp-fix:i11-p03-preflight` and HTTP tests):
 * ERP_FIX_I11_P03_MODE=enforce
 * ERP_FIX_I11_P03_ROUTES="GET api/v1/example/route;POST api/v1/example/{id}"
 *
 * A route is identified by its Laravel route template, not the request URL.
 * No wildcard or implicit grant is supported.
 */
return [
    'mode' => env('ERP_FIX_I11_P03_MODE', 'off'),
    'route_signatures' => array_values(array_filter(array_map(
        static fn (string $value): string => trim($value),
        explode(';', (string) env('ERP_FIX_I11_P03_ROUTES', '')),
    ))),
];
