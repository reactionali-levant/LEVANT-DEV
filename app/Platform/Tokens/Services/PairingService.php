<?php

declare(strict_types=1);

namespace App\Platform\Tokens\Services;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Tokens\Models\PairingCode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Business logic for the extension pairing flow.
 *
 *  - start():    user is web-authenticated + fresh-2FA verified. We
 *                generate a short, human-readable code (8 base32 chars,
 *                shown as XXXX-XXXX) with a 5-minute TTL.
 *
 *  - exchange(): the extension submits the plaintext code. We look it up
 *                by hash, verify it's unused and unexpired, mint a Sanctum
 *                personal access token bound to the same user with
 *                ability `module.starlink.code.request`, mark the code
 *                as consumed, and return the plaintext token.
 */
class PairingService
{
    public function __construct(private readonly PlatformPermissionService $permissions) {}

    /** Default expiry for a pairing code, in seconds. */
    public const TTL_SECONDS = 5 * 60;

    /** Token ability for extension-issued bearers. */
    public const TOKEN_ABILITY = 'module.starlink.code.request';

    /**
     * The operations half of the unified extension's authority.
     *
     * Billing reserve/commit/release, the operations report relay and the
     * capability probe — and nothing else. A SECOND ability rather than a
     * widening of the code one, because every extension in the field holds a
     * code-only token and reinterpreting those as operations tokens would hand
     * a new authority to devices nobody re-authorised.
     *
     * Minted only for a user holding `starlink-operations.use`. An ability
     * nobody may exercise is never issued, so an ineligible person gets exactly
     * the token they get today.
     */
    public const OPERATIONS_ABILITY = 'module.starlink.operations';

    /**
     * The supplier extension's whole authority: record what Starlink cost us.
     *
     * A THIRD ability rather than a widening of either existing one. The person
     * holding it is the external supplier, and `module.starlink.operations`
     * would additionally hand them the billing allocator and the operations
     * report relay — authority nobody meant to give and which no per-request
     * check on the capture routes would take back.
     *
     * Minted only for a user holding `provider-billing.capture`, which is
     * EXPLICIT_ONLY, so an ordinary employee pairing the ordinary extension is
     * unaffected.
     */
    public const PROVIDER_BILLING_ABILITY = 'module.starlink.provider_billing';

    /**
     * Hermes's read authority over its operator work queue.
     *
     * A FOURTH ability, scoped to reading the operator's own and claimable work
     * — never a widening of `operations`, which carries the Starlink writes and
     * the billing allocator. The device gate only; authorization is still the
     * operator identity behind the token, resolved by
     * `OperatorHierarchyScopeResolver` and scoped by
     * `RequestCenterService::assignedWorkQuery` (own plus claimable), exactly as
     * the web assigned view. Its write sibling is `INTAKE_OPERATE_ABILITY`
     * below.
     */
    public const INTAKE_READ_ABILITY = 'module.starlink.intake.read';

    /**
     * Hermes's WRITE authority over its operator work queue — Phase 2.
     *
     * A FIFTH ability, the write sibling of `INTAKE_READ_ABILITY`: it gates the
     * operator lifecycle actions (claim and escalation shipped; execute/complete/
     * convert follow) the agent performs through the SAME services a human
     * operator does. Separate from read so a diagnosis-only token can never claim
     * or mutate a request. The device gate only; authorization is still the
     * operator identity behind the token, and each action re-derives it and the
     * live Classification under the row lock, exactly as the web and bot do.
     * Like the read ability, pairing never mints it: it is issued only by the
     * audited provisioning command `intake:hermes-operator` (OPERATIONS.md § 2),
     * so it ships dormant until the owner runs that command by hand.
     */
    public const INTAKE_OPERATE_ABILITY = 'module.starlink.intake.operate';

    /** Default token TTL, in days. */
    public const TOKEN_TTL_DAYS = 90;

    /** Max paired tokens per user. Older devices must be revoked first. */
    public const MAX_TOKENS_PER_USER = 5;

    /**
     * Generate a new pairing code for a user.
     *
     * Old unconsumed codes for the same user are invalidated (consumed_at
     * set to now()) so a user always has at most one usable code.
     *
     * @return array{code:string, expires_at:CarbonImmutable}
     */
    public function start(User $user, ?string $label = null): array
    {
        $plain = $this->generatePlaintextCode();

        return DB::transaction(function () use ($user, $plain, $label) {
            // Invalidate any pending codes for this user.
            PairingCode::where('user_id', $user->id)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now(), 'consumed_ip' => null]);

            $expires = now()->addSeconds(self::TTL_SECONDS);

            PairingCode::create([
                'user_id' => $user->id,
                'code_hash' => PairingCode::hashCode($plain),
                'label' => $label,
                'expires_at' => $expires,
            ]);

            return [
                'code' => $plain,
                'expires_at' => $expires->toImmutable(),
            ];
        });
    }

    /**
     * Exchange a plaintext code for a Sanctum token.
     *
     * Returns null if the code is unknown, already consumed, or expired —
     * caller maps that to a generic "invalid code" response so an attacker
     * can't tell which case they hit.
     */
    public function exchange(string $plain, ?string $tokenName, ?string $ip): ?NewAccessToken
    {
        $hash = PairingCode::hashCode($plain);

        return DB::transaction(function () use ($hash, $tokenName, $ip) {
            /** @var PairingCode|null $code */
            $code = PairingCode::where('code_hash', $hash)
                ->lockForUpdate()
                ->first();

            if (! $code || ! $code->isUsable()) {
                return null;
            }

            $user = $code->user;
            if (! $user || $user->isDisabled()) {
                return null;
            }

            // Enforce per-user token cap (only count usable tokens — expired
            // ones don't really occupy a "device slot" for the user).
            $active = PersonalAccessToken::where('tokenable_type', $user->getMorphClass())
                ->where('tokenable_id', $user->getKey())
                ->whereJsonContains('abilities', self::TOKEN_ABILITY)
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->count();
            if ($active >= self::MAX_TOKENS_PER_USER) {
                throw new TooManyTokensException;
            }

            $name = $this->normaliseTokenName($tokenName, $code->label);

            $token = $user->createToken(
                name: $name,
                abilities: $this->abilitiesFor($user),
                expiresAt: now()->addDays(self::TOKEN_TTL_DAYS),
            );

            $code->forceFill([
                'consumed_at' => now(),
                'consumed_by_token_id' => $token->accessToken->getKey(),
                'consumed_ip' => $ip,
            ])->save();

            return $token;
        });
    }

    /**
     * What this user's device may do, decided when the token is minted.
     *
     * Sanctum abilities are fixed at issue time, which is what makes this safe:
     * a token cannot later acquire operations because somebody changed a role.
     * A person who LOSES the permission is handled by the per-request check
     * instead — the ability alone never authorises anything.
     *
     * @return list<string>
     */
    public function abilitiesFor(User $user): array
    {
        $abilities = [self::TOKEN_ABILITY];

        if ($this->permissions->allows($user, PlatformPermissionService::STARLINK_OPERATIONS_USE)) {
            $abilities[] = self::OPERATIONS_ABILITY;
        }

        if ($this->permissions->allows($user, PlatformPermissionService::PROVIDER_BILLING_CAPTURE)) {
            $abilities[] = self::PROVIDER_BILLING_ABILITY;
        }

        return $abilities;
    }

    /**
     * Garbage-collect expired pairing codes. Called by a scheduled job
     * (Phase 7+); harmless to run any time.
     */
    public function pruneExpired(): int
    {
        return PairingCode::where('expires_at', '<', now()->subHours(1))
            ->whereNull('consumed_at')
            ->delete();
    }

    /**
     * 8-character base32 → "XXXX-XXXX". 32^8 = ~10^12 search space; with the
     * 5-minute TTL and one-code-per-user invariant, brute force is
     * computationally hopeless and would also light up the audit log.
     */
    private function generatePlaintextCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // omit O,I,1,0
        $out = '';
        for ($i = 0; $i < 8; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return substr($out, 0, 4).'-'.substr($out, 4, 4);
    }

    /**
     * The device name shown on the user's "my devices" list. The dashboard
     * `$label` is the user's explicitly chosen name and always wins; the
     * extension-supplied `$given` (a friendly browser/OS string) is only a
     * fallback when no label was set. Unicode letters are preserved so Arabic
     * device names survive the sanitiser.
     */
    private function normaliseTokenName(?string $given, ?string $label): string
    {
        $base = trim((string) $label);
        if ($base === '') {
            $base = trim((string) $given);
        }
        $base = preg_replace('/[^\p{L}\p{N}._\-\s]/u', '', $base) ?? '';
        $base = trim(mb_substr($base, 0, 60));

        return $base !== '' ? $base : 'extension';
    }
}
