<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates\Rules;

use App\Modules\ExcelLab\Services\Templates\TemplateValidationRule;

/**
 * Passes when the value is non-null AND, if a string, has at least
 * one non-whitespace character. Numbers (including 0) and booleans
 * pass — the rule is about presence, not truthiness.
 */
final class NotEmptyRule implements TemplateValidationRule
{
    public function code(): string
    {
        return 'not_empty';
    }

    public function check(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }
        if (is_string($value)) {
            return trim($value) !== '';
        }
        return true;
    }
}
