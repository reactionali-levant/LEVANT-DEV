<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use InvalidArgumentException;
use Normalizer;

/**
 * Canonical form used to detect duplicate master-data names and to match CSV
 * values against existing records.
 *
 * Arabic input arrives with inconsistent Unicode composition and stray internal
 * whitespace, so equality on the raw string is unreliable. The display name
 * always keeps the operator's exact input; only this derived form is compared.
 */
final readonly class NormalizedName
{
    public const MAX_LENGTH = 160;

    private function __construct(
        public string $value,
        public string $normalized,
        public string $hash,
    ) {}

    public static function from(string $raw): ?self
    {
        $trimmed = preg_replace('/^\s+|\s+$/u', '', $raw);
        if (! is_string($trimmed) || $trimmed === '') {
            return null;
        }

        $composed = Normalizer::normalize($trimmed, Normalizer::FORM_C);
        if (! is_string($composed) || $composed === '') {
            throw new InvalidArgumentException('invalid_name');
        }

        $collapsed = preg_replace('/\s+/u', ' ', $composed);
        if (! is_string($collapsed) || mb_strlen($collapsed) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('invalid_name');
        }

        return new self($composed, $collapsed, hash('sha256', $collapsed));
    }
}
