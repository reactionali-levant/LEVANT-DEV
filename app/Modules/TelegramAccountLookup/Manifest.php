<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup;

use App\Platform\Modules\ModuleManifest;

/**
 * The account-lookup Telegram bot.
 *
 * A module of its own rather than a command inside StarlinkIntake: it is a
 * different bot with a different token, webhook, secret, rate limits and
 * identity model. Keeping them separate is what guarantees an outage or a
 * malformed update on one cannot affect the other.
 *
 * Routes mount at /api/telegram-account-lookup/*.
 */
final class Manifest implements ModuleManifest
{
    public function key(): string
    {
        return 'telegram-account-lookup';
    }

    public function name(): string
    {
        return 'بوت استعلام الحسابات';
    }

    /** @return array<int,string> */
    public function permissions(): array
    {
        return ['telegram-account-lookup.use', 'telegram-account-lookup.audit.view'];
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
