<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Services\EntityBound\DeviceIdentifierStep;
use App\Modules\StarlinkIntake\Services\Lifecycle\ServiceStateNoOp;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;

/**
 * «إعادة تفعيل جهاز موقوف» — bring a stopped account back into service.
 *
 * The shortest flow the bot has: one account number, then the review screen.
 *
 * No reason is collected and none is stored. `payload` stays empty rather than
 * carrying an invented default: a row reading "reactivation requested" in a
 * reason field looks like something a person typed, and the next reader cannot
 * tell it apart from one.
 *
 * ## No routing
 *
 * The account exists and already holds its Classification, Entity and
 * Distribution Place. The number selects the account and therefore the
 * destination; `RequestDestinationService::authorizeExistingAccount()` reads
 * all three off the row and authorises the actor against them immediately
 * before the write. Nothing here collects a place code, so there is no second
 * opinion about where the request belongs.
 *
 * **Not a new activation.** This names an account that already exists and is
 * stopped; `new_activation` creates one that does not exist yet — which is
 * exactly why that flow routes and this one does not: a new activation has no
 * account row to read a destination from.
 *
 * Filing this changes nothing about the account. An operator processes it
 * through the existing workflow.
 */
final class StoppedDeviceReactivationCommand implements CommandHandler
{
    public const KEY = 'stopped_device_reactivation';

    public function __construct(
        private readonly IntakeMessageCatalog $messages,
        private readonly DeviceIdentifierStep $identifierStep,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function firstPrompt(IntakeConversation $conversation): string
    {
        return $this->messages->askAccountNumberToReactivate();
    }

    public function handleAnswer(IntakeConversation $c, string $text): StepResult
    {
        return match ($c->step) {
            'ask_identifier' => $this->accountNumber($c, $text),
            default => new StepResult(failed: true, message: $this->messages->unknown()),
        };
    }

    private function accountNumber(IntakeConversation $c, string $text): StepResult
    {
        // Any stored identifier; the step resolves it to the canonical
        // account number through the same authority the submit layer runs.
        // No teaching line here — the review screen this finishes into leads
        // with the canonical number, which is the same lesson.
        $resolved = $this->identifierStep->attempt($c, $text);
        if ($resolved['failed'] !== null) {
            return $resolved['failed'];
        }

        // A device already «فعال» is said so here, while another can still be
        // named; the submit asks again (`ServiceStateNoOp`).
        $held = ServiceStateNoOp::alreadyIn(self::KEY, $resolved['account']);
        if ($held !== null) {
            return new StepResult(failed: true, message: $this->messages->deviceAlreadyInStateAskAgain($held));
        }

        // The only question, so answering it finishes the wizard. Control goes
        // back through the normal review boundary; nothing is written here.
        return new StepResult(finished: true, attributes: self::attributesFor($resolved['patch']));
    }

    /**
     * The request this wizard files, from a device `DeviceIdentifierStep`
     * resolved. Public because a fault on a device LEVANT last saw stopped
     * may become this request instead (`FaultCommand`), and the two must file
     * the same shape: the submit layer re-resolves and re-authorises it
     * either way.
     *
     * @param  array<string,mixed>  $identifier  the step's canonical identifier columns
     * @return array<string,mixed>
     */
    public static function attributesFor(array $identifier): array
    {
        return [
            'identifier_type' => (string) ($identifier['identifier_type'] ?? 'account_number'),
            'identifier_value' => (string) ($identifier['identifier_value'] ?? ''),
            'device_type' => $identifier['device_type'] ?? null,
            'command' => self::KEY,
            'priority' => 'normal',
            // Empty on purpose — see the class docblock.
            'payload' => [],
        ];
    }
}
