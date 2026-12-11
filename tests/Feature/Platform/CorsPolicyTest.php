<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Who may call `/api/*` from a browser, and with what.
 *
 * The supplier extension's content script runs inside the Starlink billing
 * page, so its calls to LEVANT carry the PAGE's origin —
 * `Origin: https://starlink.com` — not the extension's. Without that exact
 * origin allowed, every capture fails in the browser with nothing in the server
 * log to explain it, which is the worst shape a deployment error can take.
 *
 * It is committed in `config/cors.php` rather than left to `ALLOWED_ORIGINS`
 * because it is a property of the product: the extension only ever runs there.
 * These tests run with `ALLOWED_ORIGINS` unset, so they prove the committed
 * default stands on its own.
 *
 * The safety of allowing a third party's page origin rests entirely on
 * `supports_credentials` staying false — no cookie or session is attached, so
 * the origin buys the ability to make unauthenticated calls and read the 401.
 * That is asserted here rather than assumed, because flipping it is a one-word
 * edit whose consequence is invisible.
 */
final class CorsPolicyTest extends TestCase
{
    /** Any `api/*` path. The policy is per-origin, not per-route. */
    private const PROBE = '/api/starlink/provider-billing/entries';

    private const PROVIDER_ORIGIN = 'https://starlink.com';

    /**
     * The provider page origin is allowed, with no env configuration at all.
     *
     * This is also the CONTROL for the refusal test below: if `HandleCors` were
     * not running, no response would carry an allow-origin header and "an
     * arbitrary origin is refused" would pass while proving nothing.
     */
    public function test_the_provider_page_origin_is_allowed(): void
    {
        $response = $this->preflight(self::PROVIDER_ORIGIN);

        $response->assertSuccessful();
        $this->assertSame(
            self::PROVIDER_ORIGIN,
            $response->headers->get('Access-Control-Allow-Origin'),
        );
    }

    public function test_the_provider_origin_is_allowed_on_a_real_request_too(): void
    {
        // Not a preflight: the actual POST the extension makes. Unauthenticated
        // here, so the body is a 401 — the header is what is under test.
        $response = $this->postJson(self::PROBE, [], ['Origin' => self::PROVIDER_ORIGIN]);

        $this->assertSame(
            self::PROVIDER_ORIGIN,
            $response->headers->get('Access-Control-Allow-Origin'),
        );
    }

    /** @return list<array{0:string}> */
    public static function foreignOrigins(): array
    {
        return [
            ['https://evil.example'],
            ['http://starlink.com'],                  // wrong scheme
            ['https://starlink.com.evil.example'],    // suffix trick
            ['https://evil.example/starlink.com'],
            ['https://www.starlink.com'],             // deliberately not allowed
            ['null'],
        ];
    }

    #[DataProvider('foreignOrigins')]
    public function test_an_arbitrary_origin_is_refused(string $origin): void
    {
        $header = $this->preflight($origin)->headers->get('Access-Control-Allow-Origin');

        // Either no header at all, or one naming somebody else — never this
        // caller, and never `*`.
        $this->assertNotSame($origin, $header);
        $this->assertNotSame('*', $header);
    }

    /**
     * No wildcard, anywhere it could hide.
     *
     * `allowed_origins` is the obvious place; `allowed_origins_patterns` is the
     * one that gets forgotten, and a `.*` there is a wildcard wearing a regex.
     */
    public function test_no_wildcard_origin_is_configured(): void
    {
        $this->assertNotContains('*', config('cors.allowed_origins'));
        $this->assertSame([], config('cors.allowed_origins_patterns'));

        foreach (config('cors.allowed_origins') as $origin) {
            $this->assertMatchesRegularExpression(
                '#^(https://|chrome-extension://|http://localhost(:\d+)?$)#',
                (string) $origin,
                'every allowed origin must be an exact, explicit origin',
            );
        }
    }

    /**
     * Credentials stay off, in config and on the wire.
     *
     * This is what makes allowing a third party's page origin safe: no cookie,
     * no session, no ambient authority. The supplier's bearer token is attached
     * explicitly by the extension from `chrome.storage.local`, which no page
     * script can read.
     */
    public function test_credentials_are_not_supported(): void
    {
        $this->assertFalse(config('cors.supports_credentials'));

        $response = $this->preflight(self::PROVIDER_ORIGIN);

        $this->assertNull($response->headers->get('Access-Control-Allow-Credentials'));
    }

    /** The headers the extension actually sends must survive the preflight. */
    public function test_the_headers_the_extension_sends_are_allowed(): void
    {
        $response = $this->preflight(self::PROVIDER_ORIGIN, 'authorization, content-type, accept');

        $response->assertSuccessful();
        $allowed = mb_strtolower((string) $response->headers->get('Access-Control-Allow-Headers'));

        foreach (['authorization', 'content-type', 'accept'] as $header) {
            $this->assertStringContainsString($header, $allowed);
        }
    }

    private function preflight(string $origin, string $requestHeaders = 'authorization, content-type'): TestResponse
    {
        return $this->call('OPTIONS', self::PROBE, [], [], [], [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => $requestHeaders,
        ]);
    }
}
