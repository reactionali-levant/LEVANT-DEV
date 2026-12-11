<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use InvalidArgumentException;
use Normalizer;

final readonly class PendingClassificationName
{
    private function __construct(
        public string $value,
        public string $hash,
    ) {}

    public static function from(string $raw): ?self
    {
        $trimmed = preg_replace('/^\s+|\s+$/u', '', $raw);
        if (! is_string($trimmed) || $trimmed === '') {
            return null;
        }
        $normalized = Normalizer::normalize($trimmed, Normalizer::FORM_C);
        if (! is_string($normalized) || $normalized === '' || mb_strlen($normalized) > 255) {
            throw new InvalidArgumentException('invalid_classification');
        }

        return new self($normalized, hash('sha256', $normalized));
    }
}
