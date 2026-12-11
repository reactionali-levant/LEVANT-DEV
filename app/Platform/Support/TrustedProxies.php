<?php

declare(strict_types=1);

namespace App\Platform\Support;

/**
 * Turns the `TRUSTED_PROXIES` deployment contract into what Laravel wants.
 *
 * Lives in a class rather than inline in `bootstrap/app.php` so the parsing has
 * somewhere to be tested. The reasoning for the contract itself — and why the
 * default trusts nothing — is in `config/trustedproxy.php`.
 */
final class TrustedProxies
{
    /**
     * @return array<int,string>|string
     */
    public static function resolve(mixed $raw): array|string
    {
        if (! is_string($raw)) {
            // Only a string arrives from env; anything else is a misconfiguration
            // and must not be read as "trust something".
            return is_array($raw) && $raw !== [] ? array_values(array_filter(array_map(
                static fn (mixed $v): string => trim((string) $v),
                $raw,
            ))) : [];
        }

        $value = trim($raw);

        /*
         * Every spelling of "nothing" fails closed — as an empty ARRAY, never
         * `null`.
         *
         * `null` looks like the obvious answer and is the one value that does
         * not mean this. Laravel reads it as "nobody configured this" and then:
         *
         *     if (is_null($trustedIps) && (laravel_cloud()
         *         || str_ends_with($request->host(), '.on-forge.com')
         *         || str_ends_with($request->host(), '.on-vapor.com'))) {
         *         $trustedIps = '*';
         *     }
         *
         * `*` trusts the calling peer, which hands `X-Forwarded-For` back to the
         * caller — and `$request->host()` is the client's own `Host` header
         * unless `trustHosts()` is configured, which it is not here. So `null`
         * let any caller re-arm the exact wildcard trust this file removes, just
         * by naming a hostname.
         *
         * `[]` says the same thing unmistakably: `is_null([])` is false, so the
         * branch cannot fire, and `setTrustedProxies([], …)` trusts nothing.
         *
         * Falling through to the list parser instead would produce `['']`, which
         * Symfony reads as a trusted proxy named the empty string.
         */
        if ($value === '' || in_array(strtolower($value), ['none', 'null', 'false', '0'], true)) {
            return [];
        }

        // Deliberate opt-in to the old behaviour. Never a default.
        if ($value === '*' || $value === '**') {
            return $value;
        }

        $list = array_values(array_filter(array_map(trim(...), explode(',', $value)), static fn (string $v): bool => $v !== ''));

        // `[]` again rather than null — a value of `,,` is a typo, and a typo
        // must not resolve to "unconfigured" for the reason above.
        return $list;
    }
}
