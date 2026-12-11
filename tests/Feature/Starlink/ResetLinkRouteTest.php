<?php

declare(strict_types=1);

namespace Tests\Feature\Starlink;

use App\Modules\StarlinkHelper\Mailbox\MimeMessage;
use App\Modules\StarlinkHelper\Services\DTO\ResetLinkExtraction;
use App\Modules\StarlinkHelper\Services\DTO\ResetLinkResult;
use App\Modules\StarlinkHelper\Services\ResetLinkExtractor;
use App\Modules\StarlinkHelper\Services\ResetLinkRoute;
use Tests\TestCase;

/**
 * The two trusted reset-link shapes, and everything that must never become one.
 *
 * ## What production showed after the MIME fix
 *
 * The extractor started seeing URLs, and reported `reset_link_path_not_allowed`
 * over these three candidates:
 *
 *     starlink.com/api/notifications      <- the reset CTA
 *     starlink.com/support                <- footer
 *     x.com/Starlink                      <- footer
 *
 * So the reset call-to-action is no longer necessarily a direct
 * `/auth/set-password?code=…` URL: Starlink now sends a first-party
 * notification wrapper that carries its opaque state in the PATH.
 *
 * ## Why this could not be fixed by adding a path to the list
 *
 * The extractor had one path list and one required query key, applied to every
 * allowed path. Adding `/api/notifications` to the list would have moved the
 * wrapper from `reset_link_path_not_allowed` to `reset_link_invalid` — it has
 * no `code` parameter to find. The two shapes need different evidence, so they
 * are modelled as two routes rather than one rule with a wider list.
 */
final class ResetLinkRouteTest extends TestCase
{
    private const TOKEN  = '9f2c1e5a-7b44-4d31-9c0e-2ab8f6d31e07';
    private const OPAQUE = '01JQ8ZK4M7X2N9V6C3B5T8W1RD';

    private function extractor(): ResetLinkExtractor
    {
        return new ResetLinkExtractor(
            hosts: ['starlink.com', 'www.starlink.com'],
            routes: ResetLinkRoute::defaults(),
        );
    }

    private function extractFrom(string $fixture): ResetLinkExtraction
    {
        $path = base_path('tests/Fixtures/mailbox/'.$fixture);
        $this->assertFileExists($path);

        $message = MimeMessage::parse((string) file_get_contents($path));

        return $this->extractor()->extract($message->html(), $message->text());
    }

    // ---- the production shape ------------------------------------------------

    public function test_the_notification_wrapper_is_accepted(): void
    {
        $result = $this->extractFrom('reset-notification-wrapper.eml');

        $this->assertSame(
            'https://www.starlink.com/api/notifications/'.self::OPAQUE,
            $result->link,
        );
        $this->assertSame(ResetLinkResult::REASON_FOUND, $result->reason);
        $this->assertSame(ResetLinkRoute::NOTIFICATION_WRAPPER, $result->route);
    }

    public function test_only_the_wrapper_is_selected_from_the_three_production_families(): void
    {
        // The support and social links are in the same message and must stay
        // exactly as unselectable as they were before the wrapper existed.
        $result = $this->extractFrom('reset-notification-wrapper.eml');

        $this->assertStringNotContainsString('/support', (string) $result->link);
        $this->assertStringNotContainsString('x.com', (string) $result->link);
    }

    public function test_the_wrapper_is_returned_byte_for_byte(): void
    {
        /*
         * The opaque segment is Starlink's, not ours to normalise. No trailing
         * slash added, no case folded, no query dropped.
         */
        $url = 'https://www.starlink.com/api/notifications/'.self::OPAQUE.'?lang=en&src=email';

        $result = $this->extractor()->extract(null, "Reset here: {$url}");

        $this->assertSame($url, $result->link);
    }

    public function test_the_wrapper_does_not_need_a_code_parameter(): void
    {
        // The rule that a naive widening of the path list would have broken.
        $result = $this->extractFrom('reset-notification-wrapper.eml');

        $this->assertNotNull($result->link);
        $this->assertNull(
            parse_url((string) $result->link, PHP_URL_QUERY),
            'the production wrapper carries no query string at all',
        );
    }

    // ---- the direct shape is untouched ---------------------------------------

    public function test_the_direct_reset_url_still_succeeds(): void
    {
        $result = $this->extractFrom('reset-related-inline-logo.eml');

        $this->assertSame(
            'https://www.starlink.com/auth/set-password?code='.self::TOKEN.'&lang=en',
            $result->link,
        );
        $this->assertSame(ResetLinkRoute::DIRECT_RESET, $result->route);
    }

    public function test_a_direct_url_without_a_code_is_still_refused(): void
    {
        // Adding a second route must not have loosened the first one.
        $result = $this->extractFrom('reset-link-without-code.eml');

        $this->assertNull($result->link);
        $this->assertSame(ResetLinkResult::REASON_LINK_INVALID, $result->reason);
    }

    // ---- preference ----------------------------------------------------------

    public function test_the_direct_url_wins_when_both_shapes_are_present(): void
    {
        /*
         * Deterministic by ROUTE, not by position: in the fixture the wrapper
         * comes first, so a "first URL in the email" rule would pick it.
         *
         * The direct URL is preferred because it is the one whose evidence we
         * verify — host, path and a code we can see. The wrapper is trusted
         * structurally, on the strength of being first-party. When both are
         * offered, take the one that proves more.
         */
        $result = $this->extractFrom('reset-both-shapes.eml');

        $this->assertSame(
            'https://www.starlink.com/auth/set-password?code='.self::TOKEN,
            $result->link,
        );
        $this->assertSame(ResetLinkRoute::DIRECT_RESET, $result->route);
    }

    public function test_the_wrapper_wins_over_footer_links_when_no_direct_url_exists(): void
    {
        $result = $this->extractFrom('reset-notification-wrapper.eml');

        $this->assertSame(ResetLinkRoute::NOTIFICATION_WRAPPER, $result->route);
    }

    // ---- what must never become a reset link ---------------------------------

    public function test_a_bare_notification_path_carries_no_reset_state(): void
    {
        /*
         * `/api/notifications` with nothing after it identifies nothing, so
         * there is nothing for Starlink to resolve. Both the bare path and the
         * trailing-slash form are refused.
         */
        $result = $this->extractFrom('reset-notification-bare.eml');

        $this->assertNull($result->link);
        $this->assertSame(ResetLinkResult::REASON_LINK_INVALID, $result->reason);
    }

    public function test_the_support_link_is_still_refused(): void
    {
        $result = $this->extractor()->extract(null, 'https://www.starlink.com/support');

        $this->assertNull($result->link);
        $this->assertSame(ResetLinkResult::REASON_PATH_NOT_ALLOWED, $result->reason);
    }

    public function test_the_social_link_is_still_refused(): void
    {
        $result = $this->extractor()->extract(null, 'https://x.com/Starlink');

        $this->assertNull($result->link);
        $this->assertSame(ResetLinkResult::REASON_HOST_NOT_ALLOWED, $result->reason);
    }

    public function test_an_arbitrary_starlink_path_is_still_refused(): void
    {
        $result = $this->extractor()->extract(null, 'https://www.starlink.com/api/billing/invoices/42');

        $this->assertNull($result->link);
        $this->assertSame(ResetLinkResult::REASON_PATH_NOT_ALLOWED, $result->reason);
    }

    public function test_a_path_that_merely_starts_with_a_trusted_prefix_is_refused(): void
    {
        /*
         * `str_starts_with('/api/notifications')` accepts
         * `/api/notificationsX/…`, and `/auth/set-password-harvester?code=…`
         * accepts just as easily. A prefix is matched on segment boundaries.
         */
        $result = $this->extractFrom('reset-prefix-lookalike-paths.eml');

        $this->assertNull($result->link);
        $this->assertSame(ResetLinkResult::REASON_PATH_NOT_ALLOWED, $result->reason);
    }

    public function test_a_wrapper_on_a_lookalike_host_is_refused(): void
    {
        $result = $this->extractFrom('reset-notification-lookalike-host.eml');

        $this->assertNull($result->link);
        $this->assertSame(ResetLinkResult::REASON_HOST_NOT_ALLOWED, $result->reason);
    }

    public function test_an_insecure_wrapper_is_refused(): void
    {
        $result = $this->extractFrom('reset-notification-insecure.eml');

        $this->assertNull($result->link);
    }

    // ---- the wrapper is never resolved ---------------------------------------

    public function test_nothing_in_the_reset_path_fetches_the_link(): void
    {
        /*
         * The wrapper URL may be one-time and the GET may consume it. LEVANT
         * hands the operator the trusted first-party URL and lets the browser
         * follow Starlink's own redirect; it has no business seeing the final
         * reset token.
         */
        foreach ([
            'app/Modules/StarlinkHelper/Services/ResetLinkExtractor.php',
            'app/Modules/StarlinkHelper/Services/PasswordResetMailService.php',
            'app/Modules/StarlinkHelper/Http/Controllers/Api/ResetLinkController.php',
        ] as $file) {
            $source = (string) file_get_contents(base_path($file));

            foreach (['Http::', 'file_get_contents', 'curl_', 'get_headers', 'fopen('] as $needle) {
                $this->assertStringNotContainsString($needle, $source, "{$file} must not fetch a reset URL");
            }
        }
    }

    // ---- diagnostics ---------------------------------------------------------

    public function test_the_opaque_identifier_never_reaches_the_diagnostics(): void
    {
        $result = $this->extractFrom('reset-notification-bare.eml');

        foreach ($result->candidates as $candidate) {
            $this->assertStringNotContainsString(self::OPAQUE, $candidate);
        }
    }

    public function test_a_refused_wrapper_is_reported_as_its_safe_route_class(): void
    {
        // `starlink.com/api/notifications` is exactly what production logged,
        // and it is the redacted form — two path segments, never the opaque
        // one that follows.
        $result = $this->extractFrom('reset-notification-bare.eml');

        $this->assertContains('www.starlink.com/api/notifications', $result->candidates);
    }

    public function test_a_successful_wrapper_publishes_a_route_name_and_no_url(): void
    {
        $result = $this->extractFrom('reset-notification-wrapper.eml');

        $this->assertSame([], $result->candidates);
        $this->assertContains($result->route, [
            ResetLinkRoute::DIRECT_RESET,
            ResetLinkRoute::NOTIFICATION_WRAPPER,
        ], 'the route name is a fixed vocabulary, never free text');
    }
}
