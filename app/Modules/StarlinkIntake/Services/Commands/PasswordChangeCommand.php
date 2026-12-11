<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Services\EntityBound\DeviceIdentifierStep;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;

/** Existing-account password change: any device identifier, priority. */
final class PasswordChangeCommand implements CommandHandler
{
    public const KEY = 'password_change';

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
        return $this->messages->askAccountNumber();
    }

    public function handleAnswer(IntakeConversation $c, string $text): StepResult
    {
        return match ($c->step) {
            'ask_identifier' => $this->account($c, $text),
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

        return new StepResult(
            message: $this->identifierStep->prompt($resolved['notice'], $this->messages->askPriority()),
            nextStep: 'ask_priority',
            patch: $resolved['patch'],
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
