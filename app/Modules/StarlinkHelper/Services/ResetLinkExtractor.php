<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services;

use App\Modules\StarlinkHelper\Services\DTO\ResetLinkExtraction;
use App\Modules\StarlinkHelper\Services\DTO\ResetLinkResult;

/**
 * Pulls the password-reset URL out of a decoded message body.
 *
 * ## What replaced the old matcher, and why
 *
 * There used to be one regex:
 *
 *     #https://(?:www\.)?starlink\.com/auth/set-password\?code=[A-Za-z0-9_\-]+#i
 *
 * run over `strip_tags($body)` and then over the raw body. It had four
 * problems, and each of them looked identical from the outside — a timeout.
 *
 *   1. It matched inside undecoded quoted-printable, so `?code=` read as
 *      `?code=3D` and the captured token was corrupt. A soft line break
 *      through the middle of the URL made it fail outright.
 *   2. It stopped at the first `&`, so a link with a second parameter was
 *      handed to the operator with the rest of its query string missing.
 *   3. `&amp;` in an href stayed encoded.
 *   4. Failing to match said nothing. "No reset email arrived" and "the reset
 *      page moved to a different path" were the same answer.
 *
 * So candidates are collected first and judged second. That ordering is what
 * makes {@see ResetLinkResult::REASON_PATH_NOT_ALLOWED} expressible at all,
 * and that reason is the one that will identify it in minutes if Starlink ever
 * changes the URL again.
 *
 * ## The allow-list is not a formality
 *
 * The mailbox is a real mailbox and anybody can send mail to it. A link is
 * returned only when its host is one of ours WHOLE — not by suffix, which
 * `starlink.com.reset-mail.net` passes — its path is one we expect, and it
 * actually carries a code. There is no "any URL in the email" fallback, and
 * adding one would turn a phishing email into a password reset the operator
 * clicks.
 *
 * Only `<a href>` values and visible text are harvested. `src` is not: an
 * image URL is never a reset link, and every branded email carries a tracking
 * pixel that would otherwise show up in every diagnostic.
 */
final class ResetLinkExtractor
{
    /** Enough to see the pattern, few enough to stay a log line. */
    private const MAX_CANDIDATES_REPORTED = 8;

    /** A body is scanned, not mined. */
    private const MAX_URLS_SCANNED = 200;

    /**
     * `/auth/set-password` is two segments, so a moved reset page is still
     * legible in a diagnostic. A third segment is where redirect services put
     * the token, so a third segment is not kept.
     */
    private const PATH_SEGMENTS_REPORTED = 2;

    private const MAX_SEGMENT_LENGTH = 24;

    /**
     * @param  list<string>  $hosts   matched whole, lowercased
     * @param  list<ResetLinkRoute>  $routes  in preference order
     */
    public function __construct(
        private readonly array $hosts,
        private readonly array $routes,
    ) {}

    public function extract(?string $html, ?string $text): ResetLinkExtraction
    {
        $urls = $this->candidateUrls($html, $text);

        if ($urls === null) {
            return new ResetLinkExtraction(null, ResetLinkResult::REASON_BODY_UNREADABLE);
        }
        if ($urls === []) {
            return new ResetLinkExtraction(null, ResetLinkResult::REASON_LINK_NOT_FOUND);
        }

        /*
         * Two passes, because selection is by ROUTE and not by position.
         *
         * The first pass keeps every URL that clears the origin gate — https,
         * and a host matched whole. The second walks the routes in preference
         * order, so a direct reset URL wins over a wrapper even when the
         * wrapper appears first in the message. Picking whichever trusted URL
         * happened to come first would make the answer depend on Starlink's
         * email layout.
         */
        $refused     = [];
        $trusted     = [];
        $hostMatched = false;

        foreach ($urls as $url) {
            $parts = parse_url($url);
            if (!is_array($parts) || !isset($parts['host'])) {
                continue;
            }

            $refused[] = $this->redact($parts);

            if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
                continue;
            }

            // Trailing dot is a legal absolute-root notation for the same
            // name, so `starlink.com.` must not slip past a whole-host test.
            $host = strtolower(rtrim((string) $parts['host'], '.'));
            if (!in_array($host, $this->hosts, true)) {
                continue;
            }

            $hostMatched = true;
            $trusted[]   = [$url, $parts];
        }

        $familyMatched = false;

        foreach ($this->routes as $route) {
            foreach ($trusted as [$url, $parts]) {
                if (!$route->matchesPath((string) ($parts['path'] ?? '/'))) {
                    continue;
                }

                // Right family. Whether or not the evidence holds, the answer
                // is no longer "we do not know this path".
                $familyMatched = true;

                if (!$route->isSatisfiedBy($parts)) {
                    continue;
                }

                // Returned exactly as it was written. The opaque segment is
                // Starlink's, and the wrapper is never resolved here — a GET
                // on a one-time URL could consume it, and LEVANT has no
                // business seeing the final reset token.
                return new ResetLinkExtraction($url, ResetLinkResult::REASON_FOUND, [], $route->name);
            }
        }

        $reason = match (true) {
            $familyMatched => ResetLinkResult::REASON_LINK_INVALID,
            $hostMatched   => ResetLinkResult::REASON_PATH_NOT_ALLOWED,
            default        => ResetLinkResult::REASON_HOST_NOT_ALLOWED,
        };

        return new ResetLinkExtraction(null, $reason, $this->boundedCandidates($refused));
    }

    /**
     * @return list<string>|null  null when there was no readable body at all
     */
    private function candidateUrls(?string $html, ?string $text): ?array
    {
        $haystacks = [];

        if (is_string($html) && trim($html) !== '') {
            foreach ($this->hrefValues($html) as $href) {
                $haystacks[] = $href;
            }
            // Some reset emails print the URL as visible text as well, for
            // clients that will not render the anchor.
            $haystacks[] = strip_tags($html);
        }

        if (is_string($text) && trim($text) !== '') {
            $haystacks[] = $text;
        }

        if ($haystacks === []) {
            return null;
        }

        $urls = [];
        foreach ($haystacks as $haystack) {
            $decoded = html_entity_decode($haystack, ENT_QUOTES | ENT_HTML5, 'UTF-8');

            if (preg_match_all('#\bhttps?://[^\s"\'<>\\\\\]\)]+#i', $decoded, $matches) !== 1 && $matches[0] === []) {
                continue;
            }

            foreach ($matches[0] as $match) {
                // Prose punctuation that ends a sentence, not a URL.
                $url = rtrim($match, '.,;:!?)]}\'"');
                if ($url === '' || in_array($url, $urls, true)) {
                    continue;
                }
                $urls[] = $url;
                if (count($urls) >= self::MAX_URLS_SCANNED) {
                    return $urls;
                }
            }
        }

        return $urls;
    }

    /** @return list<string> */
    private function hrefValues(string $html): array
    {
        $pattern = '#<a\b[^>]*?\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s">]+))#i';

        if (preg_match_all($pattern, $html, $matches, PREG_SET_ORDER) === false) {
            return [];
        }

        $values = [];
        foreach ($matches as $match) {
            $value = $match[1] !== '' ? $match[1] : ($match[2] ?? '');
            if ($value === '') {
                $value = $match[3] ?? '';
            }
            if (trim($value) !== '') {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * Host plus the first two path segments. Never the query string, and
     * never a third segment — both are where a live credential sits.
     *
     * @param  array<string, mixed>  $parts
     */
    private function redact(array $parts): string
    {
        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));

        $segments = array_values(array_filter(
            explode('/', (string) ($parts['path'] ?? '')),
            static fn (string $segment): bool => $segment !== '',
        ));

        $kept = array_map(
            static fn (string $segment): string => mb_substr($segment, 0, self::MAX_SEGMENT_LENGTH),
            array_slice($segments, 0, self::PATH_SEGMENTS_REPORTED),
        );

        return $kept === [] ? $host : $host.'/'.implode('/', $kept);
    }

    /**
     * @param  list<string>  $candidates
     * @return list<string>
     */
    private function boundedCandidates(array $candidates): array
    {
        return array_slice(array_values(array_unique($candidates)), 0, self::MAX_CANDIDATES_REPORTED);
    }
}
