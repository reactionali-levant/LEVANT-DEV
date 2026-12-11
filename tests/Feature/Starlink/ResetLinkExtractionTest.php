<?php

declare(strict_types=1);

namespace Tests\Feature\Starlink;

use App\Modules\StarlinkHelper\Mailbox\MimeMessage;
use App\Modules\StarlinkHelper\Services\DTO\ResetLinkResult;
use App\Modules\StarlinkHelper\Services\ResetLinkExtractor;
use App\Modules\StarlinkHelper\Services\ResetLinkRoute;
use Tests\TestCase;

/**
 * The password-reset link, taken out of whole raw MIME messages.
 *
 * ## Why fixtures and not a regex over a prepared HTML string
 *
 * The reset feature was broken in production for a long time while every test
 * it had passed, because every test mocked `PasswordResetMailService` whole.
 * Nothing exercised the two steps the failure actually lived in: choosing a
 * body out of a MIME tree, and finding a URL inside it. A test that hands the
 * extractor a tidy HTML string cannot fail the way production failed — the
 * message never looks like that on the wire.
 *
 * So these run against complete messages, headers and boundaries and transfer
 * encodings included, in `tests/Fixtures/mailbox/`.
 *
 * ## The failure being pinned
 *
 * `reset-related-inline-logo.eml` is the production shape: `multipart/related`
 * wrapping the `multipart/alternative`, with the inline logo as the last
 * top-level part. The old reader took "the last top-level part" as the body,
 * so it decoded the PNG and searched a binary blob for a URL. It marked the
 * message read on the way — which is exactly what the mailbox showed — and
 * then reported that no reset email had arrived.
 */
final class ResetLinkExtractionTest extends TestCase
{
    private function raw(string $fixture): string
    {
        $path = base_path('tests/Fixtures/mailbox/'.$fixture);
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private function extractor(): ResetLinkExtractor
    {
        return new ResetLinkExtractor(
            hosts: ['starlink.com', 'www.starlink.com'],
            routes: ResetLinkRoute::defaults(),
        );
    }

    /** Parse a fixture and run the extractor over it, the way the service does. */
    private function extractFrom(string $fixture): \App\Modules\StarlinkHelper\Services\DTO\ResetLinkExtraction
    {
        $message = MimeMessage::parse($this->raw($fixture));

        return $this->extractor()->extract($message->html(), $message->text());
    }

    private const TOKEN = '9f2c1e5a-7b44-4d31-9c0e-2ab8f6d31e07';

    // ---- the production shape ------------------------------------------------

    public function test_the_related_message_with_an_inline_logo_yields_the_reset_link(): void
    {
        /*
         * The regression test for the outage. Under the old "last top-level
         * part" rule this message's body was a decoded PNG.
         */
        $result = $this->extractFrom('reset-related-inline-logo.eml');

        $this->assertSame(
            'https://www.starlink.com/auth/set-password?code='.self::TOKEN.'&lang=en',
            $result->link,
            'the reset link was not recovered from the production message shape',
        );
        $this->assertSame(ResetLinkResult::REASON_FOUND, $result->reason);
    }

    public function test_the_html_part_is_found_underneath_a_nested_multipart(): void
    {
        // The narrow statement of the same defect: the readable body is not a
        // top-level part at all, it is two levels down.
        $message = MimeMessage::parse($this->raw('reset-related-inline-logo.eml'));

        $this->assertNotNull($message->html());
        $this->assertStringContainsString('Set a new password', (string) $message->html());
        $this->assertNotNull($message->text());
    }

    public function test_the_inline_image_is_never_offered_as_the_body(): void
    {
        $message = MimeMessage::parse($this->raw('reset-related-inline-logo.eml'));

        // The PNG signature would be present if the image part had been picked.
        foreach ([$message->html(), $message->text()] as $body) {
            $this->assertStringNotContainsString("\x89PNG", (string) $body);
        }
    }

    // ---- transfer encodings --------------------------------------------------

    public function test_a_quoted_printable_url_split_across_a_soft_line_break_is_rejoined(): void
    {
        /*
         * A 6-digit verification code survives quoted-printable untouched,
         * which is why the code flow worked through this same plumbing. A
         * 70-character URL does not: the encoder breaks it with a trailing `=`
         * roughly every 76 characters, and `?code=` itself becomes `?code=3D`.
         */
        $result = $this->extractFrom('reset-alternative-qp.eml');

        $this->assertSame(
            'https://www.starlink.com/auth/set-password?code='.self::TOKEN.'&lang=en',
            $result->link,
        );
    }

    public function test_a_base64_html_body_is_decoded(): void
    {
        $result = $this->extractFrom('reset-html-base64.eml');

        $this->assertSame(
            'https://starlink.com/auth/set-password?code='.self::TOKEN.'&lang=en',
            $result->link,
        );
    }

    public function test_a_plaintext_only_message_yields_the_link(): void
    {
        $result = $this->extractFrom('reset-plaintext.eml');

        $this->assertSame(
            'https://www.starlink.com/auth/set-password?code='.self::TOKEN,
            $result->link,
        );
    }

    public function test_a_non_utf8_charset_does_not_corrupt_the_url(): void
    {
        $message = MimeMessage::parse($this->raw('reset-windows1256.eml'));
        $result  = $this->extractor()->extract($message->html(), $message->text());

        $this->assertSame(
            'https://www.starlink.com/auth/set-password?code='.self::TOKEN,
            $result->link,
        );
        // And the Arabic sentence beside it came through as UTF-8.
        $this->assertStringContainsString('كلمة مرور', (string) $message->text());
    }

    public function test_the_multipart_alternative_body_choice_prefers_a_readable_part(): void
    {
        $message = MimeMessage::parse($this->raw('reset-alternative-qp.eml'));

        $this->assertStringContainsString('<a href="https://', (string) $message->html());
        $this->assertStringContainsString('Set a new password: https://', (string) $message->text());
    }

    // ---- what the link must survive -----------------------------------------

    public function test_the_html_entity_in_the_query_string_is_decoded(): void
    {
        // `&amp;` in an href is not part of the URL. Left encoded, the link
        // opens on a page that reads `amp;lang` as a parameter name.
        $result = $this->extractFrom('reset-related-inline-logo.eml');

        $this->assertStringNotContainsString('&amp;', (string) $result->link);
        $this->assertStringContainsString('&lang=en', (string) $result->link);
    }

    public function test_the_full_query_string_is_preserved_exactly(): void
    {
        /*
         * The old pattern captured `code=[A-Za-z0-9_-]+` and stopped at the
         * first `&`, so any second parameter was silently dropped from a link
         * the operator then pasted into a browser.
         */
        $result = $this->extractFrom('reset-related-inline-logo.eml');

        $this->assertSame('code='.self::TOKEN.'&lang=en', parse_url((string) $result->link, PHP_URL_QUERY));
    }

    // ---- what must never come back ------------------------------------------

    public function test_privacy_support_and_unsubscribe_links_are_ignored(): void
    {
        $result = $this->extractFrom('reset-footer-links-only.eml');

        $this->assertNull($result->link);
        $this->assertSame(ResetLinkResult::REASON_PATH_NOT_ALLOWED, $result->reason);
    }

    public function test_a_tracking_pixel_host_is_not_treated_as_starlink(): void
    {
        $result = $this->extractFrom('reset-footer-links-only.eml');

        $this->assertNull($result->link);
        foreach ($result->candidates as $candidate) {
            $this->assertStringNotContainsString('o.gif', $candidate);
        }
    }

    public function test_a_lookalike_host_is_refused(): void
    {
        /*
         * `starlink.com.reset-mail.net` and `notstarlink.com` both pass a
         * suffix or substring test and neither is Starlink. The host is
         * compared whole.
         */
        $result = $this->extractFrom('reset-lookalike-host.eml');

        $this->assertNull($result->link);
        $this->assertSame(ResetLinkResult::REASON_HOST_NOT_ALLOWED, $result->reason);
    }

    public function test_the_right_host_with_the_wrong_path_is_refused_and_named(): void
    {
        /*
         * If Starlink moves the reset page this is the message the owner needs:
         * not "no email arrived", but "the email arrived and its link is
         * somewhere else now".
         */
        $result = $this->extractFrom('reset-wrong-path.eml');

        $this->assertNull($result->link);
        $this->assertSame(ResetLinkResult::REASON_PATH_NOT_ALLOWED, $result->reason);
        $this->assertContains('www.starlink.com/account/recover-password', $result->candidates);
    }

    public function test_an_allowed_link_without_a_code_is_not_returned(): void
    {
        $result = $this->extractFrom('reset-link-without-code.eml');

        $this->assertNull($result->link);
        $this->assertSame(ResetLinkResult::REASON_LINK_INVALID, $result->reason);
    }

    public function test_a_message_with_no_readable_text_is_named_unreadable(): void
    {
        $message = MimeMessage::parse($this->raw('reset-no-text-part.eml'));

        $this->assertNull($message->html());
        $this->assertNull($message->text());

        $result = $this->extractor()->extract($message->html(), $message->text());
        $this->assertSame(ResetLinkResult::REASON_BODY_UNREADABLE, $result->reason);
    }

    // ---- diagnostics that must not become a leak -----------------------------

    public function test_a_refused_candidate_never_carries_its_token_into_the_diagnostic(): void
    {
        /*
         * Redirect links put their token in the PATH, not the query, so
         * "strip the query string" is not enough on its own. Two path segments
         * is what a diagnosis needs (`/auth/set-password` stays whole) and one
         * more than that is somebody's credential.
         */
        $result = $this->extractFrom('reset-tracking-redirect.eml');

        $this->assertNull($result->link);
        $this->assertNotEmpty($result->candidates);
        foreach ($result->candidates as $candidate) {
            $this->assertStringNotContainsString('SECRETPATHTOKEN123456', $candidate);
        }
        $this->assertContains('click.starlink-mail.com/ls/click', $result->candidates);
    }

    public function test_a_successful_extraction_reports_no_candidates_at_all(): void
    {
        // Nothing to diagnose on success, and the one URL in hand is the
        // secret. It must not travel in the diagnostic field.
        $result = $this->extractFrom('reset-related-inline-logo.eml');

        $this->assertSame([], $result->candidates);
    }

    public function test_the_diagnostic_list_is_bounded(): void
    {
        $links = [];
        for ($i = 0; $i < 60; $i++) {
            $links[] = "https://host{$i}.example.test/a/b/c";
        }

        $result = $this->extractor()->extract(null, implode("\n", $links));

        $this->assertLessThanOrEqual(8, count($result->candidates));
    }

    // ---- the parser is fed untrusted input -----------------------------------

    public function test_a_message_with_no_body_at_all_does_not_explode(): void
    {
        $message = MimeMessage::parse("From: a@b.test\r\nSubject: x\r\n");

        $this->assertNull($message->html());
        $this->assertNull($message->text());
    }

    public function test_an_unterminated_boundary_does_not_explode(): void
    {
        $raw = "Content-Type: multipart/mixed; boundary=\"z\"\r\n\r\n--z\r\n"
            ."Content-Type: text/plain\r\n\r\nhello";

        $message = MimeMessage::parse($raw);

        $this->assertSame('hello', trim((string) $message->text()));
    }

    public function test_deep_nesting_is_bounded_rather_than_recursed_forever(): void
    {
        $raw = "Content-Type: multipart/mixed; boundary=\"b0\"\r\n\r\n";
        for ($i = 0; $i < 40; $i++) {
            $next = $i + 1;
            $raw .= "--b{$i}\r\nContent-Type: multipart/mixed; boundary=\"b{$next}\"\r\n\r\n";
        }

        $message = MimeMessage::parse($raw);

        $this->assertNull($message->html());
    }
}
