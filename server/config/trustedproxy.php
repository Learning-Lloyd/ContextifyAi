<?php

use Illuminate\Http\Request;

$trustedProxyAddresses = trim((string) env('TRUSTED_PROXIES', ''));

return [
    // Keep local requests on Laravel's default behavior unless deployment config opts in.
    // EthioDeploy documents '*' for its platform proxy; prefer exact IPs/CIDRs if provided.
    'proxies' => $trustedProxyAddresses === ''
        ? null
        : ($trustedProxyAddresses === '*'
            ? '*'
            : array_values(array_filter(array_map('trim', explode(',', $trustedProxyAddresses))))),

    // Accept only the standard forwarded headers used by Laravel/Symfony.
    'headers' => Request::HEADER_X_FORWARDED_FOR
        | Request::HEADER_X_FORWARDED_HOST
        | Request::HEADER_X_FORWARDED_PORT
        | Request::HEADER_X_FORWARDED_PROTO
        | Request::HEADER_X_FORWARDED_PREFIX,
];
