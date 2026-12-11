<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Services\Lifecycle\ServiceStateNoOp;
use InvalidArgumentException;

/**
 * One flow for both stop requests: an account number and a reason.
 *
 * «إيقاف الجهاز» and «إيقاف مؤقت» ask exactly the same two questions, so this is
 * written once and configured twice. What differs is the request type, the
 * title on the review screen and the wording of the reason prompt.
 *
 * ## No routing, and that is the correction
 *
 * An earlier version of this ran the confidential Entity/Place wizard between
 * the number and the reason. That was wrong, and wrong in a way worth stating:
 * the routing wizard exists for a **new activation**, where nothing yet says
 * where the request belongs and the operator has to. These requests are filed
 * against an account that already exists, and that account was placed somewhere
 * when it was activated — its row holds a Classification, an Entity and a
 * Distribution Place.
 *
 * So the account number *is* the destination selector. Asking again would ask
 * somebody to re-state a fact the database already holds, and would give them
 * the chance to state it differently — a stop filed against a branch the
 * account does not belong to.
 *
 * It also dissolves the shared-Place ambiguity rather than working around it. A
 * Place serving two Entities is genuinely ambiguous when a Place is all you
 * have; it is not ambiguous here, because the account stores its own Entity
 * beside its Place.
 *
 * The destination is resolved and authorised in
 * `RequestDestinationService::authorizeExistingAccount()`, immediately before
 * the write. Nothing about a place or an entity is collected here, so there is
 * nothing for a stale conversation or a forged field to carry.
 *
 * The using class must provide, as promoted constructor properties:
 *
 *  - `$validator`       IntakeValidator (the reason text)
 *  - `$messages`        IntakeMessageCatalog
 *  - `$identifierStep`  DeviceIdentifierStep
 */
trait StopsADeviceForAReason
{
    /** The request type this flow files. */
    abstract public function key(): string;

    /** The prompt that asks why — the one sentence that differs between them. */
    abstract protected function askReasonPrompt(): string;

    public function firstPrompt(IntakeConversation $conversation): string
    {
        return $this->messages->askAccountNumberToStop();
    }

    public function handleAnswer(IntakeConversation $c, string $text): StepResult
    {
        return match ($c->step) {
            'ask_identifier' => $this->accountNumber($c, $text),
            'ask_stop_reason' => $this->stopReason($c, $text),
            default => new StepResult(failed: true, message: $this->messages->unknown()),
        };
    }

    private function accountNumber(IntakeConversation $c, string $text): StepResult
    {
        /*
         * Any identifier the estate stores, resolved to the canonical account
         * number by the same authority the submit layer runs — the step
         * helper carries the flag gate, the identity resolution and the
         * one-sentence refusal. The patch it hands back stores
         * `identifier_type = account_number` so a reader of the row can tell
         * which kind of thing it names, whatever was pasted.
         */
        $resolved = $this->identifierStep->attempt($c, $text);
        if ($resolved['failed'] !== null) {
            return $resolved['failed'];
        }

        // A temporary stop for a device already «إيقاف مؤقت» is said so here,
        // while another can still be named; the submit asks again
        // (`ServiceStateNoOp`, which never refuses «إيقاف الجهاز»).
        $held = ServiceStateNoOp::alreadyIn($this->key(), $resolved['account']);
        if ($held !== null) {
            return new StepResult(failed: true, message: $this->messages->deviceAlreadyInStateAskAgain($held));
        }

        return new StepResult(
            message: $this->identifierStep->prompt($resolved['notice'], $this->askReasonPrompt()),
            nextStep: 'ask_stop_reason',
            patch: $resolved['patch'],
        );
    }

    private function stopReason(IntakeConversation $c, string $text): StepResult
    {
        try {
            $reason = $this->validator->validateStopReason($text);
        } catch (InvalidArgumentException) {
            return new StepResult(failed: true, message: $this->messages->invalidStopReason());
        }

        $data = $c->collected;

        return new StepResult(finished: true, attributes: [
            'command' => $this->key(),
            'identifier_type' => $data['identifier_type'] ?? 'account_number',
            'identifier_value' => $data['identifier_value'] ?? '',
            'device_type' => $data['device_type'] ?? null,
            /*
             * No priority question.
             *
             * The routed flows ask; these do not, because the requirement is two
             * questions. `normal` is written rather than left null so every row
             * in the operator's list sorts and filters the same way.
             */
            'priority' => 'normal',
            // The canonical detail field for this type, beside `problem` for a
            // fault. Deliberately not named for a fault: nothing here is one.
            'payload' => ['stop_reason' => $reason],
            /*
             * No hierarchy is carried.
             *
             * The submission service reads the account row and takes the
             * Classification, Entity and Place from it. Passing ids from here
             * would create a second opinion about the destination, and the
             * whole point of this correction is that there is only one.
             */
        ]);
    }
}
