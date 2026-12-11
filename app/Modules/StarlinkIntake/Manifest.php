<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake;

use App\Platform\Modules\ModuleManifest;

/**
 * Static description of the Starlink Intake module — read by the Platform's
 * ModuleRegistry on boot. A separate Telegram bot (different token) from the
 * StarlinkHelper code-retrieval bot.
 */
final class Manifest implements ModuleManifest
{
    public function key(): string
    {
        return 'starlink-intake';
    }

    public function name(): string
    {
        return 'Starlink Intake Bot';
    }

    /** @return array<int,string> */
    public function permissions(): array
    {
        return [
            'starlink-intake.senders.manage',     // admin — manage the allow-list
            'starlink-intake.submissions.manage', // admin — triage submissions
            'starlink-intake.activations.view',
            'starlink-intake.activations.process',
            'starlink-intake.activations.recover',
            'starlink-intake.activations.failure-reason.view',
        ];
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
