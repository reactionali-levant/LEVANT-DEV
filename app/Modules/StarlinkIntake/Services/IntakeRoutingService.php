<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Data\IntakeGroupDestination;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Collection;

final class IntakeRoutingService
{
    public function __construct(private readonly Config $config) {}

    /**
     * The group a request is forwarded to, or null when its Classification has
     * none it may use.
     *
     * Null is an answer, not a failure. It used to fall back to the group named
     * by `STARLINK_INTAKE_CHAT_ID`, which meant a Classification added before
     * anybody configured its group had its customers' requests posted into a
     * chat belonging to somebody else — and nothing on the screen said so. The
     * owner's rule is that a request goes to its own Classification's group or
     * to no group at all; the request itself is unaffected either way.
     */
    public function destinationForSubmission(IntakeSubmission $submission): ?IntakeGroupDestination
    {
        $submission->loadMissing('classification.group');

        return $this->destinationFor($submission->classification, (string) $submission->command);
    }

    public function destinationFor(?Classification $classification, string $command): ?IntakeGroupDestination
    {
        $group = $this->routableGroupFor($classification);
        if ($group === null) {
            return null;
        }

        return new IntakeGroupDestination(
            chatId: $group->telegram_chat_id,
            // The THREAD may still come from configuration: a topic inside the
            // group this request already belongs to. That is a different thing
            // from the retired GROUP fallback, and it never changes the chat.
            threadId: $this->groupThread($group, $command) ?? $this->configuredThread($command),
            groupId: $group->id,
        );
    }

    /**
     * The one definition of "this Classification has a group requests may be
     * forwarded to": configured, active, and carrying a well-formed chat id.
     *
     * Public because the operations dashboard counts the Classifications that
     * fail it, and a second copy of the rule there could disagree with the
     * routing it reports on.
     */
    public function routableGroupFor(?Classification $classification): ?IntakeGroup
    {
        if ($classification === null) {
            return null;
        }

        $classification->loadMissing('group');
        $group = $classification->group;

        return $group !== null && $group->is_active && $this->validChatId($group->telegram_chat_id)
            ? $group
            : null;
    }

    /**
     * Where a Classification's Senders' private conversations are relayed: the
     * relay group of each active Operator serving it (owner, 2026-10-22).
     *
     * An Operator links their own Telegram relay group (`relay_chat_id`, with
     * `relay_enabled`), and receives there — one topic per Sender — the
     * conversations of the Classifications they serve. This is the routing
     * from before 2026-10-16, restored at the owner's request; between those
     * dates conversations went to the Classification's Intake Group, and its
     * topics there answer nobody now.
     *
     * Read live from the Operators currently assigned (`operatorsFor()`:
     * active, with a chat, not disabled), never from a stored relay mapping.
     * An Operator whose relay is off or whose chat id is malformed is no
     * destination. Two Operators sharing one group are one destination — one
     * topic, one copy — and Operators with different groups each get the
     * conversation. None at all is the fail-closed answer: never the Intake
     * Group, never another Classification's, never `STARLINK_INTAKE_*`.
     *
     * The single authority for every relay direction (`RelayBotService`,
     * `IntakeTelegramClient`).
     *
     * @return list<array{chat_id:string,operator_id:int}>
     */
    public function relayDestinationsFor(?Classification $classification): array
    {
        $destinations = [];
        foreach ($this->operatorsFor($classification) as $operator) {
            $chatId = trim((string) $operator->relay_chat_id);
            // A person behind the row who may still act: an Operator row with
            // no user, or a disabled or deleted one, answers nobody.
            if ($operator->user === null || $operator->user->isDisabled()) {
                continue;
            }
            if (! $operator->relay_enabled || ! $this->validChatId($chatId) || isset($destinations[$chatId])) {
                continue;
            }
            $destinations[$chatId] = ['chat_id' => $chatId, 'operator_id' => (int) $operator->getKey()];
        }

        return array_values($destinations);
    }

    /** @return Collection<int,IntakeOperator> */
    public function operatorsForSender(IntakeSender $sender): Collection
    {
        $sender->loadMissing('classification.operators.user');

        return $this->operatorsFor($sender->classification);
    }

    /** @return Collection<int,IntakeOperator> */
    public function operatorsForSubmission(IntakeSubmission $submission): Collection
    {
        $submission->loadMissing('classification.operators.user', 'ownerOperator.user');

        $operators = $this->operatorsFor($submission->classification);
        if ($operators->isNotEmpty()) {
            return $operators;
        }

        return $this->activeOperator($submission->ownerOperator) === null
            ? collect()
            : collect([$submission->ownerOperator]);
    }

    /** @return Collection<int,IntakeOperator> */
    /**
     * The active operators serving a classification.
     *
     * There is no per-party fallback operator any more: the pivot is the only
     * assignment, so an unassigned classification returns nothing rather than
     * quietly routing to whoever the party happened to name.
     *
     * @return Collection<int,IntakeOperator>
     */
    public function operatorsFor(?Classification $classification): Collection
    {
        if ($classification === null) {
            return collect();
        }

        $classification->loadMissing('operators.user');

        return $classification->operators
            ->filter(fn (IntakeOperator $operator): bool => $this->activeOperator($operator) !== null)
            ->unique('id')
            ->values();
    }

    /**
     * Is this topic one of a Classification group's request topics — where the
     * request cards are posted, not a Sender's conversation?
     *
     * The relay hears every topic message in every forum the bot is in, the
     * Intake Groups included — and an Operator may link a group that is also
     * an Intake Group as their relay group. Ordinary talk in a request topic is
     * not a lost conversation, so it is told apart here rather than logged as
     * one.
     */
    public function isRequestTopic(string $chatId, int $topicId): bool
    {
        $configured = array_map('intval', array_filter(
            (array) $this->config->get('starlink_intake.threads', []),
            static fn ($id): bool => $id !== null && $id !== '',
        ));
        if (in_array($topicId, $configured, true)) {
            return IntakeGroup::query()->where('telegram_chat_id', $chatId)->exists();
        }

        return IntakeGroup::query()
            ->where('telegram_chat_id', $chatId)
            ->where(fn ($q) => $q->where('thread_new_activation', $topicId)
                ->orWhere('thread_fault', $topicId)
                ->orWhere('thread_password_change', $topicId)
                ->orWhere('thread_violations', $topicId))
            ->exists();
    }

    /**
     * The Operator a newly filed request belongs to without anybody claiming
     * it: the Classification's ONLY eligible Operator — or none.
     *
     * One eligible Operator owns it automatically: there is nobody to compete
     * with, and a claim button would be a tap that decides nothing. With two or
     * more it is filed with no owner and offered to each of them; the first to
     * claim it owns it (owner, 2026-10-22, `RequestClaimService`). This
     * replaced `primaryOperatorFor()`, which took the first of several — the
     * system silently deciding whose a request was.
     *
     * Eligible: active, with a chat, and a user who may still act.
     */
    public function autoOwnerFor(?Classification $classification): ?IntakeOperator
    {
        $eligible = $this->operatorsFor($classification)
            ->filter(fn (IntakeOperator $operator): bool => $operator->user !== null && ! $operator->user->isDisabled())
            ->values();

        return $eligible->count() === 1 ? $eligible->first() : null;
    }

    private function configuredThread(string $command): ?int
    {
        $id = $this->config->get("starlink_intake.threads.{$command}");

        return $id === null || $id === '' ? null : (int) $id;
    }

    private function groupThread(IntakeGroup $group, string $command): ?int
    {
        $value = match ($command) {
            'new_activation' => $group->thread_new_activation,
            'fault' => $group->thread_fault,
            'password_change' => $group->thread_password_change,
            'violations' => $group->thread_violations,
            /*
             * The three newer types have no per-group thread column.
             *
             * Null routes them to the group's general thread, which is where an
             * unconfigured type has always gone. Adding three columns to
             * `intake_groups` for threads nobody has asked for would be schema
             * for a decision that has not been made — the config-level
             * `threads.*` keys already allow a global one.
             */
            default => null,
        };

        return $value === null ? null : (int) $value;
    }

    private function validChatId(?string $chatId): bool
    {
        return is_string($chatId) && preg_match('/^-?\d{1,32}$/', $chatId) === 1;
    }

    private function activeOperator(?IntakeOperator $operator): ?IntakeOperator
    {
        if ($operator === null || ! $operator->is_active || $operator->telegram_id === '') {
            return null;
        }

        if ($operator->relationLoaded('user') && $operator->user?->disabled_at !== null) {
            return null;
        }

        return $operator;
    }
}
