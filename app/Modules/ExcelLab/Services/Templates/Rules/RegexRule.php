<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates\Rules;

use App\Modules\ExcelLab\Services\Templates\TemplateValidationRule;
use InvalidArgumentException;

/**
 * Passes when the string form of the value matches the configured
 * regex. `code()` is configurable so a template can disambiguate
 * between two regex rules in audit metadata
 * (`acc_format` vs `serial_format`, both implemented as RegexRule).
 *
 * The pattern is validated at construction time with a probe match
 * against an empty string — a malformed regex fails fast at boot
 * rather than at validation time.
 */
final class RegexRule implements TemplateValidationRule
{
    public function __construct(
        public readonly string $pattern,
        public readonly string $codeId = 'regex_failed',
    ) {
        if (@preg_match($pattern, '') === false) {
            throw new InvalidArgumentException('regex_rule_invalid_pattern');
        }
    }

    public function code(): string
    {
        return $this->codeId;
    }

    public function check(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }
        if (!is_scalar($value) && !($value instanceof \Stringable)) {
            return false;
        }
        return preg_match($this->pattern, (string) $value) === 1;
    }
}
