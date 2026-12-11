<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * No-op. The legacy seeder used to provision placeholder users like
 * telegram-123@local.invalid from the TELEGRAM_ALLOWED_IDS env var; that
 * pattern is gone. Real employee accounts are invited via the admin UI,
 * and `php artisan starlink:grant-telegram <chat-id> --user-email=...`
 * links the chat ID to the real account.
 *
 * The seeder is kept around so external `db:seed --class=...` invocations
 * keep working through the deprecation window.
 */
class TelegramUserSeeder extends Seeder
{
    public function run(): void
    {
        // intentionally empty
    }
}
