<?php

declare(strict_types=1);

namespace App\Platform\Auth\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A role as a record: the stable `key` that `users.role` stores, a name an
 * administrator reads, and whether it may still be handed to somebody.
 *
 * Nothing is mass-assignable. Roles are written only by `PlatformRoleService`,
 * which checks authority, the optimistic version and the audit trail.
 *
 * @property int $id
 * @property string $key
 * @property string $name
 * @property string|null $description
 * @property bool $is_system
 * @property bool $is_active
 * @property int $lock_version
 * @property int|null $created_by_user_id
 * @property int|null $updated_by_user_id
 */
final class PlatformRole extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'lock_version' => 'integer',
        ];
    }
}
