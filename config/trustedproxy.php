<?php

declare(strict_types=1);

use App\Platform\Support\TrustedProxies;

/*
|--------------------------------------------------------------------------
| Trusted proxies
|--------------------------------------------------------------------------
|
| Which upstream hop may speak for the client with `X-Forwarded-*`.
|
| `bootstrap/app.php` used to say `trustProxies(at: '*')`, which is NOT "trust
| the whole chain". Laravel maps `*` to "trust the immediate peer"; Symfony then
| walks `X-Forwarded-For` from the right, discards trusted hops, and returns the
| first untrusted entry — which, when only the peer is trusted, is whatever the
| CALLER wrote. `$request->ip()` was therefore attacker-supplied, and it was the
| only variable component of the login, pairing and 2FA-challenge throttle keys
| and of `audit_events.actor_ip`.
|
| This file is the framework's own lazy hook: `TrustProxies` reads it at request
| time, when config exists. It cannot be set in `bootstrap/app.php`, whose
| middleware closure runs before the config repository is built.
|
| ## The deployment contract — a value the infrastructure team must supply
|
|   TRUSTED_PROXIES="10.0.0.0/8"          the LB's private range
|   TRUSTED_PROXIES="10.1.2.3,10.1.2.4"   an explicit pair
|   TRUSTED_PROXIES=REMOTE_ADDR           exactly the immediate peer
|   TRUSTED_PROXIES=none                  directly exposed (the default)
|
| ## Why the default trusts nothing
|
| It fails SAFE rather than convenient: `X-Forwarded-*` is ignored entirely and
| `ip()` becomes the socket peer, which nobody can forge.
|
| The cost, when the app really is behind a proxy and this is left unset, is
| that every client resolves to the proxy's address — per-IP throttles collapse
| into one shared bucket and `audit_events.actor_ip` records the proxy. That is
| a loss of GRANULARITY, never of safety, and it is loudly visible (every audit
| row carrying one address) rather than silent, unlike the previous behaviour
| which looked correct while being forgeable.
|
| The 2FA challenge no longer keys on the address at all, so the second factor
| does not depend on getting this right.
|
| Do not put a guessed CIDR here.
*/

return [
    'proxies' => TrustedProxies::resolve(env('TRUSTED_PROXIES', 'none')),
];
