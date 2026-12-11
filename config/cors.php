<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| CORS configuration
|--------------------------------------------------------------------------
|
| The Chrome extension calls the API from a chrome-extension://<id> origin.
| Set ALLOWED_ORIGINS in .env to a comma-separated list of allowed origins,
| e.g.:
|
|   ALLOWED_ORIGINS=chrome-extension://abcdefghijklmnop,https://dashboard.company.example
|
| Telegram webhooks do not require CORS (server-to-server).
*/

/**
 * The provider page origin the supplier extension's content script runs in.
 *
 * A content script's fetch carries the PAGE's origin, not the extension's, so a
 * capture from the Starlink billing page arrives as `Origin: https://starlink.com`
 * and CORS refuses it unless that exact origin is allowed. This is committed
 * rather than left to `ALLOWED_ORIGINS` because it is a property of the product
 * — the extension only ever runs there — and a deployment that forgets it gets
 * a supplier whose every capture fails in the browser with nothing in the server
 * log to explain why.
 *
 * Safe because `supports_credentials` is false: no cookie, no session and no
 * ambient authority is attached to a request from this origin, so what it buys
 * is the ability to make UNAUTHENTICATED calls and read the 401. The supplier's
 * bearer token is attached explicitly by the extension and lives in
 * `chrome.storage.local`, which no page script can reach.
 *
 * `https://www.starlink.com` is deliberately NOT here. The extension's manifest
 * matches it, so if the supplier's browser ever lands on the `www.` host their
 * captures will fail — that is a decision to make on evidence, not a second
 * origin to allow pre-emptively.
 */
$providerPageOrigins = ['https://starlink.com'];

return [
    // `api/*` covers /api/platform/pairing/exchange (the extension's only
    // cross-origin entry point) and /api/starlink/* once the extension is
    // paired and starts calling latest-code with the bearer token.
    'paths' => ['api/*'],
    'allowed_methods' => ['POST', 'GET', 'OPTIONS', 'DELETE'],
    // The committed provider origin, then whatever the deployment adds. Merged
    // rather than replaced, so an operator editing ALLOWED_ORIGINS can widen the
    // list and can never narrow it into breaking the supplier.
    'allowed_origins' => array_values(array_unique(array_merge(
        $providerPageOrigins,
        array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('ALLOWED_ORIGINS', '')),
        ))),
    ))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Authorization', 'Content-Type', 'Accept', 'X-Client-Source'],
    'exposed_headers' => [],
    'max_age' => 600,
    'supports_credentials' => false,
];
