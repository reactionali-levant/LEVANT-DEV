<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Console\Command;
use Throwable;

final class GrantExplicitPermissionCommand extends Command
{
    protected $signature = 'platform:grant-explicit-permission
                            {target : Exact numeric user ID or exact email}
                            {permission : Existing explicit permission key}
                            {--force : Skip interactive confirmation}';

    protected $description = 'Bootstrap one explicit sensitive permission grant for an existing active user.';

    public function handle(PlatformPermissionService $permissions): int
    {
        $targetValue = trim((string) $this->argument('target'));
        $permission = trim((string) $this->argument('permission'));
        $query = User::query();
        $target = ctype_digit($targetValue)
            ? $query->whereKey((int) $targetValue)->first()
            : $query->where('email', mb_strtolower($targetValue))->first();
        if ($target === null || $target->isDisabled()) {
            $this->error('Target must be an existing active user selected by exact ID or email.');

            return self::FAILURE;
        }
        if (! in_array($permission, $permissions->explicitPermissionKeys(), true)) {
            $this->error('Permission is not a known explicit permission key.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm("Grant {$permission} to user #{$target->id} ({$target->email})?")) {
            $this->warn('No grant was created.');

            return self::SUCCESS;
        }

        try {
            $grant = $permissions->bootstrapGrant($target, $permission, $this);
        } catch (Throwable) {
            $this->error('The explicit permission grant could not be created.');

            return self::FAILURE;
        }

        $this->info($grant->wasRecentlyCreated ? 'Explicit permission granted.' : 'Permission was already granted.');

        return self::SUCCESS;
    }
}
