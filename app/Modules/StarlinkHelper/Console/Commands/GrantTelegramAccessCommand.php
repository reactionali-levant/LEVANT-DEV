<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Console\Commands;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\IntakeIdentityLinkGuard;
use App\Platform\Auth\Services\TelegramLinkService;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * php artisan starlink:grant-telegram <telegram-id> --user-email=alice@corp.test [--admin]
 *
 * Links a Telegram chat ID to an EXISTING real user. The legacy behavior
 * of auto-creating a `telegram-NNN@local.invalid` placeholder user has
 * been removed — a real employee account must exist first (invite them
 * via the admin UI).
 *
 * Optional --admin flag promotes the linked user to admin in the same
 * call. Optional --aliases retained as a backwards-compat alias for
 * the legacy `users.allowed_aliases` JSON column; new deployments
 * should use the per-user account-access UI instead.
 */
class GrantTelegramAccessCommand extends Command
{
    protected $signature = 'starlink:grant-telegram
                            {telegram_id : The Telegram chat / user ID to link}
                            {--user-email= : REQUIRED — existing user email to link this Telegram ID to}
                            {--aliases= : Comma-separated alias substrings (legacy allow-list)}
                            {--admin : Promote the linked user to admin}';

    protected $description = 'Link a Telegram chat ID to an existing platform user.';

    public function handle(TelegramLinkService $links, AuditLogger $audit, IntakeIdentityLinkGuard $intakeIdentities): int
    {
        $telegramId = trim((string) $this->argument('telegram_id'));
        $userEmail  = (string) $this->option('user-email');

        if ($userEmail === '') {
            $this->error('--user-email is required. Invite the employee through the admin UI first, then re-run this command.');

            return self::FAILURE;
        }

        $user = User::where('email', strtolower($userEmail))->first();
        if (!$user) {
            $this->error("No user with email {$userEmail}. Invite them first.");

            return self::FAILURE;
        }

        // Checked before the link, so a refused promotion leaves nothing half-done.
        if ($this->option('admin') && $intakeIdentities->roleChangeConflict($user, User::ROLE_ADMIN) !== null) {
            $this->error('This user is an active Intake sender or supervisor. Change that identity on its own page first; nothing was changed.');

            return self::FAILURE;
        }

        try {
            $user = $links->link($user, $user, $telegramId);
        } catch (InvalidArgumentException $e) {
            $this->error(match ($e->getMessage()) {
                TelegramLinkService::ERR_DUPLICATE     => "Telegram ID {$telegramId} is already linked to another user.",
                TelegramLinkService::ERR_INVALID       => "Telegram ID must be a positive integer.",
                TelegramLinkService::ERR_CHAT_HELD     => "Telegram ID {$telegramId} is held by another person's Intake sender, supervisor or operator; nothing was changed.",
                default                                => $e->getMessage(),
            });
            return self::FAILURE;
        }

        $aliases = array_values(array_filter(array_map(
            fn ($v) => trim((string) $v),
            explode(',', (string) $this->option('aliases')),
        )));

        $isAdmin = (bool) $this->option('admin');
        if ($isAdmin || !empty($aliases)) {
            $wasAdmin = $user->is_admin;
            $user->forceFill([
                'is_admin'        => $isAdmin || $user->is_admin,
                'role'            => $isAdmin ? User::ROLE_ADMIN : $user->role,
                'allowed_aliases' => $isAdmin ? null : ($aliases ?: $user->allowed_aliases),
            ])->save();

            // Promotion is a trust-state change — leave a forensic trail, same
            // as the admin UI's user.role.changed audit (UsersController).
            if ($isAdmin && !$wasAdmin) {
                $audit->success('platform', 'user.role.changed', null, [
                    'target_user_id' => $user->id,
                    'new_role'       => User::ROLE_ADMIN,
                    'source'         => 'cli:starlink:grant-telegram',
                ]);
            }
        }

        $this->info("Telegram ID {$telegramId} → user {$user->email}");
        if ($isAdmin) {
            $this->line('Promoted to admin.');
        } elseif (!empty($aliases)) {
            $this->line('Allowed aliases: ' . implode(', ', $aliases));
        }

        return self::SUCCESS;
    }
}
