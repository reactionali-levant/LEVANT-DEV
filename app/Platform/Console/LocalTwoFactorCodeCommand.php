<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Models\User;
use App\Platform\Auth\Models\UserTwoFactor;
use App\Platform\Auth\Services\TotpService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Print the current two-factor code for a local user.
 *
 * ## Why this exists instead of a way to switch two-factor off
 *
 * The obvious request is "let me skip 2FA on my machine", and the obvious
 * implementation is a config flag the middleware checks. That flag would then
 * live in production code, one environment variable away from being the thing
 * that lets somebody in. Every audit of this platform would have to establish
 * that it is off, and every deploy would be a chance for it to be on.
 *
 * This does the same job for the person and none of it for an attacker. The
 * login flow is untouched — password, then challenge, exactly as in production.
 * All this does is read a secret the operator already owns and do the
 * arithmetic a phone would do.
 *
 * ## It still refuses outside local
 *
 * Not because printing a code is dangerous on its own — anyone who can run
 * artisan on the server can already do far worse — but because a command that
 * works everywhere is a command that ends up in a runbook, and a runbook step
 * that prints a live second factor is a habit worth never starting.
 */
final class LocalTwoFactorCodeCommand extends Command
{
    protected $signature = 'local:2fa-code {email : The account to read a code for}';

    protected $description = 'Print the current 2FA code for a local account (local environment only).';

    public function handle(TwoFactorService $twoFactor, TotpService $totp): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('local:2fa-code refuses to run outside the local environment.');

            return self::FAILURE;
        }

        $email = (string) $this->argument('email');
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("No user with the email {$email}.");

            return self::FAILURE;
        }

        if (! $twoFactor->isEnrolled($user)) {
            $this->warn("{$email} has no confirmed two-factor enrolment yet.");
            $this->line('Sign in once and complete the setup screen; this command works from then on.');

            return self::FAILURE;
        }

        try {
            $secret = $this->secretFor($user);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $code = $totp->codeFor($secret);

        // The remaining validity, because a code printed at second 29 is about
        // to stop working and the reader has no way to know that.
        $secondsLeft = TotpService::PERIOD - (time() % TotpService::PERIOD);

        $this->newLine();
        $this->line("  <fg=green;options=bold>{$code}</>");
        $this->line("  valid for {$secondsLeft} more second(s)");
        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * The user's decrypted TOTP secret.
     *
     * Read through `UserTwoFactor`'s own accessor rather than off the column,
     * so decryption stays the model's business. If the storage moves, this
     * fails loudly instead of printing a code computed from the wrong bytes —
     * which would look like a working command and reject every login.
     */
    private function secretFor(User $user): string
    {
        $row = UserTwoFactor::query()->where('user_id', $user->getKey())->first();
        $secret = $row?->secret;

        if (! is_string($secret) || $secret === '') {
            throw new RuntimeException(
                'No readable two-factor secret for this user. Either the enrolment row is missing, '
                .'or APP_KEY changed since it was written and the stored secret can no longer be decrypted.',
            );
        }

        return $secret;
    }
}
