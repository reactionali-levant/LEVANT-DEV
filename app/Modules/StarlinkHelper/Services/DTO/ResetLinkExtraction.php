<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\DTO;

/**
 * What {@see \App\Modules\StarlinkHelper\Services\ResetLinkExtractor} found in
 * one message body.
 *
 * `candidates` is the diagnostic, and it is deliberately empty on success:
 * when there IS a link, the link is the secret, and it has no business in a
 * log line. When there is not, the refused URLs — redacted to host plus the
 * first two path segments — are the only thing that can tell an operator
 * whether the reset page moved or the mail never carried a link at all.
 */
final class ResetLinkExtraction
{
    /** @param list<string> $candidates */
    public function __construct(
        public readonly ?string $link,
        public readonly string $reason,
        public readonly array $candidates = [],
        /**
         * Which trusted shape matched — a
         * {@see \App\Modules\StarlinkHelper\Services\ResetLinkRoute} name, so
         * a fixed vocabulary and never free text. Safe to log and to return:
         * it says `notification_wrapper`, not what the wrapper points at.
         */
        public readonly ?string $route = null,
    ) {}
}
