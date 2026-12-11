<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper;

use App\Platform\Modules\ModuleManifest;

/**
 * Static description of the Starlink Helper module — read by the Platform's
 * ModuleRegistry on boot.
 *
 * Permissions are declared here; the actual permission/role records are
 * created in Phase 4 (RBAC). Listing them now keeps the contract honest
 * and gives reviewers a single place to see what the tool can do.
 */
class Manifest implements ModuleManifest
{
    public function key(): string
    {
        return 'starlink';
    }

    public function name(): string
    {
        return 'Starlink Mail Helper';
    }

    public function permissions(): array
    {
        return [
            'starlink.code.request',          // employee — fetch a code for an account they're allowed to access
            'starlink.aliases.manage',        // admin — change ACCOUNT_ALIAS_PATTERNS-like config
            'starlink.telegram.link.self',    // employee — link own Telegram ID
            'starlink.telegram.link.others',  // admin — link/unlink any Telegram ID
            'starlink.audit.view',            // admin — see code_request_logs / audit for this module
        ];
    }

    public function webRoutesPath(): ?string
    {
        return __DIR__ . '/routes/web.php';
    }

    public function apiRoutesPath(): ?string
    {
        return __DIR__ . '/routes/api.php';
    }

    public function migrationsPath(): ?string
    {
        return __DIR__ . '/Database/migrations';
    }

    public function viewsPath(): ?string
    {
        return __DIR__ . '/resources/views';
    }
}
