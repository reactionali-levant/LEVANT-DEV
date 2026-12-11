<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates;

/**
 * Per-template verification policy. Today this is a single mode flag
 * — STRICT means "post-save cell-by-cell exact compare via the
 * existing PhpSpreadsheetVerifier"; RELAXED is a hook for future
 * tools that produce values whose exact textual form is unstable
 * (date round-trips, locale formatting). Until a real consumer
 * needs RELAXED, the verifier ignores the mode and treats every
 * job as STRICT — having the value object in place lets us add
 * relaxed semantics in one place without a contract change.
 */
final class TemplateVerificationPolicy
{
    public const MODE_STRICT  = 'strict';
    public const MODE_RELAXED = 'relaxed';

    public function __construct(public readonly string $mode = self::MODE_STRICT) {}

    public function isStrict(): bool
    {
        return $this->mode === self::MODE_STRICT;
    }

    public static function strict(): self
    {
        return new self(self::MODE_STRICT);
    }
}
