<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Platform\Modules\ModuleManifest;

final class Manifest implements ModuleManifest
{
    public function key(): string
    {
        return 'accounts';
    }

    public function name(): string
    {
        return 'سجل الحسابات';
    }

    /** @return array<int,string> */
    public function permissions(): array
    {
        return ['starlink-accounts.view', 'starlink-accounts.import'];
    }

    public function webRoutesPath(): ?string
    {
        return null;
    }

    public function apiRoutesPath(): ?string
    {
        return __DIR__.'/routes/api.php';
    }

    public function migrationsPath(): ?string
    {
        return __DIR__.'/Database/migrations';
    }

    public function viewsPath(): ?string
    {
        return null;
    }
}
