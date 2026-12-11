<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services;

/**
 * One trusted shape a Starlink password-reset call-to-action may take.
 *
 * ## Why two routes and not one wider list
 *
 * The extractor used to hold a list of allowed path prefixes and ONE required
 * query key applied to all of them. That worked while there was one shape.
 * Production then showed the reset CTA arriving as a first-party notification
 * wrapper that carries its opaque state in the PATH:
 *
 *     https://www.starlink.com/api/notifications/<opaque>
 *
 * Adding that prefix to the old list would have moved the failure rather than
 * fixed it — from `reset_link_path_not_allowed` to `reset_link_invalid` —
 * because there is no `code` parameter on it to find. The two shapes need
 * different evidence, so each carries its own.
 *
 * ## What is configurable and what is not
 *
 * The path prefix is env-overridable so a URL change can be answered without a
 * deploy. The EVIDENCE is not: an operator may point a route at a new path,
 * and may not remove the requirement that a direct reset carry a code or that
 * a wrapper carry an identifier. That distinction is the whole reason this is
 * a class and not two more entries in a config array.
 *
 * ## Order is preference
 *
 * {@see defaults()} returns direct-first. When an email offers both, the
 * direct URL wins — it is the shape whose evidence we can actually verify,
 * while the wrapper is trusted structurally for being first-party. Selection
 * is by route, never by position in the message.
 */
final class ResetLinkRoute
{
    /** `…/auth/set-password?code=…` — the shape with a token we can see. */
    public const DIRECT_RESET = 'direct_reset';

    /** `…/api/notifications/<opaque>` — first-party, state in the path. */
    public const NOTIFICATION_WRAPPER = 'notification_wrapper';

    public function __construct(
        public readonly string $name,
        public readonly string $pathPrefix,
        /** Query parameter that must be present and non-empty, or null. */
        public readonly ?string $requiredQueryKey,
        /** Path segments that must follow the prefix. */
        public readonly int $minTrailingSegments,
    ) {}

    /**
     * The two shipped routes, in preference order.
     *
     * @return list<self>
     */
    public static function defaults(): array
    {
        return self::fromPaths();
    }

    /**
     * @return list<self>
     */
    public static function fromPaths(?string $direct = null, ?string $wrapper = null): array
    {
        return [
            new self(
                name: self::DIRECT_RESET,
                pathPrefix: self::normalizePrefix($direct, '/auth/set-password'),
                // The token is right there in the URL, so require it. A
                // set-password page with no code is a landing page.
                requiredQueryKey: 'code',
                minTrailingSegments: 0,
            ),
            new self(
                name: self::NOTIFICATION_WRAPPER,
                pathPrefix: self::normalizePrefix($wrapper, '/api/notifications'),
                // Deliberately null: the wrapper's state is the opaque path
                // segment, and demanding `code` here is exactly the mistake
                // that widening the old single list would have made.
                requiredQueryKey: null,
                // `/api/notifications` on its own identifies nothing, so there
                // would be nothing for Starlink to resolve. The count is the
                // only thing checked — the identifier's shape is Starlink's
                // business and this must not start guessing at its format.
                minTrailingSegments: 1,
            ),
        ];
    }

    /**
     * Prefixes match on segment boundaries.
     *
     * `str_starts_with('/api/notifications')` also accepts
     * `/api/notificationsX/…`, and `/auth/set-password-harvester?code=…` slips
     * past just as easily — both would be somebody else's page reached through
     * our allow-list.
     */
    public function matchesPath(string $path): bool
    {
        $path = $path === '' ? '/' : $path;

        return $path === $this->pathPrefix || str_starts_with($path, $this->pathPrefix.'/');
    }

    /**
     * Does this URL carry the evidence the route requires?
     *
     * Separate from {@see matchesPath()} on purpose: "right family, wrong
     * shape" and "not our family at all" are different diagnoses, and the
     * caller reports them differently.
     *
     * @param  array<string, mixed>  $parts  from parse_url()
     */
    public function isSatisfiedBy(array $parts): bool
    {
        $path = (string) ($parts['path'] ?? '/');

        if ($this->trailingSegmentCount($path) < $this->minTrailingSegments) {
            return false;
        }

        if ($this->requiredQueryKey === null) {
            return true;
        }

        parse_str((string) ($parts['query'] ?? ''), $query);
        $value = $query[$this->requiredQueryKey] ?? null;

        return is_string($value) && trim($value) !== '';
    }

    private function trailingSegmentCount(string $path): int
    {
        $rest = substr($path, strlen($this->pathPrefix));

        return count(array_filter(
            explode('/', $rest),
            static fn (string $segment): bool => $segment !== '',
        ));
    }

    private static function normalizePrefix(?string $configured, string $fallback): string
    {
        $prefix = trim((string) $configured);
        if ($prefix === '') {
            $prefix = $fallback;
        }

        // A trailing slash would make the segment-boundary test compare
        // against `//`, so it is stripped once here rather than guarded at
        // every call site.
        $prefix = '/'.trim($prefix, '/');

        return $prefix === '/' ? $fallback : $prefix;
    }
}
