<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates;

/**
 * Logical role a column plays in a template.
 *
 * KEY        — identifies a workbook row (e.g. serial_number, kit_id).
 *              NEVER written. Used by matchers to locate the row that
 *              an input record corresponds to.
 *
 * VALIDATION — read-only metadata used for cross-checks (e.g. account
 *              code, terminal id). NEVER written. A mismatch downgrades
 *              the record's match verdict to `conflict`.
 *
 * WRITABLE   — output target. The planner emits WritePlan entries
 *              against these columns only. Each writable column also
 *              carries a merge mode (overwrite vs merge_append_dedupe).
 *
 * Roles are mutually exclusive — a column cannot be both KEY and
 * WRITABLE. The planner enforces this via TemplateProtectionPolicy.
 */
enum TemplateColumnRole: string
{
    case KEY        = 'key';
    case VALIDATION = 'validation';
    case WRITABLE   = 'writable';

    public function isProtected(): bool
    {
        return $this !== self::WRITABLE;
    }

    public function isWritable(): bool
    {
        return $this === self::WRITABLE;
    }
}
