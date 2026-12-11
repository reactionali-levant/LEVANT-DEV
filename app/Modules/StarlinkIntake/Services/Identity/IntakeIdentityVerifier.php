<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Identity;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountIdentifierResolver;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversionDecision;
use App\Modules\StarlinkIntake\Services\Approval\SupervisorApprovalAuthority;
use App\Platform\Auth\Services\IntakeIdentityLinkGuard;
use Illuminate\Support\Collection;

/**
 * Who is who, around one request — read, never repaired.
 *
 * Built for a production case nobody could explain from the bot's reply: a
 * Supervisor pressing «موافقة» on their own branch's request was told
 * «ليس ضمن نطاق إشرافك». That one sentence has several data causes — a
 * Supervisor row answering to a chat its person no longer uses (C3), a row
 * linked to the platform user who filed the request as a Sender (C2), a row
 * keyed to a group chat no person can press from (C11) — and telling them apart
 * meant reading five tables by hand. This reads them the same way the approval
 * path does and says which one it is.
 *
 * Every query here is a SELECT. `intake:verify-identities` additionally refuses
 * any write statement at the connection while it runs; nothing is saved,
 * relinked, deactivated or audited. Repair is a separate, deliberate act
 * through the Sender and Supervisor pages, and for an Operator through the
 * Users page (the user's chat) and the Operator page (the row's).
 *
 * Findings are ERROR (the data contradicts itself or blocks an approval that
 * should work), WARNING (legal but worth knowing — a disabled user, a chat
 * changed since filing) and, per identity, OK when nothing was found.
 * Historical shapes the model still allows — no creator on an old row, an
 * unlinked legacy Supervisor — are warnings, not errors.
 */
final readonly class IntakeIdentityVerifier
{
    public const ERROR = 'ERROR';

    public const WARNING = 'WARNING';

    public function __construct(
        private AccountIdentifierResolver $identifiers,
        private SupervisorApprovalAuthority $authority,
    ) {}

    /** @return array<string,mixed> */
    public function forIdentifier(string $identifier, int $limit): array
    {
        $resolution = $this->identifiers->resolve(StarlinkAccount::query(), $identifier);
        $account = $resolution->account;

        $values = array_values(array_unique(array_filter(array_map(
            fn (?string $value): string => mb_strtolower(trim((string) $value)),
            [$identifier, $account?->account_number, $account?->serial_number],
        ))));

        $submissions = $values === [] ? collect() : IntakeSubmission::withTrashed()
            ->where(function ($query) use ($values): void {
                foreach ($values as $value) {
                    $query->orWhereRaw('LOWER(identifier_value) = ?', [$value]);
                }
            })
            ->orderByDesc('id')->limit($limit)->get();

        return [
            'query' => ['identifier' => $identifier],
            'account' => [
                'outcome' => $resolution->outcome,
                'matched_by' => $resolution->matchedBy,
                'account' => $account === null ? null : [
                    'id' => $account->id,
                    'account_number' => $account->account_number,
                    'device_type' => $account->device_type?->value,
                    'service_status' => $account->service_status,
                    'classification_id' => $account->classification_id,
                    'entity_id' => $account->entity_id,
                    'distribution_place_id' => $account->distribution_place_id,
                ],
            ],
            'submissions' => $submissions->map(fn (IntakeSubmission $s): array => $this->submission($s))->all(),
        ];
    }

    /** @return array<string,mixed> */
    public function forSubmission(string $idOrReference): array
    {
        $submission = IntakeSubmission::withTrashed()
            ->where(fn ($q) => ctype_digit($idOrReference)
                ? $q->whereKey((int) $idOrReference)->orWhere('reference', $idOrReference)
                : $q->where('reference', $idOrReference))
            ->first();

        return [
            'query' => ['submission' => $idOrReference],
            'submissions' => $submission === null ? [] : [$this->submission($submission)],
        ];
    }

    /**
     * Telegram usernames are stored in exactly one place: `sender_username` on
     * a request filed through the bot, as Telegram reported it at that moment
     * (without the `@`). Not on users, not on intake rows. It is a clue about
     * who filed, never an identity, and a web-filed request has none.
     *
     * @return array<string,mixed>
     */
    public function forUsername(string $username, int $limit): array
    {
        $bare = mb_strtolower(ltrim(trim($username), '@'));
        $submissions = $bare === '' ? collect() : IntakeSubmission::withTrashed()
            ->whereRaw('LOWER(sender_username) = ?', [$bare])
            ->orderByDesc('id')->limit($limit)->get();

        return [
            'query' => ['username' => $bare],
            'submissions' => $submissions->map(fn (IntakeSubmission $s): array => $this->submission($s))->all(),
        ];
    }

    /** @return array<string,mixed> */
    public function forTelegramId(string $telegramId, int $limit): array
    {
        $users = User::query()->where('telegram_chat_id', $telegramId)->get();
        $senders = IntakeSender::query()->where('telegram_id', $telegramId)->get();
        $supervisors = IntakePartySupervisor::query()->where('telegram_id', $telegramId)->get();
        $operators = IntakeOperator::query()->where('telegram_id', $telegramId)->get();
        $submissions = IntakeSubmission::withTrashed()->where('sender_telegram_id', $telegramId)
            ->orderByDesc('id')->limit($limit)->get();

        return [
            'query' => ['telegram_id' => $telegramId],
            'users' => $users->map(fn (User $u): array => $this->user($u))->all(),
            'senders' => $senders->map(fn (IntakeSender $s): array => $this->sender($s))->all(),
            'supervisors' => $supervisors->map(fn (IntakePartySupervisor $s): array => $this->supervisor($s, null))->all(),
            'operators' => $operators->map(fn (IntakeOperator $o): array => $this->operator($o))->all(),
            'submissions' => $submissions->map(fn (IntakeSubmission $s): array => $this->submission($s))->all(),
        ];
    }

    /**
     * Every ACTIVE linked Sender, Supervisor and Operator, checked without a
     * request. Complements `intake:verify-platform-identities` (roles and
     * grants) with the question it does not ask: do the chats agree.
     *
     * @return array<string,mixed>
     */
    public function forEstate(): array
    {
        $senders = IntakeSender::query()->where('is_active', true)->whereNotNull('user_id')->orderBy('id')->get()
            ->map(fn (IntakeSender $s): array => $this->sender($s))
            ->filter(fn (array $row): bool => $row['findings'] !== [])->values();
        $supervisors = IntakePartySupervisor::query()->where('is_active', true)->orderBy('id')->get()
            ->map(fn (IntakePartySupervisor $s): array => $this->supervisor($s, null))
            ->filter(fn (array $row): bool => $row['findings'] !== [])->values();
        $operators = IntakeOperator::query()->where('is_active', true)->orderBy('id')->get()
            ->map(fn (IntakeOperator $o): array => $this->operator($o))
            ->filter(fn (array $row): bool => $row['findings'] !== [])->values();

        return [
            'query' => ['all' => true],
            'senders' => $senders->all(),
            'supervisors' => $supervisors->all(),
            'operators' => $operators->all(),
        ];
    }

    /**
     * An Operator row against its user. The bot answers an Operator's buttons
     * and private messages only from the user's CURRENT chat, so an active row
     * whose user has no chat, or another one, is an Operator the bot refuses —
     * and one whose chat another user holds cannot be repaired by linking.
     *
     * @return array<string,mixed>
     */
    private function operator(IntakeOperator $row): array
    {
        $findings = [];
        $user = User::query()->find($row->user_id);
        $subject = "operator row #{$row->id}";

        if ($user === null) {
            $findings[] = $this->finding(self::ERROR, 'operator_user_missing', "{$subject} is linked to user {$row->user_id}, which no longer exists");
        }
        if ($user !== null && $row->is_active) {
            // The chat-binding checks are about a Telegram-bound operator — the
            // bot answers its user's chat. They are skipped ONLY for a properly
            // identified non-interactive service operator (Hermes): a bearer
            // identity that never answers the bot, for which demanding a linked
            // chat would be a catch-22. The org-wide flag is a WORK scope and
            // does NOT by itself make an operator a service identity — the
            // service profile is the credential-less one below. So an operator
            // that is flagged but still interactive (a password, 2FA or a chat)
            // keeps the full chat-binding checks; the flag cannot silence them.
            $interactiveCredentials = $this->interactiveCredentials($user);
            $isServiceIdentity = $row->operates_all_classifications && $interactiveCredentials === [];

            if (! $isServiceIdentity) {
                $userChat = IntakeIdentityLinkGuard::chatOf($user->telegram_chat_id);
                if ($userChat === null) {
                    $holder = User::query()->where('telegram_chat_id', $row->telegram_id)->value('id');
                    $findings[] = $holder === null
                        ? $this->finding(self::ERROR, 'operator_chat_unlinked', "{$subject} answers to chat {$row->telegram_id} but user {$user->id} has no linked chat; link the user to it on the Users page")
                        : $this->finding(self::ERROR, 'operator_chat_held_by_another_user', "{$subject} answers to chat {$row->telegram_id}, which is linked to user {$holder}, and user {$user->id} has no chat");
                } elseif ($userChat !== IntakeIdentityLinkGuard::chatOf($row->telegram_id)) {
                    $findings[] = $this->finding(self::ERROR, 'operator_chat_mismatch', "{$subject} answers to chat {$row->telegram_id} but its user's chat is {$user->telegram_chat_id}");
                }
            }
            if ($user->isDisabled()) {
                $findings[] = $this->finding(self::WARNING, 'operator_user_disabled', "{$subject} is active but user {$user->id} is disabled");
            }

            // The org-wide operator confers estate-wide WORK authority on its
            // identity — claim/complete on every surface, not just the read
            // endpoint — so it must be a non-interactive bearer identity. A web
            // password, a 2FA enrolment or a linked chat would let a human drive
            // that authority through a cookie session or the bot; flag any of
            // them. This is the other half of the service-identity test above:
            // an org-wide operator is EITHER this clean bearer profile OR it is
            // warned here, never silently exempted by the flag alone.
            if ($row->operates_all_classifications && $interactiveCredentials !== []) {
                $findings[] = $this->finding(
                    self::WARNING,
                    'operator_org_wide_interactive_credential',
                    "{$subject} serves all classifications but user {$user->id} has ".implode(', ', $interactiveCredentials).'; an org-wide operator must be a non-interactive bearer identity',
                );
            }

            // "Hermes is never an admin" (DECISIONS). An admin org-wide operator
            // is the privilege the design forbids: admin would widen it far
            // beyond operator responsibilities, and on the write path it reaches
            // the `operatorCanManage()` is_admin shortcut. An ERROR, not a
            // warning — the agent operate route also refuses it at runtime, but
            // this is the provisioning gate that must fail before a token is
            // ever minted for such an identity.
            if ($row->operates_all_classifications && $user->isAdmin()) {
                $findings[] = $this->finding(
                    self::ERROR,
                    'operator_org_wide_is_admin',
                    "{$subject} serves all classifications but user {$user->id} is an admin; the org-wide service operator must never be an admin",
                );
            }
        }

        return [
            'id' => $row->id,
            'user_id' => $row->user_id,
            'telegram_id' => $row->telegram_id,
            'is_active' => (bool) $row->is_active,
            'user' => $user === null ? null : $this->user($user),
            'findings' => $findings,
        ];
    }

    /**
     * The interactive credentials a user holds — the opposite of a
     * non-interactive service identity. Empty means a bearer-only identity: no
     * web login, no 2FA, no Telegram chat. This, not the `operates_all_classifications`
     * flag, is what identifies the Hermes service operator.
     *
     * Public so the Hermes provisioning command (`intake:hermes-operator`) gates
     * on the SAME definition this verifier uses, rather than duplicating it.
     *
     * @return list<string>
     */
    public function interactiveCredentials(User $user): array
    {
        return array_values(array_filter([
            $user->password_set_at !== null ? 'a web password' : null,
            $user->hasTwoFactorEnrolled() ? '2FA enrolment' : null,
            IntakeIdentityLinkGuard::chatOf($user->telegram_chat_id) !== null ? 'a linked Telegram chat' : null,
        ]));
    }

    // ---- one request -----------------------------------------------------------------

    /** @return array<string,mixed> */
    private function submission(IntakeSubmission $submission): array
    {
        $findings = [];
        $creator = $submission->created_by_user_id === null ? null : User::query()->find($submission->created_by_user_id);

        if ($submission->created_by_user_id === null) {
            $findings[] = $this->finding(self::WARNING, 'creator_unrecorded', 'the request records no platform user who filed it (historical row)');
        } elseif ($creator === null) {
            $findings[] = $this->finding(self::ERROR, 'creator_missing', "created_by_user_id {$submission->created_by_user_id} names a user that no longer exists");
        } elseif (IntakeIdentityLinkGuard::chatOf($creator->telegram_chat_id) !== IntakeIdentityLinkGuard::chatOf($submission->sender_telegram_id)) {
            $findings[] = $this->finding(self::WARNING, 'creator_chat_changed', 'the filer\'s current chat differs from the chat recorded on the request');
        }

        if ($submission->classification_id === null) {
            $findings[] = $this->finding(self::ERROR, 'classification_missing', 'no classification, so no Supervisor can approve it');
        }

        $senderRows = IntakeSender::query()
            ->where(function ($q) use ($submission): void {
                $q->where('telegram_id', (string) $submission->sender_telegram_id);
                if ($submission->created_by_user_id !== null) {
                    $q->orWhere('user_id', $submission->created_by_user_id);
                }
            })->get();
        foreach ($senderRows as $row) {
            if ($row->user_id !== null && $submission->created_by_user_id !== null
                && (int) $row->user_id !== (int) $submission->created_by_user_id
                && (string) $row->telegram_id === (string) $submission->sender_telegram_id) {
                $findings[] = $this->finding(self::ERROR, 'sender_chat_belongs_to_another_user', "sender row #{$row->id} answers to the request's chat but is linked to user {$row->user_id}, not the filer");
            }
        }

        $conversion = $this->conversion($submission, $findings);

        $supervisors = $submission->classification_id === null ? collect() : IntakePartySupervisor::query()
            ->where('classification_id', $submission->classification_id)->orderBy('id')->get();
        $supervisorReports = $supervisors->map(fn (IntakePartySupervisor $s): array => $this->supervisor($s, $submission))->all();

        if ($submission->approval_status === IntakeSubmission::APPROVAL_PENDING) {
            $decidable = array_filter($supervisorReports, fn (array $r): bool => $r['decision']['may_approve'] && $r['decision']['receives_card']);
            if ($decidable === []) {
                $findings[] = $this->finding(self::ERROR, 'no_supervisor_can_approve', 'the request awaits approval and no Supervisor both receives a card and may approve it');
            }
        }

        return [
            'id' => $submission->id,
            'reference' => $submission->reference,
            'command' => $submission->command,
            'command_revision' => (int) $submission->command_revision,
            'status' => $submission->status,
            'approval_status' => $submission->approval_status,
            'deleted' => $submission->trashed(),
            'classification_id' => $submission->classification_id,
            'entity_id' => $submission->entity_id,
            'created_by_user_id' => $submission->created_by_user_id,
            'sender_telegram_id' => $submission->sender_telegram_id,
            'sender_username' => $submission->sender_username,
            'approved_by_supervisor_id' => $submission->approved_by_supervisor_id,
            'rejected_by_supervisor_id' => $submission->rejected_by_supervisor_id,
            'created_at' => $submission->created_at?->toIso8601String(),
            'conversion' => $conversion,
            'creator' => $creator === null ? null : $this->user($creator),
            'senders' => $senderRows->map(fn (IntakeSender $s): array => $this->sender($s))->all(),
            'supervisors' => $supervisorReports,
            'findings' => $findings,
        ];
    }

    /**
     * The conversion that produced the CURRENT command, if any — the one
     * `SupervisorApprovalAuthority` binds the self-approval rule to.
     *
     * @param  list<array<string,string>>  $findings
     * @return array<string,mixed>|null
     */
    private function conversion(IntakeSubmission $submission, array &$findings): ?array
    {
        $latest = IntakeSubmissionConversion::query()->where('submission_id', $submission->id)
            ->orderByDesc('revision')->first();
        $revision = (int) $submission->command_revision;

        if ($revision > 0) {
            $current = IntakeSubmissionConversion::query()->where('submission_id', $submission->id)
                ->where('revision', $revision)->first();
            // A revision a rejected conversion restored the request at has no
            // conversion of its own: its rejection explains it, and no
            // approval is ever asked at it.
            $restored = $current === null && IntakeSubmissionConversionDecision::query()
                ->where('decision', IntakeSubmissionConversionDecision::REJECTED)
                ->where('restored_revision', $revision)
                ->whereHas('conversion', fn ($q) => $q->where('submission_id', $submission->id)
                    ->where('from_command', (string) $submission->command))
                ->exists();
            if ($current === null) {
                if (! $restored) {
                    $findings[] = $this->finding(self::ERROR, 'conversion_missing', "revision {$revision} has no conversion record, so no Supervisor who filed it may approve it");
                }
            } elseif ((string) $current->to_command !== (string) $submission->command) {
                $findings[] = $this->finding(self::ERROR, 'conversion_command_mismatch', "the revision {$revision} record names {$current->to_command}, the request is {$submission->command}");
            } elseif ($current->converted_by_user_id === null && $current->converted_by_operator_id === null) {
                $findings[] = $this->finding(self::ERROR, 'converter_unidentifiable', 'the current conversion records no Operator or user');
            }
        }

        return $latest === null ? null : [
            'revision' => (int) $latest->revision,
            'is_current' => (int) $latest->revision === $revision,
            'from' => $latest->from_command,
            'to' => $latest->to_command,
            'converted_by_user_id' => $latest->converted_by_user_id,
            'converted_by_operator_id' => $latest->converted_by_operator_id,
            'at' => $latest->created_at?->toIso8601String(),
        ];
    }

    // ---- identities --------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function supervisor(IntakePartySupervisor $row, ?IntakeSubmission $submission): array
    {
        $findings = [];
        $user = $row->user_id === null ? null : User::query()->find($row->user_id);
        $chat = IntakeIdentityLinkGuard::chatOf($row->telegram_id);
        $subject = "supervisor row #{$row->id}";

        if ($chat === null) {
            $findings[] = $this->finding(self::WARNING, 'supervisor_chat_unlinked', "{$subject} answers to no chat (placeholder), so it receives no card and no press can resolve to it");
        } elseif (preg_match('/^\d+$/', $chat) !== 1) {
            $findings[] = $this->finding(self::ERROR, 'supervisor_chat_not_a_person', "{$subject} answers to {$chat}, which is a group or invalid chat: a press always comes from a person's own id and can never match it");
        }

        if ($row->user_id !== null && $user === null) {
            $findings[] = $this->finding(self::ERROR, 'supervisor_user_missing', "{$subject} is linked to user {$row->user_id}, which no longer exists");
        }
        if ($user !== null) {
            if ($user->role !== User::ROLE_CLASSIFICATION_SUPERVISOR) {
                $findings[] = $this->finding(self::ERROR, 'supervisor_role_mismatch', "{$subject} is linked to user {$user->id}, whose role is {$user->role}");
            }
            if ($row->is_active && $user->isDisabled()) {
                $findings[] = $this->finding(self::WARNING, 'supervisor_user_disabled', "{$subject} is active but user {$user->id} is disabled, so it may not approve");
            }
            if (IntakeIdentityLinkGuard::chatOf($user->telegram_chat_id) !== $chat) {
                $findings[] = $this->finding(self::ERROR, 'supervisor_chat_mismatch', "{$subject} answers to chat ".($chat ?? '—').' but its user\'s chat is '.($user->telegram_chat_id ?? '—').': a press from the user\'s own chat resolves to no Supervisor');
            }
            if (IntakeSender::query()->where('user_id', $user->id)->where('is_active', true)->exists()) {
                $findings[] = $this->finding(self::ERROR, 'supervisor_user_is_a_sender', "{$subject} is linked to user {$user->id}, who also holds an active Sender row");
            }
        }

        $decision = null;
        if ($submission !== null) {
            if ($chat !== null && $chat === IntakeIdentityLinkGuard::chatOf($submission->sender_telegram_id)
                && ($row->user_id === null || (int) $row->user_id !== (int) $submission->created_by_user_id)) {
                $findings[] = $this->finding(self::ERROR, 'supervisor_chat_is_the_requesters', "{$subject} answers to the chat the request was filed from, but is not linked to the filer — the data says the Supervisor and the requester are one person");
            }
            if ($user !== null && (int) $user->id === (int) $submission->created_by_user_id
                && IntakeSender::query()->where('user_id', $user->id)->exists()) {
                $findings[] = $this->finding(self::ERROR, 'supervisor_user_filed_as_sender', "{$subject} is linked to user {$user->id}, the platform user who filed this request and who holds a Sender row");
            }
            $decision = $this->decision($row, $submission, $user, $chat);
        }

        return [
            'id' => $row->id,
            'classification_id' => $row->classification_id,
            'user_id' => $row->user_id,
            'telegram_id' => $row->telegram_id,
            'is_active' => (bool) $row->is_active,
            'user' => $user === null ? null : $this->user($user),
            'decision' => $decision,
            'findings' => $findings,
        ];
    }

    /**
     * What the approval path would do with this Supervisor and this request,
     * asked through the same authority it uses.
     *
     * @return array<string,mixed>
     */
    private function decision(IntakePartySupervisor $row, IntakeSubmission $submission, ?User $user, ?string $chat): array
    {
        $refusal = $this->authority->refusal($row, $submission);
        $pressFrom = $user === null ? $chat : IntakeIdentityLinkGuard::chatOf($user->telegram_chat_id);
        $resolves = $pressFrom === null ? null : IntakePartySupervisor::query()
            ->where('telegram_id', $pressFrom)
            ->where('classification_id', $submission->classification_id)
            ->where('is_active', true)
            ->value('id');

        return [
            'may_approve' => $refusal === null,
            'refusal' => $refusal,
            'receives_card' => (bool) $row->is_active && $chat !== null && $refusal === null,
            // Where a press from this person's own chat lands. Null is the
            // «ليس ضمن نطاق إشرافك» reply before any rule is even asked.
            'press_from_chat' => $pressFrom,
            'press_resolves_to_row' => $resolves === null ? null : (int) $resolves,
        ];
    }

    /** @return array<string,mixed> */
    private function sender(IntakeSender $row): array
    {
        $findings = [];
        $user = $row->user_id === null ? null : User::query()->find($row->user_id);
        $subject = "sender row #{$row->id}";

        if ($row->user_id !== null && $user === null) {
            $findings[] = $this->finding(self::ERROR, 'sender_user_missing', "{$subject} is linked to user {$row->user_id}, which no longer exists");
        }
        if ($user !== null && $row->is_active) {
            if ($user->role !== User::ROLE_SENDER) {
                $findings[] = $this->finding(self::ERROR, 'sender_role_mismatch', "{$subject} is active and linked to user {$user->id}, whose role is {$user->role}");
            }
            if (IntakeIdentityLinkGuard::chatOf($user->telegram_chat_id) !== IntakeIdentityLinkGuard::chatOf($row->telegram_id)) {
                $findings[] = $this->finding(self::ERROR, 'sender_chat_mismatch', "{$subject} answers to chat {$row->telegram_id} but its user's chat is ".($user->telegram_chat_id ?? '—'));
            }
            if ($user->isDisabled()) {
                $findings[] = $this->finding(self::WARNING, 'sender_user_disabled', "{$subject} is active but user {$user->id} is disabled");
            }
        }

        return [
            'id' => $row->id,
            'user_id' => $row->user_id,
            'telegram_id' => $row->telegram_id,
            'is_active' => (bool) $row->is_active,
            'classification_id' => $row->classification_id,
            'entity_id' => $row->entity_id,
            'user' => $user === null ? null : $this->user($user),
            'findings' => $findings,
        ];
    }

    /**
     * Ids, role and state — never a name or an email.
     *
     * @return array<string,mixed>
     */
    private function user(User $user): array
    {
        return [
            'id' => $user->id,
            'role' => $user->role,
            'enabled' => ! $user->isDisabled(),
            'telegram_chat_id' => $user->telegram_chat_id,
        ];
    }

    /** @return array{level:string,code:string,detail:string} */
    private function finding(string $level, string $code, string $detail): array
    {
        return ['level' => $level, 'code' => $code, 'detail' => $detail];
    }

    /**
     * Every finding anywhere in a report, flattened.
     *
     * @param  array<string,mixed>  $report
     * @return Collection<int,array{level:string,code:string,detail:string}>
     */
    public static function allFindings(array $report): Collection
    {
        $found = collect();
        $walk = function (mixed $node) use (&$walk, $found): void {
            if (! is_array($node)) {
                return;
            }
            foreach ($node as $key => $value) {
                if ($key === 'findings' && is_array($value)) {
                    foreach ($value as $finding) {
                        $found->push($finding);
                    }
                } else {
                    $walk($value);
                }
            }
        };
        $walk($report);

        return $found->unique(fn (array $f): string => $f['code'].'|'.$f['detail'])->values();
    }
}
