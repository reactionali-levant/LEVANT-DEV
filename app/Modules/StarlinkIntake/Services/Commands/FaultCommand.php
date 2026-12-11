<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Services\EntityBound\DeviceIdentifierStep;
use App\Modules\StarlinkIntake\Services\IntakeValidator;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use InvalidArgumentException;

/**
 * Existing-account fault: any device identifier, details, priority.
 *
 * ## A fault on a device LEVANT last saw stopped
 *
 * A suspended line is the commonest "fault" there is, and what it needs is a
 * reactivation, not a technician. So when the device the requester named
 * reads «إيقاف مؤقت» — the account's `service_status` as LEVANT last synced
 * it from Starlink; nothing is read live and no age limit is applied — the
 * wizard asks first: «🔄 طلب إعادة تفعيل» or «🛠️ متابعة كبلاغ عطل». The
 * second continues this fault exactly as before. The first files an ordinary
 * `stopped_device_reactivation` for the SAME resolved device, through its own
 * review, approval policy and submit path — the request is filed as a
 * reactivation from the start, so there is no conversion and no conversion
 * record. Any other status, or none, goes straight to the problem.
 */
final class FaultCommand implements CommandHandler
{
    public const KEY = 'fault';

    /** The question asked only for a device LEVANT last saw stopped. */
    public const STEP_STOPPED_CHOICE = 'ask_stopped_choice';

    public const CHOICE_REACTIVATE = 'rq:stopped:reactivate';

    public const CHOICE_FAULT = 'rq:stopped:fault';

    public function __construct(
        private readonly IntakeValidator $validator,
        private readonly IntakeMessageCatalog $messages,
        private readonly DeviceIdentifierStep $identifierStep,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function firstPrompt(IntakeConversation $conversation): string
    {
        return $this->messages->askAccountNumber();
    }

    public function handleAnswer(IntakeConversation $c, string $text): StepResult
    {
        return match ($c->step) {
            'ask_identifier' => $this->account($c, $text),
            // A typed line where a button was asked for: ask again.
            self::STEP_STOPPED_CHOICE => new StepResult(failed: true, message: $this->messages->faultOnStoppedDevice(null), keyboard: self::stoppedChoiceKeyboard()),
            'ask_problem' => $this->problem($text),
            'ask_priority' => $this->priority($c, $text),
            default => new StepResult(failed: true, message: $this->messages->unknown()),
        };
    }

    private function account(IntakeConversation $c, string $text): StepResult
    {
        $resolved = $this->identifierStep->attempt($c, $text);
        if ($resolved['failed'] !== null) {
            return $resolved['failed'];
        }

        $account = $resolved['account'];
        if ($account !== null && self::isStopped($account)) {
            return new StepResult(
                message: $this->identifierStep->prompt(
                    $resolved['notice'],
                    $this->messages->faultOnStoppedDevice(ProviderSyncRun::lastCleanLiveSyncAt((int) $account->getKey())),
                ),
                nextStep: self::STEP_STOPPED_CHOICE,
                patch: $resolved['patch'],
                keyboard: self::stoppedChoiceKeyboard(),
            );
        }

        return new StepResult(
            message: $this->identifierStep->prompt($resolved['notice'], $this->messages->askProblem()),
            nextStep: 'ask_problem',
            patch: $resolved['patch'],
        );
    }

    /**
     * LEVANT last saw this device stopped — the one test both the first
     * answer and an edited device from the review ask.
     */
    public static function isStopped(StarlinkAccount $account): bool
    {
        return ServiceStatus::canonical($account->service_status) === ServiceStatus::Suspended->value;
    }

    /** @return array<int,array<int,array<string,string>>> */
    public static function stoppedChoiceKeyboard(): array
    {
        return [
            [['text' => '🔄 طلب إعادة تفعيل', 'callback_data' => self::CHOICE_REACTIVATE]],
            [['text' => '🛠️ متابعة كبلاغ عطل', 'callback_data' => self::CHOICE_FAULT]],
        ];
    }

    private function problem(string $text): StepResult
    {
        try {
            $problem = $this->validator->validateProblem($text);
        } catch (InvalidArgumentException) {
            return new StepResult(failed: true, message: $this->messages->invalidProblem());
        }

        return new StepResult(
            message: $this->messages->askPriority(),
            nextStep: 'ask_priority',
            patch: ['payload' => ['problem' => $problem]],
        );
    }

    private function priority(IntakeConversation $c, string $text): StepResult
    {
        $priority = $this->normalizePriority($text);
        if ($priority === null) {
            return new StepResult(failed: true, message: $this->messages->invalidPriority());
        }

        $data = $c->collected;

        return new StepResult(finished: true, attributes: [
            'command' => self::KEY,
            'identifier_type' => 'account_number',
            'identifier_value' => $data['identifier_value'],
            'device_type' => $data['device_type'] ?? null,
            'priority' => $priority,
            'payload' => $data['payload'],
        ]);
    }

    private function normalizePriority(string $text): ?string
    {
        return match (mb_strtolower(trim($text))) {
            'critical' => 'critical',
            'urgent' => 'urgent',
            'high' => 'high',
            'normal' => 'normal',
            'low' => 'low',
            default => null,
        };
    }
}
