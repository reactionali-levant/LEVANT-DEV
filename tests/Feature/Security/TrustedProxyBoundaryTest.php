<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Platform\Support\TrustedProxies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `X-Forwarded-For` must not be able to name the client.
 *
 * `bootstrap/app.php` said `trustProxies(at: '*')`, which reads like "trust
 * every hop" and is not: Laravel maps `*` to "trust the immediate peer", and
 * Symfony then walks the forwarded chain from the right, discards trusted hops
 * and returns the first untrusted entry — which, with only the peer trusted, is
 * the value the CALLER wrote. So `$request->ip()` was attacker-supplied while
 * looking entirely ordinary, and it was the only variable component of the
 * login, pairing and 2FA-challenge throttle keys.
 */
final class TrustedProxyBoundaryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The property that matters, end to end through a real route.
     *
     * `AuditLogger` stamps every row with `$request->ip()`, so a failed login
     * carrying a forged `X-Forwarded-For` is the shortest honest path to the
     * value the framework actually resolved — and it demonstrates the second
     * half of the finding at the same time, since a forensic record naming an
     * address the attacker chose is worse than one naming a proxy.
     */
    public function test_a_forwarded_for_header_cannot_choose_the_client_address(): void
    {
        $this->postJson('/api/platform/login', [
            'email' => 'nobody@example.test',
            'password' => 'wrong-on-purpose',
        ], ['X-Forwarded-For' => '203.0.113.55']);

        $ips = DB::table('audit_events')->pluck('actor_ip')->all();

        $this->assertNotEmpty($ips, 'the failed login wrote no audit row to inspect');
        $this->assertNotContains('203.0.113.55', $ips,
            'the caller named its own address; X-Forwarded-For is being trusted');
    }

    /**
     * A forged `Host` must not re-arm wildcard proxy trust.
     *
     * Laravel's `TrustProxies` reads:
     *
     *     $trustedIps = $this->proxies() ?: config('trustedproxy.proxies');
     *     if (is_null($trustedIps) && (laravel_cloud()
     *         || str_ends_with($request->host(), '.on-forge.com')
     *         || str_ends_with($request->host(), '.on-vapor.com'))) {
     *         $trustedIps = '*';
     *     }
     *
     * `null` is the framework's word for "nobody configured this", NOT for
     * "trust nothing" — and on that branch it upgrades to `*`, which trusts the
     * calling peer and hands `X-Forwarded-For` back to the caller. Because this
     * application never calls `trustHosts()`, `$request->host()` is the client's
     * own `Host` header, so any caller could ask for the old behaviour by name.
     *
     * That is why "nothing" resolves to an empty ARRAY: `is_null([])` is false,
     * so the branch cannot fire, and `setTrustedProxies([], …)` means the same
     * thing without being mistakable for an absent configuration.
     *
     * The URL is absolute deliberately. Passing `Host` in the headers array is
     * discarded by the test harness, which produces a test that passes for the
     * wrong reason — the exact failure this file exists to avoid.
     */
    public function test_a_forge_shaped_host_cannot_re_arm_wildcard_trust(): void
    {
        foreach (['x.on-forge.com', 'x.on-vapor.com'] as $host) {
            DB::table('audit_events')->delete();

            $this->post("http://{$host}/api/platform/login", [
                'email' => 'nobody@example.test',
                'password' => 'wrong-on-purpose',
            ], ['X-Forwarded-For' => '203.0.113.55', 'Accept' => 'application/json']);

            $ips = DB::table('audit_events')->pluck('actor_ip')->all();

            $this->assertNotEmpty($ips, "no audit row was written for host {$host}");
            $this->assertNotContains('203.0.113.55', $ips,
                "a {$host} Host header re-armed wildcard proxy trust");
        }
    }

    public function test_the_shipped_default_trusts_nothing(): void
    {
        /*
         * An empty ARRAY, and the distinction is the whole point.
         *
         * This assertion used to read `assertNull(...)`, which pinned the exact
         * value that armed the bypass above — `null` is Laravel's "nobody
         * configured this", and it upgrades to wildcard trust on a
         * `.on-forge.com` Host. A test can pin the wrong invariant just as
         * confidently as the right one.
         */
        $this->assertSame([], config('trustedproxy.proxies'));
    }

    #[DataProvider('nothingValues')]
    public function test_every_spelling_of_nothing_fails_closed(mixed $raw): void
    {
        /*
         * `''` is the one that matters. Splitting an empty string on `,` yields
         * `['']`, which Symfony accepts as a trusted proxy named the empty
         * string — a config typo becoming a trust decision.
         */
        $this->assertSame([], TrustedProxies::resolve($raw));
    }

    /** @return array<string,array{mixed}> */
    public static function nothingValues(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['   '],
            'none' => ['none'],
            'NONE' => ['NONE'],
            'null word' => ['null'],
            'false' => ['false'],
            'zero' => ['0'],
            'commas only' => [',,'],
            'actual null' => [null],
            'a number' => [8080],
            'empty array' => [[]],
        ];
    }

    public function test_a_real_contract_is_parsed_as_given(): void
    {
        // The control: a configured deployment must still work, or "trusts
        // nothing" would read as the rule working.
        $this->assertSame(['10.0.0.0/8'], TrustedProxies::resolve('10.0.0.0/8'));
        $this->assertSame(['10.1.2.3', '10.1.2.4'], TrustedProxies::resolve(' 10.1.2.3 , 10.1.2.4 '));
        $this->assertSame(['REMOTE_ADDR'], TrustedProxies::resolve('REMOTE_ADDR'));

        // Still reachable, but only by writing it deliberately.
        $this->assertSame('*', TrustedProxies::resolve('*'));
    }
}
