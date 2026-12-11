<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Models\User;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Exceptions\HermesProvisionAborted;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Claim\RequestOwnershipReleaseService;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Models\PlatformUserPermission;
use App\Platform\Auth\Services\SessionEvictor;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * php artisan intake:hermes-operator <email> [--abilities=read] [--ttl-hours=12] [--create-operator]
 * php artisan intake:hermes-operator <email> --revoke
 *
 * The ONE audited path that provisions — and deprovisions — the Hermes org-wide
 * service operator. It exists because nothing else may: the
 * `operates_all_classifications` flag is deliberately not fillable and no admin
 * endpoint sets it, and pairing never mints the agent abilities. Hermes is
 * turned on by hand, through this command, and only after the identity is a
 * clean non-interactive, non-admin bearer.
 *
 * It ships dormant: building and registering it enables nothing. Running it in
 * production is an owner go-live step that mints a real token (OPERATIONS.md § 2).
 *
 * ## Provision (default)
 *
 * Preconditions, each refused by name AND audited `intake.hermes.denied`
 * (nothing is written on a refusal), re-checked under the user/operator row
 * locks inside the transaction because an admin could change the state during
 * the confirmation prompt:
 *   - the user exists and is not disabled;
 *   - an operator row for the user is usable: either an ACTIVE row already
 *     exists, or none does and `--create-operator` is passed (then this command
 *     creates a dedicated non-interactive SERVICE operator — no Telegram chat).
 *     An INACTIVE row is refused, never silently reactivated. The historical
 *     path — create a human operator through «إدارة الاستقبال» with a chat, then
 *     unlink the chat on the Users page — is still accepted (the active row is
 *     reused); `--create-operator` removes the need for it;
 *   - the user is NOT an admin (DECISIONS, "Hermes is an org-wide operator, not
 *     an admin") — an admin reaches the `operatorCanManage()` is_admin shortcut;
 *   - the user is a dedicated SERVICE identity: never logged in
 *     (`last_login_at` null), no enrolled 2FA, no linked Telegram chat, and no
 *     pre-existing wildcard token — negative signals that it is not interactive;
 *   - and, positively, the user holds NO other identity or authority: no Sender
 *     or Supervisor intake row, no account-scope grant, no platform permission.
 *     A real person's account carries at least one; a dedicated Hermes user
 *     none. This is what stops a mistyped email (e.g. a bot-only Sender whose
 *     chat was unlinked) from being flagged org-wide with its password dashed.
 *
 * `password_set_at === null` is NOT trusted as proof of "no web password": it is
 * only a marker, and an admin password-reset leaves a usable hash with the
 * marker cleared. So non-interactivity is made true BY CONSTRUCTION — inside the
 * transaction the password is overwritten with an unknowable value, any pending
 * 2FA row is dropped, and existing sessions are evicted — exactly as a bot user
 * is built. After this the identity provably cannot sign in; its only authority
 * is the bearer token.
 *
 * Then, in one transaction: set `operates_all_classifications` (forceFill),
 * rotate out any prior agent token, and mint a Sanctum token carrying ONLY the
 * requested agent abilities (`module.starlink.intake.read` and/or `.operate`,
 * never `*`), with a short, capped TTL. The plaintext prints once; only its
 * hash is stored. The audit rows are written inside that transaction but are
 * best-effort: `AuditLogger` never throws, so a failed audit insert does not
 * roll back the mint — the business writes are the transaction's unit, not the
 * audit. The credential neutralisation and 2FA drop are recorded on the
 * `provisioned` row; the session eviction runs after commit and is not.
 *
 * ## Revoke (`--revoke`) — the kill switch
 *
 * Refuses an identity that is neither flagged nor holding an agent token (so a
 * mistyped human email cannot have its work released). Then, atomically, deletes
 * the agent tokens and clears the flag; and — outside that transaction, because
 * it runs its own and then sends Telegram offers — RELEASES the operator's
 * still-pending owned requests to humans through `RequestOwnershipReleaseService`
 * (clearing the flag alone does not). All audited.
 *
 * A request Hermes has ESCALATED to the supplier stays pending with an active
 * handoff; release nulls its owner and no operator can then withdraw it (the
 * supplier still resolves it). That open go-live decision is OPERATIONS.md § 2.
 */
final class HermesOperatorCommand extends Command
{
    protected $signature = 'intake:hermes-operator
                            {email : The dedicated Hermes service user}
                            {--abilities=read : Comma list of agent abilities the token carries: read, operate}
                            {--ttl-hours=12 : Token lifetime in hours (capped)}
                            {--name=hermes-agent : A label shown beside the token}
                            {--create-operator : Create a dedicated non-interactive SERVICE operator row if none exists — no Telegram chat needed}
                            {--revoke : Revoke the agent tokens, clear the org-wide flag, release owned work}
                            {--force : Skip the confirmation prompt (required when non-interactive)}';

    protected $description = 'Provision or revoke the dormant Hermes org-wide operator identity and its bearer token.';

    /** Short names accepted on --abilities, mapped to the real token abilities. */
    private const ABILITY_MAP = [
        'read' => PairingService::INTAKE_READ_ABILITY,
        'operate' => PairingService::INTAKE_OPERATE_ABILITY,
    ];

    /** The design relies on a short-lived token; hours beyond this are refused. */
    private const TTL_MAX_HOURS = 72;

    public function handle(
        AuditLogger $audit,
        RequestOwnershipReleaseService $release,
        SessionEvictor $sessions,
    ): int {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $user = User::query()->where('email', $email)->first();
        if ($user === null) {
            $this->error("No user with email {$email}.");

            return self::FAILURE;
        }

        // Looked up by user, not by the active resolver: on a revoke the operator
        // may be inactive and we still clear its flag and release its work.
        $operator = IntakeOperator::query()->where('user_id', $user->id)->first();

        return $this->option('revoke')
            ? $this->revoke($audit, $release, $user, $operator)
            : $this->provision($audit, $sessions, $user, $operator);
    }

    private function provision(AuditLogger $audit, SessionEvictor $sessions, User $user, ?IntakeOperator $operator): int
    {
        $ttlHours = $this->resolveTtl();
        if ($ttlHours === null) {
            return self::FAILURE;
        }
        $abilities = $this->resolveAbilities();
        if ($abilities === null) {
            return self::FAILURE;
        }

        $mayCreate = (bool) $this->option('create-operator');

        // A fast, friendly refusal before the prompt; the authoritative re-check
        // happens under the row locks inside the transaction.
        $refusal = $this->provisionRefusal($user, $operator, $mayCreate);
        if ($refusal !== null) {
            return $this->denyProvision($audit, $user, $operator, $refusal);
        }

        $this->warnIfAnotherOrgWideOperator($operator);

        // Surface WHO this is before acting, so a mistyped email is visible in
        // the interactive run (and in the console log of a --force run). The
        // confirmation string itself is unchanged below.
        $this->line(sprintf(
            'Target: %s | name: %s | role: %s | created: %s | operator row: %s',
            $user->email,
            $user->name ?: '—',
            $user->role ?: '—',
            $user->created_at?->toDateString() ?? '—',
            $operator === null ? 'none (will create)' : ('#'.$operator->id.($operator->is_active ? ' active' : ' INACTIVE')),
        ));

        $willCreate = $operator === null && $mayCreate;
        $prompt = $willCreate
            ? "Create a dedicated service operator for {$user->email} and provision it org-wide with abilities [".implode(', ', $abilities)."], token valid {$ttlHours}h?"
            : "Provision Hermes org-wide operator for {$user->email} with abilities [".implode(', ', $abilities)."], token valid {$ttlHours}h?";
        if (! $this->confirmAction($prompt)) {
            return self::FAILURE;
        }

        $label = $this->resolveName();

        try {
            $token = DB::transaction(function () use ($user, $mayCreate, $abilities, $label, $ttlHours, $audit) {
                // Re-read under the locks every other writer of these rows takes,
                // so a chat-link, a password reset or an admin promotion racing
                // the prompt cannot slip between the check and the mint. The
                // operator is re-queried by user id (not a stale key), so a row
                // created by a racing run is seen, not duplicated.
                $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->first();
                $lockedOperator = $lockedUser === null ? null
                    : IntakeOperator::query()->where('user_id', $lockedUser->getKey())->lockForUpdate()->first();
                $recheck = $this->provisionRefusal($lockedUser, $lockedOperator, $mayCreate);
                if ($lockedUser === null || $recheck !== null) {
                    throw new HermesProvisionAborted($recheck ?? 'vanished');
                }

                // Non-interactivity by construction: `password_set_at` is only a
                // marker, so overwrite the password with an unknowable value,
                // drop any pending 2FA row and evict sessions. The service
                // identity provably cannot sign in after this. Both facts are
                // recorded in the provisioned audit below (the key avoids the
                // deny-list's /password/ redaction).
                $hadTwoFactor = $lockedUser->twoFactor()->exists();
                $lockedUser->forceFill(['password' => Str::password(48), 'password_set_at' => null])->save();
                $lockedUser->twoFactor()->delete();

                if ($lockedOperator === null) {
                    // Create the SERVICE operator. Its telegram_id is the repo's
                    // existing chat-less placeholder `pending:<user id>` — the
                    // same value `OperatorTelegramBinding::release()` writes and
                    // the human unlink path ends in — NOT a bespoke `service:`
                    // sentinel: only `pending:` is understood by
                    // `IntakeIdentityLinkGuard::chatOf()` as "no chat", so a
                    // bespoke prefix would read as a real chat and wrongly block
                    // reactivation and show a "drifted" fault on the admin page.
                    // The lifecycle (claim/complete) gates on the flag +
                    // is_active, not on telegram_id, while every Telegram send
                    // (the `^\d{1,32}$` chat gate, e.g. `RequestOfferCards`)
                    // rejects it, so the service operator works via the bearer
                    // API and receives no bot message — which is what a
                    // non-interactive identity is. No chat is ever linked.
                    $lockedOperator = IntakeOperator::create([
                        'user_id' => $lockedUser->getKey(),
                        'telegram_id' => 'pending:'.$lockedUser->getKey(),
                        'is_active' => true,
                        'added_by_user_id' => null,
                    ]);
                    $audit->success('starlink-intake', 'intake.hermes.operator_created', null, $this->meta($lockedUser, [
                        'operator_id' => $lockedOperator->id,
                    ]));
                }

                if (! $lockedOperator->operates_all_classifications) {
                    $lockedOperator->forceFill(['operates_all_classifications' => true])->save();
                }

                // Rotate: a re-provision replaces the agent token. The agent
                // abilities are minted only here, so this never touches a human's.
                $this->revokeAgentTokens($lockedUser);
                $minted = $lockedUser->createToken($label, $abilities, now()->addHours($ttlHours));

                $audit->success('starlink-intake', 'intake.hermes.provisioned', null, $this->meta($lockedUser, [
                    'operator_id' => $lockedOperator->id,
                    'abilities' => $abilities,
                    'ttl_hours' => $ttlHours,
                    'label' => $label,
                    'credential_neutralised' => true,
                    'two_factor_cleared' => $hadTwoFactor,
                    'expires_at' => $minted->accessToken->expires_at?->toIso8601String(),
                ]));

                return $minted;
            });
        } catch (HermesProvisionAborted $e) {
            // The state moved under the lock (or the row vanished). Nothing was
            // written by the rolled-back transaction; record the refusal. A real
            // database failure is a PDOException, not this, and bubbles to the
            // framework handler rather than being mislabelled "try again".
            return $this->denyProvision($audit, $user, $operator, $e->reason);
        }

        // Outside the transaction: the session table is a separate connection.
        $sessions->evict($user->fresh() ?? $user);

        $operatorId = IntakeOperator::query()->where('user_id', $user->getKey())->value('id');
        $this->info('Hermes operator provisioned. Copy the token now — it will NOT be shown again:');
        $this->line('');
        $this->line($token->plainTextToken);
        $this->line('');
        if ($willCreate) {
            $this->comment('A dedicated service operator row was created (no Telegram chat).');
        }
        $this->comment("Acts as: {$user->email} (operator #{$operatorId}, org-wide, non-interactive)");
        $this->comment('Abilities: '.implode(', ', $abilities));
        $this->comment('Expires: '.($token->accessToken->expires_at?->toIso8601String() ?? 'never'));
        $this->comment('Autonomous mode stays OFF; this token lets Hermes act only when directed.');

        return self::SUCCESS;
    }

    private function revoke(AuditLogger $audit, RequestOwnershipReleaseService $release, User $user, ?IntakeOperator $operator): int
    {
        // Guard: only an identity that actually carries the agent authority may
        // be revoked, so a mistyped human email cannot have its work released.
        $hasAgentToken = $this->agentTokens($user)->isNotEmpty();
        $isFlagged = $operator?->operates_all_classifications === true;
        if (! $hasAgentToken && ! $isFlagged) {
            $audit->denied('starlink-intake', 'intake.hermes.denied', null, $this->meta($user, [
                'operator_id' => $operator?->id, 'reason' => 'not_a_hermes_identity', 'phase' => 'revoke',
            ]));
            $this->error('This user holds no agent token and no org-wide flag, so it is not a Hermes identity. Nothing was changed.');

            return self::FAILURE;
        }

        $ownedPending = $operator === null ? 0 : $this->ownedPendingCount($operator);
        if (! $this->confirmAction("Revoke Hermes agent tokens for {$user->email}, clear its org-wide flag, and release {$ownedPending} owned pending request(s)?")) {
            return self::FAILURE;
        }

        // Tokens and flag in one transaction with their audit row; release runs
        // outside it (it has its own transactions and sends Telegram offers
        // after commit, which must not be held inside an outer lock).
        $revoked = DB::transaction(function () use ($audit, $user, $operator): int {
            $count = $this->revokeAgentTokens($user);
            if ($operator !== null && $operator->operates_all_classifications) {
                $operator->forceFill(['operates_all_classifications' => false])->save();
            }
            $audit->success('starlink-intake', 'intake.hermes.deprovisioned', null, $this->meta($user, [
                'operator_id' => $operator?->id,
                'credentials_revoked' => $count,
            ]));

            return $count;
        });

        $released = [];
        if ($operator !== null) {
            // Null classifications = every pending request this operator still
            // owns — exactly what must go back to humans when the agent's
            // authority is withdrawn. Null actor: a human at a shell, not Hermes.
            $released = $release->release($operator, null, RequestOwnershipReleaseService::REASON_ASSIGNMENT_REVOKED, null);
        }

        $surviving = $user->fresh()?->tokens()->count() ?? 0;
        $this->info("Revoked {$revoked} agent token(s); released ".count($released).' owned request(s); org-wide flag cleared.');
        if ($surviving > 0) {
            $this->comment("{$surviving} non-agent token(s) on this user were left untouched.");
        }

        return self::SUCCESS;
    }

    /**
     * Why this user may not be provisioned as the Hermes operator, or null.
     * Evaluated both before the prompt (for feedback) and again under the row
     * lock (authoritative).
     */
    private function provisionRefusal(?User $user, ?IntakeOperator $operator, bool $mayCreate = false): ?string
    {
        if ($user === null) {
            return 'user_missing';
        }
        if ($user->isDisabled()) {
            return 'user_disabled';
        }
        // The service-identity checks come first, so a clean user with no
        // operator row yet can still be created (`--create-operator`). They do
        // not depend on the operator row.
        if ($user->isAdmin()) {
            return 'is_admin';
        }
        // A human signal in its own right. `password_set_at` is an unreliable
        // GUARANTEE of no password (an admin reset clears it), which is why the
        // mint also neutralises the password by construction — but when it IS
        // set, it still marks a human who chose a web login, so refuse.
        if ($user->password_set_at !== null) {
            return 'has_web_password';
        }
        if ($user->hasTwoFactorEnrolled()) {
            return 'has_2fa';
        }
        if (trim((string) $user->telegram_chat_id) !== '') {
            return 'has_linked_chat';
        }
        if ($user->last_login_at !== null) {
            return 'has_logged_in';
        }
        foreach ($user->tokens as $token) {
            /** @var PersonalAccessToken $token */
            if (in_array('*', (array) $token->abilities, true)) {
                return 'holds_wildcard_token';
            }
        }
        // Positive proof the target is a DEDICATED service user, not merely one
        // that happens to show no interactive signal right now. A real person's
        // account carries at least one of: another intake identity (a Sender or
        // Supervisor row), an account-scope grant, or a platform permission. A
        // dedicated Hermes user has none. This is what stops a mistyped email —
        // e.g. a bot-only Sender whose chat was later unlinked — from being
        // flagged org-wide and having its password overwritten. (The role is not
        // gated on: the historical path deliberately allows a plain employee
        // with an active, chat-less operator row and nothing else.)
        if ($this->holdsAnotherIdentity($user)) {
            return 'holds_other_identity';
        }
        // The operator row is checked last. An existing-but-inactive row is
        // refused (never silently reactivated); a missing row is created only on
        // --create-operator (a dedicated non-interactive SERVICE operator, no
        // Telegram chat), else the human «إدارة الاستقبال» path is required.
        if ($operator !== null && ! $operator->is_active) {
            return 'operator_inactive';
        }
        if ($operator === null && ! $mayCreate) {
            return 'no_active_operator';
        }

        return null;
    }

    /**
     * True when the user carries any identity or authority a dedicated Hermes
     * service account never would: a Sender or Supervisor intake identity, an
     * account-scope grant, or a platform permission row. Any one marks a real
     * person's account, so provisioning refuses it.
     */
    private function holdsAnotherIdentity(User $user): bool
    {
        return IntakeSender::query()->where('user_id', $user->getKey())->exists()
            || IntakePartySupervisor::query()->where('user_id', $user->getKey())->exists()
            || UserScopeGrant::query()->where('user_id', $user->getKey())->exists()
            || PlatformUserPermission::query()->where('user_id', $user->getKey())->exists();
    }

    private function denyProvision(AuditLogger $audit, User $user, ?IntakeOperator $operator, string $reason): int
    {
        $audit->denied('starlink-intake', 'intake.hermes.denied', null, $this->meta($user, [
            'operator_id' => $operator?->id, 'reason' => $reason, 'phase' => 'provision',
        ]));
        $this->error($this->refusalMessage($reason));

        return self::FAILURE;
    }

    private function refusalMessage(string $reason): string
    {
        return match ($reason) {
            'user_disabled' => 'That account is disabled. Enable it first, or use a different Hermes user.',
            'no_active_operator' => 'No intake operator row for this user. Pass --create-operator to create a dedicated non-interactive SERVICE operator (no Telegram chat), or create a human operator through «إدارة الاستقبال» first.',
            'operator_inactive' => 'An INACTIVE operator row exists for this user. Re-activate it deliberately through «إدارة الاستقبال» rather than through provisioning.',
            'is_admin' => 'This user is an admin. The org-wide Hermes operator must never be an admin (DECISIONS). Use a dedicated non-admin service user.',
            'has_web_password' => 'This user has set a web password, so it is an interactive account. Hermes must be a dedicated non-interactive service user.',
            'has_2fa' => 'This user has 2FA enrolled, so it is an interactive account. Hermes must be a dedicated non-interactive service user.',
            'has_linked_chat' => 'This user has a linked Telegram chat, so it is an interactive bot identity. Unlink the chat first; Hermes must be a non-interactive bearer.',
            'has_logged_in' => 'This user has signed in before, so it is not a dedicated service identity. Use a user created only for Hermes.',
            'holds_wildcard_token' => 'This user holds a wildcard (*) token, which would keep agent-route access past a revoke. Remove it first.',
            'holds_other_identity' => 'This user already holds another identity or authority (a Sender or Supervisor intake identity, an account-scope grant, or a platform permission), so it is a real person\'s account, not a dedicated Hermes service user. Use a user created only for Hermes.',
            default => 'The user state changed before the token could be minted. Nothing was written; try again.',
        };
    }

    private function warnIfAnotherOrgWideOperator(?IntakeOperator $operator): void
    {
        $others = IntakeOperator::query()
            ->where('operates_all_classifications', true)
            ->when($operator !== null, fn ($q) => $q->whereKeyNot($operator->getKey()))
            ->count();
        if ($others > 0) {
            $this->warn("Note: {$others} other operator(s) already hold the org-wide flag. The design expects a single Hermes identity; revoke the others if this is a move.");
        }
    }

    /**
     * Metadata shared by every row this command writes: who it was about, and
     * the human at the shell (there is no authenticated actor — the actor is
     * null, never the Hermes user itself).
     *
     * @param  array<string,mixed>  $extra
     * @return array<string,mixed>
     */
    private function meta(User $user, array $extra): array
    {
        return array_merge([
            'target_user_id' => $user->id,
            'via' => 'console',
            'os_user' => $this->invokingUser(),
            'ssh_client' => $this->sshClientIp(),
            'host' => gethostname() ?: null,
        ], $extra);
    }

    /**
     * The human who actually ran the command — NOT get_current_user(), which
     * returns the owner of the PHP script file (one deploy/www-data name for
     * every run) and so gives a credential-minting action no real attribution.
     */
    private function invokingUser(): ?string
    {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $info = posix_getpwuid(posix_geteuid());
            if (is_array($info) && ($info['name'] ?? '') !== '') {
                return (string) $info['name'];
            }
        }

        return getenv('SUDO_USER') ?: (getenv('USER') ?: (get_current_user() ?: null));
    }

    /** The SSH client IP, when the run came in over SSH — for attribution. */
    private function sshClientIp(): ?string
    {
        $conn = (string) getenv('SSH_CONNECTION');

        return $conn === '' ? null : (explode(' ', $conn)[0] ?: null);
    }

    /** @return Collection<int,PersonalAccessToken> */
    private function agentTokens(User $user)
    {
        return $user->tokens->filter(function (PersonalAccessToken $token): bool {
            $abilities = (array) $token->abilities;

            return in_array(PairingService::INTAKE_READ_ABILITY, $abilities, true)
                || in_array(PairingService::INTAKE_OPERATE_ABILITY, $abilities, true);
        });
    }

    /**
     * Delete every token the user holds that carries an agent ability. Those
     * abilities are minted ONLY by this command (pairing never emits them), so
     * deleting by ability can never catch a human's token.
     */
    private function revokeAgentTokens(User $user): int
    {
        $revoked = 0;
        foreach ($this->agentTokens($user) as $token) {
            $token->delete();
            $revoked++;
        }
        $user->load('tokens');

        return $revoked;
    }

    /** The real abilities to mint, or null after printing an error. Never `*`. */
    private function resolveAbilities(): ?array
    {
        $names = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $this->option('abilities'))), fn (string $n): bool => $n !== '')));
        if ($names === []) {
            $this->error('No abilities requested. Use --abilities=read and/or operate.');

            return null;
        }
        $abilities = [];
        foreach ($names as $name) {
            if (! isset(self::ABILITY_MAP[$name])) {
                $this->error("Unknown ability '{$name}'. Allowed: read, operate.");

                return null;
            }
            $abilities[] = self::ABILITY_MAP[$name];
        }

        return $abilities;
    }

    private function resolveTtl(): ?int
    {
        $raw = (string) $this->option('ttl-hours');
        if (! ctype_digit($raw) || (int) $raw < 1 || (int) $raw > self::TTL_MAX_HOURS) {
            $this->error('--ttl-hours must be a whole number between 1 and '.self::TTL_MAX_HOURS.'.');

            return null;
        }

        return (int) $raw;
    }

    private function resolveName(): string
    {
        $name = trim((string) $this->option('name'));
        $name = preg_replace('/[^\p{L}\p{N}\-_ ]/u', '', $name) ?? '';

        return mb_substr($name === '' ? 'hermes-agent' : $name, 0, 60);
    }

    /**
     * True to proceed. `--force` skips the prompt; otherwise a declined prompt —
     * or a non-interactive run, where `confirm()` returns its `false` default —
     * is a refusal. The caller turns a false here into a non-zero exit, so a
     * scripted run never reports success while doing nothing.
     */
    private function confirmAction(string $question): bool
    {
        if ($this->option('force')) {
            return true;
        }
        if (! $this->confirm($question)) {
            $this->comment('Aborted. Nothing was changed.');

            return false;
        }

        return true;
    }

    /** Pending operator-work requests this operator still owns — for the prompt. */
    private function ownedPendingCount(IntakeOperator $operator): int
    {
        return IntakeSubmission::query()
            ->operatorWork()
            ->where('owner_operator_id', $operator->id)
            ->where('status', IntakeSubmission::STATUS_PENDING)
            ->count();
    }
}
