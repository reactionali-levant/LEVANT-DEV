<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Templates;

/**
 * Says which logical columns may be written to and which are
 * matching-keys / read-only metadata.
 *
 * Derived from the column list of a TemplateDefinition (each column
 * already declares its role). Surfaced as a separate value object so
 * the planner can ask the policy directly without walking columns
 * every call, and so a future refinement (per-row protection,
 * conditional protection) has a clear seam to extend.
 *
 * The planner refuses to emit WritePlan entries for any logical key
 * that isPriotected()==true — this is the equivalent of the existing
 * inventory-update-v1 ColumnMap::READ_ONLY_COLUMNS guard, but
 * expressed in logical-key terms.
 */
final class TemplateProtectionPolicy
{
    /**
     * @param  array<int, string>  $protectedKeys
     * @param  array<int, string>  $writableKeys
     */
    public function __construct(
        public readonly array $protectedKeys,
        public readonly array $writableKeys,
    ) {}

    public function isProtected(string $logicalKey): bool
    {
        return in_array($logicalKey, $this->protectedKeys, true);
    }

    public function isWritable(string $logicalKey): bool
    {
        return in_array($logicalKey, $this->writableKeys, true);
    }

    /**
     * @param  array<int, TemplateColumn>  $columns
     */
    public static function fromColumns(array $columns): self
    {
        $protected = [];
        $writable  = [];
        foreach ($columns as $column) {
            if ($column->isWritable()) {
                $writable[] = $column->key;
            } else {
                $protected[] = $column->key;
            }
        }
        return new self($protected, $writable);
    }
}
