<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Models\User;
use App\Platform\Auth\Models\UserInvite;
use App\Platform\Auth\Services\InviteCollisionGuard;
use Illuminate\Console\Command;

/**
 * php artisan platform:invite-user <email> --name=... --role=employee --inviter=<admin-email>
 *
 * Generates a single-use invite link. The plaintext token is printed once;
 * only its hash is persisted. Default TTL: 7 days.
 */
class InviteUserCommand extends Command
{
    protected $signature = 'platform:invite-user
                            {email : The invitee email}
                            {--name= : Display name (defaults to local part)}
                            {--role=employee : admin, employee, or billing}
                            {--inviter= : Email of the inviting admin}
                            {--ttl-hours=168 : Invite link TTL in hours (default 7 days)}';

    protected $description = 'Create a single-use invitation link for a new user.';

    public function handle(): int
    {
        $email = InviteCollisionGuard::normalizeEmail($this->argument('email'));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Invalid email.');

            return self::FAILURE;
        }

        $role = (string) $this->option('role');
        if (! in_array($role, User::ROLES, true)) {
            $this->error('Role must be "admin", "employee", or "billing".');

            return self::FAILURE;
        }

        $inviterEmail = (string) ($this->option('inviter') ?: '');
        $inviter = $inviterEmail
            ? User::where('email', InviteCollisionGuard::normalizeEmail($inviterEmail))->first()
            : User::where('role', User::ROLE_ADMIN)->orderBy('id')->first();

        if (! $inviter || ! $inviter->isAdmin()) {
            $this->error('Inviter must be an existing admin. Use --inviter=<email>.');

            return self::FAILURE;
        }

        $name = (string) ($this->option('name') ?: explode('@', $email)[0]);
        $ttl = max(1, (int) $this->option('ttl-hours'));
        $token = bin2hex(random_bytes(24));   // 48-char URL-safe

        UserInvite::updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'role' => $role,
                'token_hash' => UserInvite::hashToken($token),
                'invited_by_user_id' => $inviter->id,
                'expires_at' => now()->addHours($ttl),
                'accepted_at' => null,
                'accepted_user_id' => null,
            ],
        );

        $url = url('/invite?t='.$token);

        $this->info('Invite created. Send this URL to the user (it will not be shown again):');
        $this->line('');
        $this->line('  '.$url);
        $this->line('');
        $this->comment('Expires: '.now()->addHours($ttl)->toIso8601String());

        return self::SUCCESS;
    }
}
