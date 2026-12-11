<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates\Rules;

use App\Modules\ExcelLab\Services\Templates\TemplateValidationRule;

/**
 * Passes when the value is numeric (integer-like, float-like, or a
 * numeric string). Strings with whitespace, thousand separators
 * (`1,234`), or trailing units (`100 GB`) are rejected — pre-clean
 * the value upstream if those shapes are expected.
 */
final class NumericRule implements TemplateValidationRule
{
    public function code(): string
    {
        return 'numeric';
    }

    public function check(mixed $value): bool
    {
        if (is_int($value) || is_float($value)) {
            return true;
        }
        if (is_string($value)) {
            return is_numeric(trim($value));
        }
        return false;
    }
}
