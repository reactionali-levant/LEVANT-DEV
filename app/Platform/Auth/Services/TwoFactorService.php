<?php

declare(strict_types=1);

namespace App\Platform\Auth\Services;

use App\Models\User;
use App\Platform\Auth\Models\RecoveryCode;
use App\Platform\Auth\Models\UserTwoFactor;
use Illuminate\Support\Facades\DB;

/**
 * High-level operations on a user's 2FA state. Controllers stay slim and
 * never see the TOTP wire format directly.
 *
 * Generation of recovery codes uses random_bytes; codes are formatted as
 * `XXXX-XXXX` (10 hex chars) for readability. The user sees the plaintext
 * once at the end of {@see beginSetup()} or {@see regenerateRecoveryCodes()}.
 */
class TwoFactorService
{
    public const RECOVERY_CODE_COUNT  = 10;
    public const RECOVERY_CODE_BYTES  = 5;   // 5 random bytes → 10 hex chars

    public function __construct(private readonly TotpService $totp) {}

    public function isEnrolled(User $user): bool
    {
        // Always re-resolve from DB so a freshly-confirmed enrolment is
        // visible even when the caller still holds the User instance from
        // before setup (Eloquent caches relations).
        $row = UserTwoFactor::where('user_id', $user->getKey())->first();
        return $row && $row->confirmed_at !== null;
    }

    /**
     * Begin (or restart) setup. Creates an unconfirmed UserTwoFactor row
     * with a fresh secret. Recovery codes are NOT generated yet — they
     * appear only after the user confirms with their first TOTP code.
     *
     * Re-running this on an already-enrolled user invalidates any prior
     * unconfirmed setup but leaves a confirmed setup intact (caller must
     * disable() first if they want to reset).
     *
     * @return array{secret:string, otpauth:string}
     */
    public function beginSetup(User $user): array
    {
        $row = UserTwoFactor::where('user_id', $user->getKey())->first();
        if ($row && $row->confirmed_at !== null) {
            // Already enrolled. We never re-expose a confirmed secret —
            // caller must disable() first.
            throw new \LogicException('User already has 2FA enrolled.');
        }

        $secret = $this->totp->generateSecret();

        if (!$row) {
            $row = new UserTwoFactor(['user_id' => $user->getKey()]);
        }
        $row->secret = $secret;
        $row->confirmed_at = null;
        $row->save();

        $user->setRelation('twoFactor', $row);

        return [
            'secret'  => $secret,
            'otpauth' => $this->totp->provisioningUri($user->email, $secret),
        ];
    }

    /**
     * Confirm setup with the user's first TOTP code. On success, creates
     * the recovery codes and returns them in plaintext. Caller is
     * responsible for showing them once and not persisting them.
     *
     * @return array<int, string>|null  Plaintext recovery codes, or null on failure.
     */
    public function confirmSetup(User $user, string $code): ?array
    {
        $row = UserTwoFactor::where('user_id', $user->getKey())->first();
        if (!$row || $row->isConfirmed()) {
            return null;
        }

        $secret = $row->secret;
        $step = $secret ? $this->totp->matchedStep($secret, $code) : null;
        if ($step === null) {
            return null;
        }

        return DB::transaction(function () use ($row, $user, $step) {
            // The step that proved possession is spent with the confirmation,
            // in one conditional UPDATE. Confirming used to record no step, so
            // the enrolment code then passed the challenge for the rest of its
            // window — a code read off the setup screen was a login — and two
            // confirmations racing could both mint recovery codes.
            $confirmed = UserTwoFactor::query()
                ->whereKey($row->getKey())
                ->whereNull('confirmed_at')
                ->update(['confirmed_at' => now(), 'last_verified_at' => now(), 'last_totp_step' => $step]);
            if ($confirmed !== 1) {
                return null;
            }

            // Wipe any leftover recovery codes from a previous (incomplete) setup.
            RecoveryCode::where('user_id', $user->id)->delete();

            return $this->createRecoveryCodes($user);
        });
    }

    /**
     * Verify a TOTP code against an enrolled user. Updates last_verified_at
     * on success.
     */
    public function verifyTotp(User $user, string $code): bool
    {
        $row = UserTwoFactor::where('user_id', $user->getKey())->first();
        if (!$row || !$row->isConfirmed() || !$row->secret) {
            return false;
        }
        $step = $this->totp->matchedStep($row->secret, $code);
        if ($step === null) {
            return false;
        }

        // Each step is accepted once, and never one older than the last
        // accepted. Decided by one conditional UPDATE, so two requests racing
        // with the same code cannot both win. The same digits used to work
        // again for the whole ±1-step window: a seen code was a second login.
        $accepted = UserTwoFactor::query()
            ->whereKey($row->getKey())
            ->where(fn ($q) => $q->whereNull('last_totp_step')->orWhere('last_totp_step', '<', $step))
            ->update(['last_totp_step' => $step, 'last_verified_at' => now()]);

        return $accepted === 1;
    }

    /**
     * Verify a recovery code. Single-use: marks `used_at` on success and
     * never returns true again for the same code.
     */
    public function verifyRecoveryCode(User $user, string $plain): bool
    {
        // One conditional UPDATE spends the code. The select-then-save it
        // replaced let two concurrent requests both read it unused and both
        // succeed: a single-use code used twice.
        $spent = RecoveryCode::query()
            ->where('user_id', $user->id)
            ->where('code_hash', RecoveryCode::hashCode($plain))
            ->whereNull('used_at')
            ->update(['used_at' => now()]);

        return $spent === 1;
    }

    /**
     * Replace all recovery codes with a fresh batch. Returns plaintext.
     *
     * @return array<int, string>
     */
    public function regenerateRecoveryCodes(User $user): array
    {
        return DB::transaction(function () use ($user) {
            RecoveryCode::where('user_id', $user->id)->delete();
            return $this->createRecoveryCodes($user);
        });
    }

    /**
     * Tear down a user's 2FA. Used by an admin reset flow (Phase 4 will
     * gate this behind an admin permission).
     */
    public function disable(User $user): void
    {
        DB::transaction(function () use ($user) {
            UserTwoFactor::where('user_id', $user->id)->delete();
            RecoveryCode::where('user_id', $user->id)->delete();
        });
    }

    public function unusedRecoveryCodeCount(User $user): int
    {
        return RecoveryCode::where('user_id', $user->id)->whereNull('used_at')->count();
    }

    /**
     * @return array<int, string>
     */
    private function createRecoveryCodes(User $user): array
    {
        $plaintexts = [];
        $rows = [];
        $now = now();

        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $plain = $this->generateRecoveryCode();
            $plaintexts[] = $plain;
            $rows[] = [
                'user_id'    => $user->id,
                'code_hash'  => RecoveryCode::hashCode($plain),
                'used_at'    => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        RecoveryCode::insert($rows);
        return $plaintexts;
    }

    private function generateRecoveryCode(): string
    {
        $hex = bin2hex(random_bytes(self::RECOVERY_CODE_BYTES));
        return substr($hex, 0, 4) . '-' . substr($hex, 4, 4);
    }
}
