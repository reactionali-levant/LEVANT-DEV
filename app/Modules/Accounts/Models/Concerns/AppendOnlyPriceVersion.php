<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * The `CommercialPlanPrice` rules for the block and configuration price
 * versions: every column but `effective_to` is frozen once the row exists,
 * `effective_to` may be set once (closing the version) and never moved, and
 * no row is ever deleted — a quote that named a version must always resolve
 * to the figure it was priced with.
 *
 * The using model lists its frozen columns in `immutableColumns()`. Instance
 * events only: the pricing service is the one writer and never mass-updates.
 */
trait AppendOnlyPriceVersion
{
    /** @return list<string> */
    abstract protected static function immutableColumns(): array;

    public static function bootAppendOnlyPriceVersion(): void
    {
        static::updating(function (Model $price): void {
            foreach (array_keys($price->getDirty()) as $column) {
                if (in_array($column, static::immutableColumns(), true)) {
                    throw new RuntimeException($price->getTable()."_immutable: {$column}");
                }
            }
            if ($price->isDirty('effective_to') && $price->getOriginal('effective_to') !== null) {
                throw new RuntimeException($price->getTable().'_immutable: effective_to');
            }
        });

        static::deleting(function (Model $price): void {
            throw new RuntimeException($price->getTable().'_undeletable');
        });
    }

    public function isOpen(): bool
    {
        return $this->getAttribute('effective_to') === null;
    }
}
