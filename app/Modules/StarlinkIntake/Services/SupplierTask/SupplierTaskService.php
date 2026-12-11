<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\SupplierTask;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Exceptions\SupplierTaskRefused;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSupplierHandoff;
use App\Modules\StarlinkIntake\Models\IntakeSupplierTask as Task;
use App\Modules\StarlinkIntake\Services\ActivationAuthorizationService;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityBoundIntakeGate;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestDestinationService;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\OperatorSupplierHandoffFlow;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffEligibility;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * «طلبات المورد»: an Operator asks the supplier to pay an account («💳 طلب
 * دفع») or to put a payment card on it («💳 إضافة بطاقة للحساب»), and the
 * supplier answers.
 *
 * ## What a supplier task is not
 *
 * Not an intake request: no requester, no menu entry for a Sender, no
 * Supervisor approval, no `intake_submissions` row, no conversion. And it
 * moves nothing: not the account's service status, package or financial
 * status, not any request's lifecycle. It is the task and its outcome. The
 * supplier does the work on Starlink; LEVANT records that it was asked and
 * what they answered — and never a card number (`PaymentCardNumberGuard`).
 *
 * ## Who may ask
 *
 * An ACTIVE Intake Operator, about an account in a Classification they
 * operate, decided again here under the Operator's row lock whatever surface
 * asked (the Operator bot's «/مورد» flow or the Request Center), after the
 * surface resolved the device through the canonical existing-account
 * resolver. An account that does not exist and one outside the Operator's
 * Classifications are the same refusal (`account_not_matched`), so the
 * endpoint cannot be used to discover another Classification's devices.
 *
 * ## Who may answer
 *
 * Only a platform user holding `activations.process`, identified by the
 * Telegram chat that pressed the card's button — the supplier's authority on
 * every card in that group. The button's token is checked against the stored
 * hash; an answered task refuses every button, including a replay of its own.
 * «✅» settles it `done`; «❌» needs the supplier's reason in a private chat
 * and settles it `not_done`. Either way the requesting Operator is told.
 *
 * ## Lock order
 *
 * Task row, then the supplier's user row (`lockProcessor()`), then a
 * delivery row. The supplier's user row is locked before any open-question
 * check, so two «❌» presses of one supplier — on a task and on a handoff —
 * serialise and the second sees the first's note.
 */
final readonly class SupplierTaskService
{
    public const NOTE_PROMPT_TTL_MINUTES = 30;

    public const CHANNEL_WEB = 'web';

    public const CHANNEL_TELEGRAM = 'telegram';

    private const CANCEL = ['/الغاء', '/إلغاء', '/cancel'];

    public function __construct(
        private OperatorHierarchyScopeResolver $scope,
        private RequestDestinationService $destinations,
        private EntityBoundIntakeGate $entityBound,
        private SupplierHandoffEligibility $destination,
        private ActivationAuthorizationService $processors,
        private ActivationWorkflowService $activation,
        private SupplierTaskDeliveryService $deliveries,
        private SupplierTaskCopy $copy,
        private IntakeTelegramClient $telegram,
        private AuditLogger $audit,
    ) {}

    // ---- the Operator asks -------------------------------------------------------------

    /**
     * @throws SupplierTaskRefused
     */
    public function create(User $actor, int $accountId, string $type, ?string $note, string $channel): Task
    {
        $note = $note === null ? null : trim($note);
        $note = $note === '' ? null : $note;
        if (! in_array($type, Task::TYPES, true)) {
            throw $this->refuse($actor, 'validation_error', 'invalid_type', $channel);
        }
        if ($note !== null && mb_strlen($note) > SupplierTaskCopy::NOTE_MAX) {
            throw $this->refuse($actor, 'validation_error', 'note_too_long', $channel);
        }
        if (PaymentCardNumberGuard::contains($note)) {
            throw $this->refuse($actor, 'validation_error', 'card_number', $channel);
        }

        try {
            $task = DB::transaction(function () use ($actor, $accountId, $type, $note, $channel): Task {
                // The Operator, re-read and locked: a deactivation or a
                // removed Classification since the page loaded wins.
                $operator = IntakeOperator::query()->where('user_id', $actor->id)->lockForUpdate()->first();
                $user = User::query()->find($actor->id);
                if ($operator === null || ! $operator->is_active || $user === null || $user->isDisabled()) {
                    throw new SupplierTaskRefused('permission_denied', 'not_active_operator');
                }
                $account = StarlinkAccount::query()->find($accountId);
                if ($account === null) {
                    throw new SupplierTaskRefused('account_not_matched', 'account_missing');
                }
                $classificationId = $account->classification_id === null ? null : (int) $account->classification_id;
                if (! $this->scope->canAccessClassification($user, $classificationId)) {
                    // The same answer as a device that does not exist.
                    throw new SupplierTaskRefused('account_not_matched', 'out_of_scope');
                }
                if (! $this->destination->supplierDestinationReady()) {
                    throw new SupplierTaskRefused('supplier_destination_missing', 'supplier_destination_missing');
                }

                $task = new Task;
                $task->forceFill([
                    'public_id' => (string) Str::ulid(),
                    'type' => $type,
                    'starlink_account_id' => $account->id,
                    'account_number' => (string) $account->account_number,
                    'classification_id' => $classificationId,
                    'note' => $note,
                    'status' => Task::STATUS_OPEN,
                    'open_slot' => 1,
                    'channel' => $channel,
                    'requested_by_user_id' => $user->id,
                    'requested_by_operator_id' => $operator->id,
                    // Unusable until the card is claimed: the claim mints the
                    // token the buttons carry and replaces this hash.
                    'action_token_hash' => hash('sha256', 'unissued:'.bin2hex(random_bytes(16))),
                ])->save();
                $this->deliveries->planSupplierLocked($task);

                $this->audit->success('starlink-intake', 'intake.supplier_task.created', $user, [
                    'task_id' => $task->id,
                    'type' => $type,
                    'account_id' => $account->id,
                    'classification_id' => $classificationId,
                    // The length, never the words: free text about a customer.
                    'note_length' => $note === null ? 0 : mb_strlen($note),
                    'channel' => $channel,
                ]);

                return $task;
            }, 3);
        } catch (SupplierTaskRefused $refused) {
            throw $this->refuse($actor, $refused->codeName, $refused->reason, $channel);
        } catch (UniqueConstraintViolationException) {
            // One open task per account and type: the same request is already
            // waiting on the supplier.
            throw $this->refuse($actor, 'supplier_task_exists', 'already_open', $channel);
        }

        $this->deliveries->deliverFor($task);

        return $task->fresh() ?? $task;
    }

    /**
     * The web's entry: the device as the Operator typed it — number, serial,
     * KIT, UT or ACC — resolved by `RequestDestinationService`, the one
     * existing-account resolver every request type uses (the bot reaches it
     * through `DeviceIdentifierStep`), then `create()`. Asked who the actor
     * is FIRST, so somebody who is not an active Operator cannot use the
     * resolver to learn which devices exist; a device that does not resolve
     * and one outside the Operator's Classifications answer alike.
     *
     * @throws SupplierTaskRefused
     */
    public function createByIdentifier(User $actor, string $identifier, string $type, ?string $note, string $channel): Task
    {
        if ($this->scope->operatorFor($actor->fresh()) === null) {
            throw $this->refuse($actor, 'permission_denied', 'not_active_operator', $channel);
        }
        if (! $this->entityBound->enabled()) {
            // The bot's `DeviceIdentifierStep` refuses here too: with the
            // flag off the resolver is not the authority, and the two
            // surfaces must not disagree about which devices can be asked.
            throw $this->refuse($actor, 'entity_bound_disabled', 'entity_bound_disabled', $channel);
        }
        $target = $this->destinations->resolveExistingAccount($actor, trim($identifier))->target;
        if ($target === null) {
            throw $this->refuse($actor, 'account_not_matched', 'device_unresolved', $channel);
        }

        return $this->create($actor, (int) $target->account->id, $type, $note, $channel);
    }

    /**
     * Whether this Operator may ask the supplier about this account — the
     * unlocked preview the bot asks once the device resolved, so nobody is
     * walked through a type and a note for an account `create()` will refuse.
     * The same answer for "no such account" and "not yours".
     */
    public function mayAskAbout(User $actor, StarlinkAccount $account): bool
    {
        $user = $actor->fresh();

        return $this->scope->operatorFor($user) !== null
            && $this->scope->canAccessClassification($user, $account->classification_id === null ? null : (int) $account->classification_id);
    }

    public function supplierDestinationReady(): bool
    {
        return $this->destination->supplierDestinationReady();
    }

    // ---- the Operator withdraws it -----------------------------------------------------

    /**
     * «سحب الطلب»: an open task ends without the supplier — a card that never
     * reached the group, one the supplier ignored, a question no longer
     * needed. Without it an open task held its account's slot for that type
     * for ever: `UNIQUE (starlink_account_id, type, open_slot)` refused every
     * later ask and nothing could free it.
     *
     * An ACTIVE Operator, re-read and locked — not only the one who asked,
     * who may have left — who either holds the TASK's Classification (retired
     * ones included: in-flight work in a branch retired since is still
     * somebody's to end) or operates the ACCOUNT's Classification now (an
     * account moved to another branch, whose open task would otherwise block
     * that branch's Operators with `supplier_task_exists` for ever). Unknown,
     * anybody else's and a malformed id answer alike. The task becomes `cancelled` (decided by the
     * withdrawer) and its slot and any open «❌» reason are freed; every
     * button already sent then meets the one guard every answer passes — an
     * OPEN task under its row lock — and is told the task was withdrawn. A
     * supplier card still owed is superseded and a sent one is edited to say
     * so. Nobody is notified — the withdrawer is the one Operator who would
     * be.
     *
     * @throws SupplierTaskRefused
     */
    public function withdraw(User $actor, string $publicId, string $channel): Task
    {
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $publicId) !== 1) {
            throw $this->refuse($actor, 'supplier_task_not_found', 'malformed_id', $channel);
        }

        try {
            [$task, $writer] = DB::transaction(function () use ($actor, $publicId, $channel): array {
                // The Operator row first, as `create()` takes it, then the task:
                // no decision locks the task before an Operator row.
                $operator = IntakeOperator::query()->where('user_id', $actor->id)->lockForUpdate()->first();
                $user = User::query()->find($actor->id);
                if ($operator === null || ! $operator->is_active || $user === null || $user->isDisabled()) {
                    throw new SupplierTaskRefused('permission_denied', 'not_active_operator');
                }
                $task = Task::query()->where('public_id', $publicId)->lockForUpdate()->first();
                if ($task === null || ! $this->mayWithdraw($user, $task)) {
                    throw new SupplierTaskRefused('supplier_task_not_found', $task === null ? 'task_missing' : 'out_of_scope');
                }
                if (! $task->isOpen()) {
                    throw new SupplierTaskRefused('state_conflict', 'not_open');
                }

                // A colleague mid-way through a «❌» reason is told it is moot.
                $writer = $task->note_prompt_open === 1 ? $task->note_prompt_chat_id : null;
                $this->close($task, Task::STATUS_CANCELLED, $user->id, null);
                $this->deliveries->supersedeOwedSupplierCardLocked($task, 'task_withdrawn');
                $this->audit->success('starlink-intake', 'intake.supplier_task.withdrawn', $user, [
                    'task_id' => $task->id,
                    'type' => $task->type,
                    'channel' => $channel,
                ]);

                return [$task, $writer];
            }, 3);
        } catch (SupplierTaskRefused $refused) {
            throw $this->refuse($actor, $refused->codeName, $refused->reason, $channel);
        }

        $this->announce($task->id, $writer);

        return $task->fresh() ?? $task;
    }

    /** The withdrawal authority — see `withdraw()`. One rule for the decision and the page's hint. */
    public function mayWithdraw(User $user, Task $task): bool
    {
        if ($this->scope->holdsClassification($user, $task->classification_id === null ? null : (int) $task->classification_id)) {
            return true;
        }
        $current = $task->starlink_account_id === null ? null
            : StarlinkAccount::query()->whereKey($task->starlink_account_id)->value('classification_id');

        return $current !== null && $this->scope->canAccessClassification($user, (int) $current);
    }

    // ---- the supplier answers «✅» -----------------------------------------------------

    /** @return string one of done, decided, withdrawn, unauthorized, invalid */
    public function resolve(string $token, string $telegramActor): string
    {
        [$code, $taskId, $writer] = $this->decideLocked($token, $telegramActor, function (Task $task, User $actor, string $telegramActor): array {
            // A colleague mid-way through a «❌» reason is told it is moot.
            $writer = $task->note_prompt_open === 1 && $task->note_prompt_chat_id !== $telegramActor ? $task->note_prompt_chat_id : null;
            $this->close($task, Task::STATUS_DONE, $actor->id, null);
            $this->deliveries->planOperatorLocked($task);
            $this->audit->success('starlink-intake', 'intake.supplier_task.resolved', $actor, [
                'task_id' => $task->id,
                'type' => $task->type,
            ]);

            return ['done', $task->id, $writer];
        });

        if ($code === 'done' && $taskId !== null) {
            $this->announce($taskId, $writer);
        }

        return $code;
    }

    // ---- the supplier answers «❌», and says why ---------------------------------------

    /**
     * Opens the private reason the «no» needs. Nothing is decided yet.
     *
     * @return string note_requested, note_open, note_taken, activation_prompt_open, operator_prompt_open, dm_failed, decided, withdrawn, unauthorized, invalid
     */
    public function requestNote(string $token, string $telegramActor): string
    {
        // Before any lock, as the handoff does: an abandoned reason must not
        // hold this chat's one open-note slot.
        $this->releaseExpiredNoteFor($telegramActor);

        try {
            [$code, $taskId] = $this->decideLocked($token, $telegramActor, function (Task $task, User $actor, string $telegramActor): array {
                // Checked under the supplier's own row lock, so a «❌» on a
                // handoff pressed at the same moment serialises with this one.
                $question = $this->openQuestionIn($telegramActor, $task);
                if ($question !== null) {
                    return [$question, null, null];
                }

                $task->forceFill([
                    'note_prompt_user_id' => $actor->id,
                    'note_prompt_chat_id' => $telegramActor,
                    'note_prompt_open' => 1,
                    'note_prompt_state' => Task::PROMPT_SENDING,
                    'note_prompt_expires_at' => now()->addMinutes(self::NOTE_PROMPT_TTL_MINUTES),
                ])->save();
                $this->audit->success('starlink-intake', 'intake.supplier_task.note_prompt_opened', $actor, ['task_id' => $task->id]);

                return ['opened', $task->id, null];
            });
        } catch (UniqueConstraintViolationException) {
            return 'note_open';
        }

        if ($code !== 'opened' || $taskId === null) {
            return $code;
        }

        $task = Task::query()->find($taskId);
        if ($task === null) {
            return 'invalid';
        }
        try {
            $sent = $this->telegram->sendMessageDetailed($telegramActor, $this->copy->notePrompt($task));
            $ok = $sent->ok && $sent->messageId !== null;
        } catch (Throwable $e) {
            report($e);
            $ok = false;
        }

        return $this->confirmNotePrompt($task->id, $telegramActor, $ok) ? 'note_requested' : 'dm_failed';
    }

    /**
     * A private message from a supplier: the reason, a cancel, or nothing of ours.
     *
     * @return string|null the reply to send, or null when this chat has no reason open
     */
    public function receiveNote(string $chatId, string $text): ?string
    {
        if (preg_match('/^\d{1,32}$/', $chatId) !== 1) {
            return null;
        }
        $open = Task::query()->where('note_prompt_chat_id', $chatId)->where('note_prompt_open', 1)->first();
        if ($open === null) {
            return null;
        }
        if ($this->expired($open)) {
            $this->releaseNote($open->id, $chatId, 'expired');

            return $this->copy->noteGone();
        }
        if ($open->note_prompt_state !== Task::PROMPT_AWAITING) {
            return $this->copy->noteInvalid();
        }

        $trimmed = trim($text);
        if (in_array(mb_strtolower($trimmed), self::CANCEL, true)) {
            $this->releaseNote($open->id, $chatId, 'cancelled');

            return $this->copy->noteCancelled();
        }
        if (mb_strlen($trimmed) < SupplierTaskCopy::REASON_MIN || mb_strlen($trimmed) > SupplierTaskCopy::REASON_MAX) {
            return $this->copy->noteInvalid();
        }
        if (PaymentCardNumberGuard::contains($trimmed)) {
            // Asked again, and nothing of it kept: not the task, not the
            // audit row, not the Operator's notice.
            return $this->copy->noteCarriesCard();
        }

        $outcome = DB::transaction(function () use ($open, $chatId, $trimmed): string {
            $task = Task::query()->whereKey($open->id)->lockForUpdate()->first();
            if ($task === null || ! $task->isOpen() || $task->note_prompt_open !== 1 || $task->note_prompt_chat_id !== $chatId
                || $task->note_prompt_state !== Task::PROMPT_AWAITING || $this->expired($task)) {
                return 'gone';
            }
            $actor = $this->processors->lockProcessor($chatId);
            if ($actor === null) {
                $this->clearPrompt($task);
                $this->audit->denied('starlink-intake', 'intake.supplier_task.callback_denied', null, ['task_id' => $task->id]);

                return 'unauthorized';
            }

            $this->close($task, Task::STATUS_NOT_DONE, $actor->id, $trimmed);
            $this->deliveries->planOperatorLocked($task);
            $this->audit->success('starlink-intake', 'intake.supplier_task.unresolved', $actor, [
                'task_id' => $task->id,
                'type' => $task->type,
                'note_length' => mb_strlen($trimmed),
            ]);

            return 'not_done';
        }, 3);

        if ($outcome !== 'not_done') {
            return $outcome === 'unauthorized' ? $this->copy->callbackAnswer('unauthorized') : $this->copy->noteGone();
        }
        $this->announce($open->id, null);

        return $this->copy->noteSaved();
    }

    /** The expired open reasons, released — the recovery's pass. */
    public function releaseExpiredNotes(): int
    {
        $ids = Task::query()->where('note_prompt_open', 1)->where('note_prompt_expires_at', '<=', now())->pluck('id');
        $released = 0;
        foreach ($ids as $id) {
            $released += $this->releaseNote((int) $id, null, 'expired') ? 1 : 0;
        }

        return $released;
    }

    /**
     * Whether this chat is writing a supplier task's «❌» reason right now —
     * asked by every other private question before it opens (a handoff note,
     * an activation failure reason, the Operator's own prompts), because the
     * dispatcher reads this reason before them and would take their answer.
     */
    public static function noteOpenIn(string $chatId): bool
    {
        return Task::query()
            ->where('note_prompt_chat_id', $chatId)
            ->where('note_prompt_open', 1)
            ->where('note_prompt_expires_at', '>', now())
            ->exists();
    }

    // ---- shared ------------------------------------------------------------------------

    /**
     * Resolves the token to its task, locks it, locks the presser as a
     * processor, and runs `$work` only on an OPEN task whose CURRENT token
     * this is.
     *
     * @param  callable(Task,User,string):array{0:string,1:?int,2:?string}  $work
     * @return array{0:string,1:?int,2:?string} outcome code, task id, a chat to tell
     */
    private function decideLocked(string $token, string $telegramActor, callable $work): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $token) !== 1 || preg_match('/^\d{1,32}$/', $telegramActor) !== 1) {
            return ['invalid', null, null];
        }
        $hash = hash('sha256', $token);
        $found = Task::query()->where('action_token_hash', $hash)->value('id');
        if ($found === null) {
            return ['invalid', null, null];
        }

        return DB::transaction(function () use ($found, $hash, $work, $telegramActor): array {
            $task = Task::query()->whereKey($found)->lockForUpdate()->first();
            if ($task === null || $task->action_token_hash !== $hash) {
                return ['invalid', null, null];
            }
            if (! $task->isOpen()) {
                $this->audit->denied('starlink-intake', 'intake.supplier_task.callback_stale', null, ['task_id' => $task->id]);

                return [$task->status === Task::STATUS_CANCELLED ? 'withdrawn' : 'decided', null, null];
            }
            $actor = $this->processors->lockProcessor($telegramActor);
            if ($actor === null) {
                $this->audit->denied('starlink-intake', 'intake.supplier_task.callback_denied', null, ['task_id' => $task->id]);

                return ['unauthorized', null, null];
            }

            return $work($task, $actor, $telegramActor);
        }, 3);
    }

    /** Another private question this supplier's chat must answer first, or null. */
    private function openQuestionIn(string $chatId, Task $task): ?string
    {
        if ($this->activation->readyPromptFor($chatId) !== null) {
            return 'activation_prompt_open';
        }
        if (OperatorSupplierHandoffFlow::reasonOpenIn($chatId) || SupplierTaskOperatorFlow::openIn($chatId)) {
            // The same person is also an Operator mid-way through a prompt
            // that this reason would be read before.
            return 'operator_prompt_open';
        }
        if ($task->note_prompt_open === 1 && ! $this->expired($task)) {
            return $task->note_prompt_chat_id === $chatId ? 'note_open' : 'note_taken';
        }
        $handoffNote = IntakeSupplierHandoff::query()->where('note_prompt_chat_id', $chatId)->where('note_prompt_open', 1)
            ->where('note_prompt_expires_at', '>', now())->exists();
        $otherTaskNote = Task::query()->where('note_prompt_chat_id', $chatId)->where('note_prompt_open', 1)->whereKeyNot($task->id)->exists();

        return $handoffNote || $otherTaskNote ? 'note_open' : null;
    }

    private function close(Task $task, string $status, int $userId, ?string $note): void
    {
        $task->forceFill([
            'status' => $status,
            'open_slot' => null,
            'decided_by_user_id' => $userId,
            'decided_at' => now(),
            'outcome_note' => $note,
            'note_prompt_open' => null,
            'note_prompt_state' => null,
            'note_prompt_expires_at' => null,
        ])->save();
    }

    /** After an answer committed: retire the card, tell the Operator, and a moot writer. */
    private function announce(int $taskId, ?string $writer): void
    {
        $task = Task::query()->find($taskId);
        if ($task === null) {
            return;
        }
        $this->deliveries->retireSupplierCard($task);
        $this->deliveries->deliverFor($task);
        if ($writer !== null) {
            try {
                $this->telegram->sendMessage($writer, $this->copy->noteGone());
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    private function confirmNotePrompt(int $taskId, string $chatId, bool $sent): bool
    {
        return DB::transaction(function () use ($taskId, $chatId, $sent): bool {
            $task = Task::query()->whereKey($taskId)->lockForUpdate()->first();
            if ($task === null || $task->note_prompt_open !== 1 || $task->note_prompt_chat_id !== $chatId
                || $task->note_prompt_state !== Task::PROMPT_SENDING) {
                return false;
            }
            if (! $sent) {
                $this->clearPrompt($task);
                $this->audit->error('starlink-intake', 'intake.supplier_task.note_prompt_failed', null, ['task_id' => $task->id]);

                return false;
            }
            $task->forceFill(['note_prompt_state' => Task::PROMPT_AWAITING])->save();

            return true;
        }, 3);
    }

    private function releaseNote(int $taskId, ?string $chatId, string $why): bool
    {
        return DB::transaction(function () use ($taskId, $chatId, $why): bool {
            $task = Task::query()->whereKey($taskId)->lockForUpdate()->first();
            if ($task === null || $task->note_prompt_open !== 1
                || ($chatId !== null && $task->note_prompt_chat_id !== $chatId)
                || ($why === 'expired' && ! $this->expired($task))) {
                return false;
            }
            $this->clearPrompt($task);
            $this->audit->success('starlink-intake', "intake.supplier_task.note_prompt_{$why}", null, ['task_id' => $task->id]);

            return true;
        }, 3);
    }

    /** One statement, outside any task lock — see `requestNote()`. */
    private function releaseExpiredNoteFor(string $chatId): void
    {
        if (preg_match('/^\d{1,32}$/', $chatId) !== 1) {
            return;
        }

        Task::query()
            ->where('note_prompt_chat_id', $chatId)
            ->where('note_prompt_open', 1)
            ->where('note_prompt_expires_at', '<=', now())
            ->update(['note_prompt_open' => null, 'note_prompt_state' => null, 'note_prompt_expires_at' => null, 'updated_at' => now()]);
    }

    private function clearPrompt(Task $task): void
    {
        $task->forceFill([
            'note_prompt_open' => null,
            'note_prompt_state' => null,
            'note_prompt_expires_at' => null,
        ])->save();
    }

    private function expired(Task $task): bool
    {
        return $task->note_prompt_expires_at === null || $task->note_prompt_expires_at->lte(now());
    }

    private function refuse(User $actor, string $code, string $reason, string $channel): SupplierTaskRefused
    {
        $this->audit->denied('starlink-intake', 'intake.supplier_task.denied', $actor, [
            'reason' => $reason,
            'channel' => $channel,
        ]);

        return new SupplierTaskRefused($code, $reason);
    }
}
