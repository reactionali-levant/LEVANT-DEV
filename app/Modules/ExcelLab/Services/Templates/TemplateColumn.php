<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates;

use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use InvalidArgumentException;

/**
 * Definition of a single logical column in a template.
 *
 * Logical identity (`key`) is the public contract surface — the rest
 * of the codebase refers to columns by their key (`serial_number`,
 * `kit_id`, `monthly_2025_09`), NEVER by Excel coordinates. The
 * matcher resolves keys to (sheet, column letter, header row) at
 * runtime via TemplateColumnMap.
 *
 * Aliases are header-text variants the matcher will accept when
 * scanning the header row. Match is case-insensitive, trimmed, and
 * Unicode-NFC-normalized — so 'S/N', 's/n', 'الرقم التسلسلي' all hit
 * the same column.
 *
 * Writable columns MUST carry a merge mode (one of the
 * WritePlan::MODE_* constants). The constructor enforces this so a
 * misconfigured template fails at boot, not at write-time.
 */
final class TemplateColumn
{
    /**
     * @param  array<int, string>  $aliases
     * @param  array<int, TemplateValidationRule>  $rules
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly array $aliases,
        public readonly TemplateColumnRole $role,
        public readonly ?string $mergeMode = null,
        public readonly bool $required = true,
        public readonly array $rules = [],
    ) {
        if ($key === '' || preg_match('/^[a-z][a-z0-9_]*$/i', $key) !== 1) {
            throw new InvalidArgumentException('template_column_invalid_key:' . $key);
        }
        if ($role === TemplateColumnRole::WRITABLE) {
            if ($mergeMode === null) {
                throw new InvalidArgumentException('template_column_writable_requires_merge_mode:' . $key);
            }
            if (!in_array($mergeMode, [WritePlan::MODE_OVERWRITE, WritePlan::MODE_MERGE_APPEND_DEDUPE], true)) {
                throw new InvalidArgumentException('template_column_invalid_merge_mode:' . $key);
            }
        }
        if ($role !== TemplateColumnRole::WRITABLE && $mergeMode !== null) {
            throw new InvalidArgumentException('template_column_protected_must_not_have_merge_mode:' . $key);
        }
        foreach ($rules as $rule) {
            if (!$rule instanceof TemplateValidationRule) {
                throw new InvalidArgumentException('template_column_rule_invalid_type:' . $key);
            }
        }
    }

    public function isWritable(): bool
    {
        return $this->role->isWritable();
    }

    public function isProtected(): bool
    {
        return $this->role->isProtected();
    }

    /**
     * Run every validation rule against `$value`. Returns the first
     * failing rule's code, or null when all rules pass. Stops on the
     * first failure so a long rule chain doesn't waste time on a value
     * we already know is invalid.
     */
    public function firstFailingRuleCode(mixed $value): ?string
    {
        foreach ($this->rules as $rule) {
            if (!$rule->check($value)) {
                return $rule->code();
            }
        }
        return null;
    }
}
