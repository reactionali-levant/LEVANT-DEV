<?php

declare(strict_types=1);

namespace App\Platform\Admin;

use App\Models\User;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkHelper\Models\TelegramUser;
use App\Modules\StarlinkHelper\Models\UserStarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Identity\IntakeIdentityManagementAuthorizer;
use App\Modules\StarlinkIntake\Services\Identity\OperatorTelegramBinding;
use App\Modules\StarlinkIntake\Services\Identity\SenderIdentityService;
use App\Modules\StarlinkIntake\Services\Identity\SupervisorIdentityService;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Models\PlatformUserPermission;
use App\Platform\Auth\Models\UserInvite;
use App\Platform\Auth\Models\UserTwoFactor;
use App\Platform\Auth\Services\IntakeIdentityLinkGuard;
use App\Platform\Auth\Services\SessionEvictor;
use App\Platform\Auth\Services\TelegramLinkService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Tokens\Models\PairingCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Deleting a user: refused only for work that is still LIVE, and never by
 * the history they leave behind.
 *
 * ## History is not a reason to refuse
 *
 * The first version of this service refused anybody who had ever filed a
 * request, decided one, imported a workbook or posted an announcement — every
 * person who had used the platform. Its reasoning was right about the danger
 * (around fifty columns reference `users`; a deleted row fails a RESTRICT key,
 * erases attribution through `nullOnDelete`, or takes history with it through
 * a cascade) and wrong about the remedy: an account that can never be deleted
 * is a sign-in that can only be disabled, not removed.
 *
 * So the row is kept as a **tombstone** and everything that made it a person
 * who can act is removed. Every history reference stays exactly as it was,
 * name included: who filed a request, who changed its status, who imported,
 * who announced, who answered a supplier question.
 *
 * ## What a tombstone can no longer do
 *
 * Sign in (the address is replaced by an unroutable one and the password by
 * random bytes), use a token or a session (both removed), pass a 2FA challenge
 * (removed), hold a permission or a grant (explicit permissions, scope grants
 * and mailbox access removed; `isDisabled()` refuses every permission
 * besides), answer on Telegram (the chat is unlinked and every Intake identity
 * retired), or be chosen again (`User::notDeleted()` on every list, picker
 * and per-person page). The address and the chat are free for somebody new.
 *
 * ## What still refuses
 *
 * Work that is waiting on this person right now, counted per reason:
 *
 *   - an open «❌» failure question addressed to them;
 *   - an activation attempt they hold or have claimed, still running;
 *   - an open request owned by their Operator identity;
 *   - a «تغيير الباقة» Starlink write granted to them whose result only they
 *     may report;
 *   - a supplier handoff or supplier task they opened that still waits;
 *   - an active Intake identity the deleting administrator may not manage —
 *     each identity type is retired through its own service, asking that
 *     type's lifecycle authority, and a per-person deny wins here as it does
 *     on the identity's own page.
 *
 * Each is something an administrator can resolve and then retry. Disabling is
 * still required first, and remains the reversible verb.
 */
final readonly class UserDeletionService
{
    /** The address a tombstone is given: unroutable, unique, never somebody's. */
    public const TOMBSTONE_DOMAIN = 'deleted.invalid';

    public function __construct(
        private AuditLogger $audit,
        private TelegramLinkService $telegramLinks,
        private TwoFactorService $twoFactor,
        private SessionEvictor $sessions,
        private IntakeIdentityManagementAuthorizer $identityAuthority,
        private SenderIdentityService $senders,
        private SupervisorIdentityService $supervisors,
        private OperatorTelegramBinding $operators,
    ) {}

    /**
     * What deleting would do, without doing any of it. Counts only: a blocker
     * that named rows would turn a refusal into a read of data nobody asked
     * for.
     *
     * @return array{can_delete:bool,blockers:list<array{type:string,count:int}>,removed:list<array{type:string,count:int}>,retired:list<array{type:string,count:int}>}
     */
    public function impact(User $actor, User $target): array
    {
        $blockers = $this->blockers($actor, $target);

        return [
            'can_delete' => $blockers === [],
            'blockers' => $blockers,
            'removed' => $this->removals($target),
            'retired' => $this->identities($target),
        ];
    }

    /**
     * Turn the account into a tombstone, or refuse.
     *
     * Everything is decided again under the lock on the user row: a claim taken
     * or a handoff opened between the preview and the press refuses the delete
     * rather than being orphaned by it.
     *
     * @return array{removed:list<array{type:string,count:int}>,retired:list<array{type:string,count:int}>}
     *
     * @throws UserDeletionBlocked
     */
    public function delete(User $actor, User $target): array
    {
        $outcome = DB::transaction(function () use ($actor, $target): array {
            $locked = User::query()->notDeleted()->lockForUpdate()->findOrFail($target->getKey());

            $blockers = $this->blockers($actor, $locked);
            if ($blockers !== []) {
                return ['blockers' => $blockers, 'email' => $locked->email];
            }

            $summary = ['removed' => $this->removals($locked), 'retired' => $this->identities($locked)];
            $chat = $locked->telegram_chat_id;

            $this->retireIdentities($actor, $locked);

            // Unfinished bot conversations on their chat: a draft nobody will
            // finish. Never a submitted request — those are history.
            if ($chat !== null) {
                IntakeConversation::query()->where('telegram_id', $chat)->delete();
                DB::table('telegram_lookup_conversations')->where('chat_id', $chat)->delete();
            }
            $this->telegramLinks->unlink($actor, $locked->refresh());
            TelegramUser::query()->where('user_id', $locked->getKey())->delete();

            $locked->tokens()->delete();
            PairingCode::query()->where('user_id', $locked->getKey())->delete();
            $this->sessions->evict($locked);
            $this->twoFactor->disable($locked);

            UserStarlinkAccount::query()->where('user_id', $locked->getKey())->delete();
            UserScopeGrant::query()->where('user_id', $locked->getKey())->delete();
            PlatformUserPermission::query()->where('user_id', $locked->getKey())->delete();
            UserInvite::query()->where('invited_by_user_id', $locked->getKey())->whereNull('accepted_at')->delete();

            $locked->refresh()->forceFill([
                'deleted_at' => now(),
                'email' => 'deleted-'.$locked->getKey().'-'.Str::lower(Str::random(12)).'@'.self::TOMBSTONE_DOMAIN,
                'password' => Hash::make(Str::random(64)),
                'remember_token' => null,
                'is_admin' => false,
                'account_scope_mode' => null,
                'disabled_at' => $locked->disabled_at ?? now(),
            ])->save();

            return ['summary' => $summary];
        }, 3);

        // The refusal is audited after the transaction, not inside it: an audit
        // row written there is rolled back with everything else, and the
        // refusal would leave no trace.
        if (isset($outcome['blockers'])) {
            $this->audit->denied('platform', 'user.delete_blocked', $actor, [
                'target_user_id' => $target->getKey(),
                'target_email' => $outcome['email'],
                'blockers' => $outcome['blockers'],
            ]);

            throw new UserDeletionBlocked($outcome['blockers']);
        }

        return $outcome['summary'];
    }

    /**
     * Live work only. Attribution — what they filed, decided, imported or
     * announced — is never here: the tombstone keeps it.
     *
     * @return list<array{type:string,count:int}>
     */
    private function blockers(User $actor, User $target): array
    {
        $id = (int) $target->getKey();
        $active = array_map(
            fn (ActivationStatus $status): string => $status->value,
            array_values(array_filter(ActivationStatus::cases(), fn (ActivationStatus $status): bool => $status->isActive())),
        );
        $operatorIds = IntakeOperator::query()->where('user_id', $id)->pluck('id');

        $counts = [
            // The «❌» question waits for their answer, and only they can give it.
            'activation_failure_question' => DB::table('intake_activation_failure_prompts')
                ->where('billing_user_id', $id)
                ->whereIn('status', ['sending', 'ready'])
                ->count(),
            // An attempt still running that they hold, or whose button they pressed.
            'activation_in_progress' => IntakeActivationJob::query()
                ->whereIn('status', $active)
                ->where(fn ($query) => $query
                    ->where('held_by_user_id', $id)
                    ->orWhereExists(fn ($claimed) => $claimed->selectRaw('1')
                        ->from('intake_activation_actions')
                        ->whereColumn('intake_activation_actions.activation_job_id', 'intake_activation_jobs.id')
                        ->where('intake_activation_actions.claimed_by_user_id', $id)
                        ->whereNull('intake_activation_actions.consumed_at')
                        ->whereNull('intake_activation_actions.invalidated_at')))
                ->count(),
            // Open requests their Operator identity owns: nobody else is working
            // them. A New Activation is never an Operator's, whatever owner an
            // older row was filed with, so it never holds a deletion back.
            'owned_open_requests' => $operatorIds->isEmpty() ? 0 : IntakeSubmission::query()
                ->operatorWork()
                ->whereIn('owner_operator_id', $operatorIds)
                ->whereNotIn('status', [IntakeSubmission::STATUS_DONE, IntakeSubmission::STATUS_NOT_DONE])
                ->count(),
            // A «تغيير الباقة» write granted to them and not yet reported: only
            // the claimant may report its result, so it would never resolve.
            'plan_change_in_progress' => DB::table('intake_plan_change_executions')
                ->where('executed_by_user_id', $id)
                ->where('state', 'claimed')
                ->count(),
            'supplier_handoff_open' => DB::table('intake_supplier_handoffs')
                ->where('requested_by_user_id', $id)
                ->whereNotNull('active_slot')
                ->count(),
            'supplier_task_open' => DB::table('intake_supplier_tasks')
                ->where('requested_by_user_id', $id)
                ->whereNotNull('open_slot')
                ->count(),
            'identity_not_manageable' => $this->unmanageableIdentities($actor, $id),
        ];

        return $this->listed($counts);
    }

    /**
     * Intake identities this administrator may not retire: an active one needs
     * its type's lifecycle key, and one still answering to a real chat needs
     * its type's Telegram key — the same keys its own page asks.
     */
    private function unmanageableIdentities(User $actor, int $userId): int
    {
        $count = 0;
        foreach ($this->identityRows($userId) as [$type, $row]) {
            if (($row->is_active && ! $this->identityAuthority->mayManageLifecycle($actor, $type))
                || ($this->answersToAChat($row) && ! $this->identityAuthority->mayManageTelegram($actor, $type))) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Every Intake identity taken off duty by the service that owns it, which
     * asks its own authority and audits under its own name: an active one is
     * disabled, and one still answering to a chat is moved to the reserved
     * `pending:` placeholder so the chat is free for somebody else. The rows
     * stay — their requests and approvals name them.
     */
    private function retireIdentities(User $actor, User $target): void
    {
        // Every row off duty before any chat is released: the drift guard
        // refuses to unlink a chat an ACTIVE identity still answers to, so a
        // person who is both a Sender and a Supervisor must be disabled as both
        // first.
        foreach ($this->identityRows((int) $target->getKey()) as [$type, $row]) {
            if (! $row->is_active) {
                continue;
            }
            match ($type) {
                IntakeIdentityManagementAuthorizer::SENDER => $this->senders->setActive($actor, (int) $row->id, false),
                IntakeIdentityManagementAuthorizer::SUPERVISOR => $this->supervisors->setActive($actor, (int) $row->id, false),
                default => $this->writeOperator($actor, $row, release: false),
            };
        }

        foreach ($this->identityRows((int) $target->getKey()) as [$type, $row]) {
            if (! $this->answersToAChat($row)) {
                continue;
            }
            match ($type) {
                IntakeIdentityManagementAuthorizer::SENDER => $this->senders->unlinkTelegram($actor, (int) $row->id),
                IntakeIdentityManagementAuthorizer::SUPERVISOR => $this->supervisors->unlinkTelegram($actor, (int) $row->id),
                default => $this->writeOperator($actor, $row, release: true),
            };
        }
    }

    /**
     * Operators have no service of their own beyond the row binding, so the
     * Operator page's checks are asked here: the lifecycle key to take it off
     * the rota, the Telegram key to release its chat.
     */
    private function writeOperator(User $actor, IntakeOperator $operator, bool $release): IntakeOperator
    {
        $this->identityAuthority->authorize($actor, IntakeIdentityManagementAuthorizer::OPERATOR, lifecycle: ! $release, telegram: $release);
        $written = $release ? $this->operators->release($operator) : $this->operators->setActive($operator, false);
        $this->audit->success('starlink-intake', 'intake.operator.updated', $actor, [
            'operator_id' => $operator->id,
            'is_active' => (bool) $written->is_active,
            'telegram_released' => $release,
            'reason' => 'user_deleted',
        ]);

        return $written;
    }

    /** A real chat, rather than the reserved `pending:` placeholder. */
    private function answersToAChat(IntakeOperator|IntakeSender|IntakePartySupervisor $row): bool
    {
        return IntakeIdentityLinkGuard::chatOf((string) $row->telegram_id) !== null;
    }

    /**
     * @return list<array{0:string,1:IntakeOperator|IntakeSender|IntakePartySupervisor}>
     */
    private function identityRows(int $userId): array
    {
        $rows = [];
        foreach (IntakeSender::query()->where('user_id', $userId)->orderBy('id')->get() as $row) {
            $rows[] = [IntakeIdentityManagementAuthorizer::SENDER, $row];
        }
        foreach (IntakePartySupervisor::query()->where('user_id', $userId)->orderBy('id')->get() as $row) {
            $rows[] = [IntakeIdentityManagementAuthorizer::SUPERVISOR, $row];
        }
        foreach (IntakeOperator::query()->where('user_id', $userId)->orderBy('id')->get() as $row) {
            $rows[] = [IntakeIdentityManagementAuthorizer::OPERATOR, $row];
        }

        return $rows;
    }

    /** @return array<string,int> */
    private function activeIdentityCounts(int $userId): array
    {
        return [
            IntakeIdentityManagementAuthorizer::OPERATOR => IntakeOperator::query()->where('user_id', $userId)->where('is_active', true)->count(),
            IntakeIdentityManagementAuthorizer::SENDER => IntakeSender::query()->where('user_id', $userId)->where('is_active', true)->count(),
            IntakeIdentityManagementAuthorizer::SUPERVISOR => IntakePartySupervisor::query()->where('user_id', $userId)->where('is_active', true)->count(),
        ];
    }

    /** @return list<array{type:string,count:int}> */
    private function identities(User $target): array
    {
        $counts = [];
        foreach ($this->activeIdentityCounts((int) $target->getKey()) as $type => $count) {
            $counts['intake_'.$type] = $count;
        }

        return $this->listed($counts);
    }

    /**
     * What goes with the account, counted so the administrator is told.
     *
     * @return list<array{type:string,count:int}>
     */
    private function removals(User $target): array
    {
        $id = (int) $target->getKey();

        return $this->listed([
            'sign_in_tokens' => $target->tokens()->count() + PairingCode::query()->where('user_id', $id)->count(),
            'telegram_links' => ($target->telegram_chat_id !== null ? 1 : 0),
            'two_factor' => UserTwoFactor::query()->where('user_id', $id)->count(),
            'account_access' => UserStarlinkAccount::query()->where('user_id', $id)->count(),
            'scope_grants' => UserScopeGrant::query()->where('user_id', $id)->count(),
            'explicit_permissions' => PlatformUserPermission::query()->where('user_id', $id)->count(),
            'pending_invites' => UserInvite::query()->where('invited_by_user_id', $id)->whereNull('accepted_at')->count(),
            'unfinished_conversations' => $target->telegram_chat_id === null ? 0
                : IntakeConversation::query()->where('telegram_id', $target->telegram_chat_id)->count(),
        ]);
    }

    /**
     * @param  array<string,int>  $counts
     * @return list<array{type:string,count:int}>
     */
    private function listed(array $counts): array
    {
        $out = [];
        foreach ($counts as $type => $count) {
            if ($count > 0) {
                $out[] = ['type' => $type, 'count' => $count];
            }
        }

        return $out;
    }
}
