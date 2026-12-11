<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Models\User;
use App\Platform\Auth\Services\IntakeIdentityLinkGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * php artisan platform:make-admin <email>
 *
 * Creates (or upgrades) a user as the first admin. Generates a one-time
 * password printed once to stdout — the operator should immediately log in
 * and change it via the profile page (Phase 8).
 *
 * Idempotent: re-running on the same email re-promotes them and (with
 * --rotate-password) issues a fresh temporary password.
 *
 * Refuses to promote somebody who is an active Intake Sender or Supervisor:
 * the role write here bypasses UserRoleService, and an admin still holding a
 * Supervisor row is exactly the drift IntakeIdentityLinkGuard exists to stop.
 */
class MakeAdminCommand extends Command
{
    protected $signature = 'platform:make-admin
                            {email : The email address of the admin}
                            {--name= : Display name (defaults to the local part of the email)}
                            {--rotate-password : Issue a fresh temporary password even if the user exists}';

    protected $description = 'Create or promote a user to platform admin.';

    public function handle(IntakeIdentityLinkGuard $intakeIdentities): int
    {
        $email = mb_strtolower((string) $this->argument('email'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Invalid email.');
            return self::FAILURE;
        }

        $name = (string) ($this->option('name') ?: explode('@', $email)[0]);

        $user = User::where('email', $email)->first();
        $isNew = false;
        $tempPassword = null;

        if ($user === null) {
            $tempPassword = $this->generatePassword();
            $user = User::create([
                'name'     => $name,
                'email'    => $email,
                'password' => $tempPassword,
            ]);
            // Trust-bearing columns are never mass-assignable (see User::$fillable).
            $user->forceFill([
                'role'            => User::ROLE_ADMIN,
                'is_admin'        => true,
                'password_set_at' => null,    // forces "must change" flow in Phase 3
            ])->save();
            $isNew = true;
        } else {
            $linked = $intakeIdentities->roleChangeConflict($user, User::ROLE_ADMIN);
            if ($linked !== null) {
                $this->error("This user is an active Intake {$linked}. Remove or change that identity on its own page first; nothing was changed.");
                return self::FAILURE;
            }

            $user->forceFill([
                'role'      => User::ROLE_ADMIN,
                'is_admin'  => true,
                'disabled_at' => null,
            ])->save();

            if ($this->option('rotate-password')) {
                $tempPassword = $this->generatePassword();
                $user->forceFill([
                    'password'        => $tempPassword,
                    'password_set_at' => null,
                ])->save();
            }
        }

        $this->info($isNew ? 'Admin created.' : 'User promoted to admin.');
        $this->line('  email: ' . $user->email);
        $this->line('  name : ' . $user->name);

        if ($tempPassword !== null) {
            $this->line('');
            $this->comment('Temporary password (shown once — copy it now):');
            $this->line('  ' . $tempPassword);
            $this->line('');
            $this->comment('User must change this password after first login.');
        }

        return self::SUCCESS;
    }

    private function generatePassword(): string
    {
        // 16 bytes → 22 base64 chars; mixed case + digits ensures Laravel's
        // Password::min(10)->mixedCase()->numbers() rule is satisfied.
        $raw = random_bytes(16);
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=') . random_int(10, 99);
    }
}
