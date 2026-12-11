<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab;

use App\Platform\Modules\ModuleManifest;

/**
 * Excel Lab — long-term Excel automation platform.
 *
 * Phase 0 ships the foundation only: contracts, storage safety, audit/
 * redaction, job lifecycle, prune command, hidden /tools/excel-lab
 * placeholder. No real Format ships in Phase 0.
 *
 * Permissions are declared up-front so the contract is honest. Actual
 * permission rows are seeded when the platform's Phase-4 RBAC lands.
 */
final class Manifest implements ModuleManifest
{
    public function key(): string
    {
        return 'excel-lab';
    }

    public function name(): string
    {
        return 'Excel Lab';
    }

    public function permissions(): array
    {
        return [
            'excel-lab.job.run',         // employee — create, view own, download own
            'excel-lab.audit.view',      // admin — see all jobs, cross-user view/download
            'excel-lab.format.manage',   // reserved — future YAML-driven format management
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
        return null;
    }
}
