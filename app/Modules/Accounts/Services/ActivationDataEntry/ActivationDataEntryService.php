<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ActivationDataEntry;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Exceptions\ProviderWriteRefused;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderDetailsWriter;
use App\Modules\Accounts\ValueObjects\AccountNumber;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Writing one provider block onto the account it names.
 *
 * The one entry point for both surfaces. The Telegram handler resolves an
 * identity and hands the text here; a future web form would do the same. Every
 * rule lives here rather than in either caller, because a rule in a caller is a
 * rule the other caller does not have.
 *
 * ## Authorisation is re-decided here
 *
 * Not trusted from the handler. `apply()` is reachable from a console command
 * and from a test, and "the bot already checked" is exactly the assumption that
 * makes a direct call a privilege escalation. The actor must hold
 * `accounts.activation-data-entry.manage` and must not be disabled, checked
 * against a re-read row.
 *
 * ## Matching, and why every near-miss is a refusal
 *
 * The alias resolves to one operational number, and that number must name
 * exactly one account. Zero is a message about something we do not have.
 * Several is a data problem nobody should paper over by choosing. And the
 * device type implied by the alias must agree with the account's own — a mini
 * alias against a standard account means the two disagree about what this
 * account is, and writing a serial number into it would make one of them right
 * by accident.
 *
 * ## One transaction, or nothing
 *
 * The account row and the work item move together, both locked. A message that
 * fails halfway would leave an account with three of ten fields and a task
 * still open, and the next attempt would have nothing to tell it which three.
 * The provider writer's own refusals — an identifier another account holds, an
 * activation that owns this one right now — arrive before anything is written
 * and are answered as refusals under their own codes; the item stays pending.
 *
 * ## Replay
 *
 * A second identical message is not an error — Telegram retries, and people
 * resend. It is answered as already completed and changes nothing. A *different*
 * message for a completed task is the same answer: whatever was entered was
 * entered by somebody who was looking at the provider's page, and silently
 * overwriting it with a later paste is how a correction becomes a corruption.
 * Reopening a completed item is a deliberate act and there is no method for it
 * here.
 *
 * That now includes an item closed by hand through `complete()`: a block naming
 * it afterwards is answered `already_completed` and writes nothing, so the
 * account keeps whatever it had. Closing an item by hand is therefore a
 * statement that no block is coming for it. It is visible rather than silent —
 * the sender is told the item was already completed, and the audit says who
 * closed it and when.
 */
final readonly class ActivationDataEntryService
{
    public const ERR_PERMISSION_DENIED = 'permission_denied';

    public const ERR_ACCOUNT_NOT_MATCHED = 'account_not_matched';

    public const ERR_TYPE_MISMATCH = 'account_type_mismatch';

    public const ERR_NO_PENDING_TASK = 'no_pending_task';

    public const ERR_TASK_NOT_FOUND = 'task_not_found';

    public const RESULT_COMPLETED = 'completed';

    public const RESULT_ALREADY_COMPLETED = 'already_completed';

    /**
     * The item was superseded by a newer Starlink reading
     * (`DataEntryTaskSupersession`): nothing is written, by a block or by
     * hand — entering it would record a state the estate no longer has.
     */
    public const RESULT_SUPERSEDED = 'superseded';

    public const ERR_TASK_SUPERSEDED = 'task_superseded';

    private const MODULE = 'accounts';

    public function __construct(
        private StructuredBlockParser $parser,
        private KunyaResolver $kunya,
        private PlatformPermissionService $permissions,
        private AuditLogger $audit,
        private ProviderDetailsWriter $accounts,
        private DataEntryTaskCompleter $tasks,
    ) {}

    /**
     * Apply a block on behalf of an actor.
     *
     * @return array{status:string, account_number:?string, error:?string}
     */
    public function apply(User $actor, string $block): array
    {
        if (! $this->mayEnterData($actor)) {
            // Audited without the block and without the account, because at
            // this point neither has been established and recording a guess is
            // worse than recording nothing.
            $this->audit->denied(self::MODULE, 'activation.data_entry.denied', $actor, [
                'reason' => self::ERR_PERMISSION_DENIED,
            ]);

            return $this->fail(self::ERR_PERMISSION_DENIED);
        }

        try {
            $details = $this->parser->parse($block);
            $number = $this->kunya->resolve($details->kunya);
        } catch (InvalidArgumentException $e) {
            // The reason is a short code the parser chose, never the text that
            // produced it.
            $this->audit->denied(self::MODULE, 'activation.data_entry.rejected', $actor, [
                'reason' => $e->getMessage(),
                // A hash, so two attempts at the same block are recognisable as
                // a retry without the block being stored anywhere.
                'payload_hash' => $this->hash($block),
            ]);

            return $this->fail($e->getMessage());
        }

        return DB::transaction(function () use ($actor, $details, $number, $block): array {
            $accounts = StarlinkAccount::query()
                ->where('account_number', $number->value)
                ->lockForUpdate()
                ->get();

            if ($accounts->count() !== 1) {
                // Zero and several, deliberately one answer. "No such account"
                // and "two accounts share a number" are both states in which
                // writing would be wrong, and the difference is an operator's
                // problem rather than the sender's.
                return $this->refuse($actor, self::ERR_ACCOUNT_NOT_MATCHED, $number, $block, [
                    'matches' => $accounts->count(),
                ]);
            }

            /** @var StarlinkAccount $account */
            $account = $accounts->first();

            if (! $this->typeAgrees($account, $number)) {
                return $this->refuse($actor, self::ERR_TYPE_MISMATCH, $number, $block, []);
            }

            // The newest PENDING item — `DataEntryTaskCompleter` holds the
            // rule, shared with direct provider sync.
            $task = $this->tasks->pendingFor($account);

            if ($task === null) {
                $finished = $this->tasks->latestFor($account);

                if ($finished === null) {
                    return $this->refuse($actor, self::ERR_NO_PENDING_TASK, $number, $block, []);
                }

                if ($finished->isSuperseded()) {
                    // A newer Starlink reading made it stale; a block written
                    // from the older one must not land on the account.
                    $this->audit->denied(self::MODULE, 'activation.data_entry.superseded_refused', $actor, [
                        'starlink_account_id' => (int) $account->getKey(),
                        'activation_data_entry_task_id' => (int) $finished->getKey(),
                        'payload_hash' => $this->hash($block),
                    ]);

                    return [
                        'status' => self::RESULT_SUPERSEDED,
                        'account_number' => $account->account_number,
                        'error' => null,
                    ];
                }

                /*
                 * Already done, and that is an answer rather than a failure.
                 *
                 * Nothing is written and nothing is compared: a later block
                 * that disagrees with what was entered is not evidence that the
                 * later one is right. Whoever entered it was reading the
                 * provider's page at the time; a correction is a deliberate act
                 * somebody makes on the account, not a side effect of resending
                 * a message.
                 */
                $this->audit->success(self::MODULE, 'activation.data_entry.replayed', $actor, [
                    'starlink_account_id' => (int) $account->getKey(),
                    'activation_data_entry_task_id' => (int) $finished->getKey(),
                    'payload_hash' => $this->hash($block),
                ]);

                return [
                    'status' => self::RESULT_ALREADY_COMPLETED,
                    'account_number' => $account->account_number,
                    'error' => null,
                ];
            }

            try {
                $this->write($account, $details, $actor);
            } catch (ProviderWriteRefused $refused) {
                /*
                 * The writer refused before anything landed — another account
                 * holds an identifier, or an activation owns this one right
                 * now. A clean refusal under its own code, not an exception
                 * out of the bot: nothing on the account moved and the item
                 * stays pending for the next attempt.
                 *
                 * The conflicting account is recorded by id for whoever
                 * reconciles it. It is never put in the reply, which this
                 * channel sends to a third party's servers.
                 */
                return $this->refuse($actor, $refused->code(), $number, $block, array_filter([
                    'column' => $refused->column,
                    'conflicting_account_id' => $refused->conflictingAccountId,
                ], static fn ($value): bool => $value !== null));
            }

            $this->tasks->complete($task, $actor);

            $this->audit->success(self::MODULE, 'activation.data_entry.completed', $actor, [
                'starlink_account_id' => (int) $account->getKey(),
                'activation_data_entry_task_id' => (int) $task->getKey(),
                // Which fields, never their values.
                'fields' => $details->changedFieldKeys(),
                'payload_hash' => $this->hash($block),
            ]);

            return [
                'status' => self::RESULT_COMPLETED,
                'account_number' => $account->account_number,
                'error' => null,
            ];
        }, 3);
    }

    /**
     * Close one queue item by hand, without a provider block.
     *
     * The queue had a «مكتملة» tab and no way to reach it from the page: the only
     * thing that ever completed a task was `apply()`, and `apply()` needs the
     * structured message. So an item finished any other way — the details were
     * entered directly at the provider, the account turned out not to need them,
     * the message never came back — stayed in «قيد الانتظار» for good.
     *
     * This writes **only the work item**. No account column is touched: no
     * `service_status`, no allocation or availability column, no activation job,
     * no request, no hierarchy. There is nothing to write — the caller supplied
     * no provider details, and inventing an account change from a button that
     * says "done" is exactly how an unrelated field gets overloaded. `apply()`
     * remains the one path that writes provider data, through the one writer
     * allowed to.
     *
     * Idempotent under a row lock: a double-click, a retried request or two
     * people clicking at once produce one completion, one timestamp and one
     * actor. The second answer is a success reporting `already_completed`, and
     * it neither re-stamps `completed_at` nor re-attributes `completed_by` —
     * whoever finished it is who finished it.
     *
     * @return array{status:string, task:?ActivationDataEntryTask, error:?string}
     */
    public function complete(User $actor, int $taskId): array
    {
        if (! $this->mayEnterData($actor)) {
            $this->audit->denied(self::MODULE, 'activation.data_entry.denied', $actor, [
                'reason' => self::ERR_PERMISSION_DENIED,
                'activation_data_entry_task_id' => $taskId,
            ]);

            return ['status' => 'rejected', 'task' => null, 'error' => self::ERR_PERMISSION_DENIED];
        }

        return DB::transaction(function () use ($actor, $taskId): array {
            $task = ActivationDataEntryTask::query()->lockForUpdate()->find($taskId);
            if ($task === null) {
                return ['status' => 'rejected', 'task' => null, 'error' => self::ERR_TASK_NOT_FOUND];
            }

            if ($task->isSuperseded()) {
                // A newer Starlink reading took it out of the queue; marking it
                // done by hand now would claim work nobody did. Whichever of
                // this and the sync committed first decided.
                $this->audit->denied(self::MODULE, 'activation.data_entry.marked_complete', $actor, [
                    'starlink_account_id' => (int) $task->starlink_account_id,
                    'activation_data_entry_task_id' => (int) $task->getKey(),
                    'reason' => self::ERR_TASK_SUPERSEDED,
                ]);

                return ['status' => 'rejected', 'task' => $task, 'error' => self::ERR_TASK_SUPERSEDED];
            }

            $already = ! $task->isPending();
            if (! $already) {
                $task->forceFill([
                    'status' => ActivationDataEntryTask::STATUS_COMPLETED,
                    'completed_at' => now(),
                    'completed_by_user_id' => $actor->getKey(),
                ])->save();
            }

            /*
             * One action name for both outcomes, with a flag, rather than the
             * completed/replayed pair `apply()` uses. Those two carry genuinely
             * different metadata — a payload hash and a field list against
             * nothing at all. Here the two cases differ by one bit, and two
             * names for one bit is a second thing to grep for.
             */
            $this->audit->success(self::MODULE, 'activation.data_entry.marked_complete', $actor, [
                'starlink_account_id' => (int) $task->starlink_account_id,
                'activation_data_entry_task_id' => (int) $task->getKey(),
                'already_completed' => $already,
            ]);

            return [
                'status' => $already ? self::RESULT_ALREADY_COMPLETED : self::RESULT_COMPLETED,
                'task' => $task,
                'error' => null,
            ];
        }, 3);
    }

    /** Whether this actor may do this job at all, on a freshly read row. */
    public function mayEnterData(User $actor): bool
    {
        $user = User::query()->find($actor->getKey());

        return $user !== null
            && ! $user->isDisabled()
            && $this->permissions->allows($user, PlatformPermissionService::ACTIVATION_DATA_ENTRY_MANAGE);
    }

    /**
     * The provider's fields, onto the account's canonical columns.
     *
     * Every column here already existed and holds exactly this. Nothing new was
     * added for `ACCOUNT_ID`, `DEVICE_KIT` or the rest — a second column for a
     * fact that already has one is how two screens start disagreeing.
     *
     * ## `STATUS` is the provider's status and nothing else
     *
     * It goes to `service_status` — as `فعال` or `إيقاف مؤقت`, never as the
     * provider's own word — which is what the provider says about the service.
     * It must not reach `allocation_status` (who holds the account),
     * `availability_status`, or `inventory_service_status` (the machine column
     * the activation workflow owns) — a provider's "not active" arriving in any
     * of those would change what the account is available for.
     *
     * That refusal is not expressed here. It lives in `ProviderDetailsWriter`,
     * whose allow-list is what actually makes it true, so a second caller
     * writing provider fields inherits the rule instead of copying a raw update
     * and getting it half right. This method's only job is to say which value
     * goes in which column.
     *
     * `activated_at` and `activated_by_user_id` are absent for the same reason
     * and are refused by that writer too, so a data-entry message cannot
     * re-date or re-attribute an activation.
     *
     * @throws InvalidArgumentException if a field is not the provider's to set
     */
    private function write(StarlinkAccount $account, ParsedActivationDetails $details, User $actor): void
    {
        $this->accounts->updateWithoutAllocationMutation($account, [
            'acc_number' => $details->accountId,
            'account_name' => $details->accountName,
            'kit_number' => $details->deviceKit,
            'serial_number' => $details->deviceSerial,
            'ut_number' => $details->deviceUt,
            // The amount only. `financial_status` is LEVANT's own field — the
            // invoice logic reads `مجاني` from it — and a provider block never
            // writes it (`ProviderDetailsWriter::LEVENT_OWNED`).
            'financial_value_amount' => $details->financialValue->amount,
            // Already `فعال` or `إيقاف مؤقت`: the provider's word was
            // translated at the parser, and the change itself runs through
            // the status transition rules inside the writer.
            'service_status' => $details->serviceStatus,
            'payment_due_date' => $details->dueDate->format('Y-m-d'),
            'billing_account' => $details->billing,
            'provider_alias' => $details->kunya,
        ], $actor);
    }

    /**
     * Does the alias agree with the account about what kind of device this is?
     *
     * Checked both ways round, and failing closed on an account whose own type
     * is not set: an account that cannot say what it is cannot confirm a match,
     * and guessing from the number's shape would make the check agree with the
     * thing it is checking.
     */
    private function typeAgrees(StarlinkAccount $account, AccountNumber $number): bool
    {
        $type = $account->device_type;
        if ($type === null) {
            return false;
        }

        $accountType = $type instanceof DeviceType ? $type : DeviceType::tryFrom((string) $type);

        return $accountType === $number->deviceType;
    }

    /**
     * @param  array<string,mixed>  $extra
     * @return array{status:string, account_number:?string, error:?string}
     */
    private function refuse(User $actor, string $reason, AccountNumber $number, string $block, array $extra): array
    {
        $this->audit->denied(self::MODULE, 'activation.data_entry.rejected', $actor, [
            'reason' => $reason,
            // The resolved number, which is ours and is already printed on the
            // page. Not the alias and not the block.
            'account_number' => $number->value,
            'payload_hash' => $this->hash($block),
            ...$extra,
        ]);

        return $this->fail($reason);
    }

    /** @return array{status:string, account_number:?string, error:?string} */
    private function fail(string $reason): array
    {
        return ['status' => 'rejected', 'account_number' => null, 'error' => $reason];
    }

    /**
     * A fingerprint of the block, for recognising a retry.
     *
     * Not reversible and not the block. Whitespace is normalised first so a
     * resend that picked up a trailing newline is still recognisably the same
     * message.
     */
    private function hash(string $block): string
    {
        return hash('sha256', trim(preg_replace('/\s+/u', ' ', $block) ?? ''));
    }
}
