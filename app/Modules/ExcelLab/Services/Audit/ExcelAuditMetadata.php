<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Audit;

/**
 * Module-side audit metadata redactor.
 *
 * Defence in depth: the platform's AuditLogger applies a generic deny-list
 * (token / secret / password / code / api_key). Excel Lab adds a stricter,
 * domain-specific rule on top — customer identifiers from the data we
 * process must never reach `audit_events.metadata`, even by accident.
 *
 * The deny-list is intentionally aggressive. If a legitimate field is
 * caught by it, rename the field rather than weaken the regex.
 *
 * What MAY appear in metadata: counts, durations, sizes, sha256 prefixes,
 * format keys, state transitions, the `cross_user` flag, queue worker
 * hostname.
 */
final class ExcelAuditMetadata
{
    private const SENSITIVE_KEY = '/account|serial|^sn$|kit|email|phone|customer|^name$|row|cell|filename/i';

    private const REDACTED = '[redacted]';

    /**
     * @param  array<mixed>  $metadata
     * @return array<mixed>
     */
    public static function sanitize(array $metadata): array
    {
        $clean = [];
        foreach ($metadata as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY, $key)) {
                $clean[$key] = self::REDACTED;
                continue;
            }
            $clean[$key] = is_array($value) ? self::sanitize($value) : $value;
        }
        return $clean;
    }
}
