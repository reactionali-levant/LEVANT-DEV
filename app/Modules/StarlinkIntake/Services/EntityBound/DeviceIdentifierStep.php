<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Services\Commands\StepResult;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Support\Facades\Log;

/**
 * The `ask_identifier` step the five account-scoped commands share.
 *
 * One helper instead of four near-identical `validateAccountNumber()` blocks,
 * because the step now RESOLVES rather than validates: the sender may paste
 * any identifier the estate stores — account number, Serial, UT, KIT, ACC —
 * and the answer that goes into the conversation is always the canonical
 * account number, so the review screen, the duplicate guard and the stored
 * submission all speak one identity.
 *
 * ## A UX layer over the single authority — never a second one
 *
 * Resolution here calls the SAME
 * `RequestDestinationService::resolveExistingAccount()` the submit layer
 * runs, so what the step accepts and what the submission service files can
 * never drift apart. The step's answer is advisory — the submit path still
 * re-resolves from the chat and re-authorizes inside the write transaction
 * (`destination_authorization_lost`), which remains the final word. A step
 * that said yes to an account whose grant is revoked a minute later files
 * nothing.
 *
 * ## The refusal is one sentence
 *
 * Unknown, foreign and colliding identifiers answer identically
 * (`deviceNotFoundInScope()`); the machine reason goes to the server log,
 * never the chat — the same anti-enumeration stance as every other refusal
 * on this surface. The typed identifier itself stays out of the log too.
 */
final readonly class DeviceIdentifierStep
{
    public function __construct(
        private EntityBoundIntakeGate $entityBound,
        private RequestInitiatorResolver $identities,
        private RequestDestinationService $destinations,
        private IntakeMessageCatalog $messages,
    ) {}

    /**
     * Resolve one typed device identifier for a conversation.
     *
     * @return array{failed:?StepResult, patch:array<string,string>, notice:?string, account:?StarlinkAccount}
     *                                                                                                         `failed` set → the step refuses and the other keys are empty.
     *                                                                                                         Otherwise `patch` carries the canonical identifier columns,
     *                                                                                                         `notice` the teaching line when the paste was not the number,
     *                                                                                                         and `account` the row it resolved — for a step that derives
     *                                                                                                         something from it (the plan change's package), never authority.
     */
    public function attempt(IntakeConversation $conversation, string $text): array
    {
        $token = trim($text);
        if ($token === '' || strlen($token) > 64 || preg_match('/\s/u', $token) === 1) {
            return $this->refusal(new StepResult(failed: true, message: $this->messages->invalidDeviceIdentifier()));
        }

        if (! $this->entityBound->enabled()) {
            // Same stance as the four blocks this replaced: these types have
            // no pre-entity-bound live path, so the flag off means refuse
            // plainly rather than file a request nothing authorized.
            return $this->refusal(new StepResult(
                failed: true,
                message: $this->messages->entityBoundNotReady(),
                reasonCode: 'entity_bound_disabled',
            ));
        }

        $identity = $this->identities->fromTelegramChat((string) $conversation->telegram_id)['identity'];
        if ($identity === null) {
            // The chat has no usable platform identity — the same condition
            // finalizeEntityBound() refuses at submit, moved to the moment
            // the person can still be told cleanly.
            return $this->refusal(new StepResult(
                failed: true,
                message: $this->messages->entityBoundSetupIncomplete(),
                reasonCode: 'sender_identity_unresolved',
            ));
        }

        $resolution = $this->destinations->resolveExistingAccount($identity->user, $token);
        $target = $resolution->target;

        if ($target === null) {
            // The precise predicate is for the server log; the identifier
            // itself is deliberately not recorded — a guessed value does not
            // belong in the trail.
            Log::info('intake.telegram.device_identifier_refused', [
                'actor_type' => $identity->initiatorType,
                'user_id' => $identity->user->getKey(),
                'command' => (string) $conversation->command,
                'stage' => 'wizard_identifier_step',
                'resolution_reason' => $resolution->reason,
            ]);

            return $this->refusal(new StepResult(failed: true, message: $this->messages->deviceNotFoundInScope()));
        }

        $account = $target->account;

        return [
            'failed' => null,
            'patch' => [
                'identifier_type' => 'account_number',
                'identifier_value' => (string) $account->account_number,
                'device_type' => (string) ($account->device_type?->value ?? ''),
            ],
            'notice' => $resolution->matchedBy === 'account_number'
                ? null
                : $this->messages->deviceIdentified((string) $account->account_number),
            'account' => $account,
        ];
    }

    /**
     * Prefix a step's next prompt with the teaching line, when there is one.
     */
    public function prompt(?string $notice, string $next): string
    {
        return $notice === null ? $next : $notice."\n\n".$next;
    }

    /** @return array{failed:StepResult, patch:array<string,string>, notice:null, account:null} */
    private function refusal(StepResult $result): array
    {
        return ['failed' => $result, 'patch' => [], 'notice' => null, 'account' => null];
    }
}
