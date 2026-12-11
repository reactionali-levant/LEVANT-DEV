<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates;

/**
 * Per-cell validation rule for a TemplateColumn.
 *
 * Pure: takes a value, returns true (passes) or false (fails). No I/O,
 * no DB, no audit. The format orchestrator is responsible for
 * translating a failed rule's `code()` into an ExcelJobOutcome
 * detail_code; rules never log or audit themselves.
 *
 * `code()` MUST be a stable, allow-listed machine string — never a
 * free-form message — so it's safe to surface in audit metadata
 * (e.g. `numeric` / `regex_failed` / `not_empty`).
 */
interface TemplateValidationRule
{
    /** Stable machine code, used as detail_code on failure. */
    public function code(): string;

    public function check(mixed $value): bool;
}
