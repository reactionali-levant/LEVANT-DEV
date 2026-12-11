<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models\Concerns;

use App\Modules\Accounts\ValueObjects\NormalizedName;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Keeps `name_normalized` derived from `name` on every write path.
 *
 * Deriving it in the model rather than in the service means no caller — a
 * seeder, a test, a future importer — can create a master-data row whose
 * duplicate-detection key disagrees with its display name.
 */
trait NormalizesName
{
    public static function bootNormalizesName(): void
    {
        static::saving(function (Model $model): void {
            if (! $model->isDirty('name')) {
                return;
            }
            $normalized = NormalizedName::from((string) $model->getAttribute('name'));
            if ($normalized === null) {
                throw new InvalidArgumentException('invalid_name');
            }
            $model->setAttribute('name', $normalized->value);
            $model->setAttribute('name_normalized', $normalized->normalized);
        });
    }
}
