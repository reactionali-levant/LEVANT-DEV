<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

use App\Modules\StarlinkIntake\Data\TechnicalAccountDetails;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Services\EntityBound\DeviceIdentifierStep;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;

/**
 * «إضافة حساب تقني» (owner, 2026-10-22): «رقم الجهاز» → «الإيميل» → «الرقم»,
 * and nothing else — no package, Place, name, reason, book number, priority
 * question or provider operation. The shared review (with the optional note
 * every request type offers) follows, as for every request.
 *
 * The device is resolved exactly as every existing-account request resolves
 * it (`DeviceIdentifierStep`): any stored identifier, answered with the
 * canonical device number, and one refusal for unknown and out-of-scope
 * alike. The account then decides the request's Classification and Entity;
 * nothing here asks for them.
 *
 * The two answers are `TechnicalAccountDetails`, which the submission service
 * re-applies, so what is filed is what this step accepted.
 *
 * Filed as ordinary Operator work: no Supervisor approval
 * (`CommandRegistry`), no account or Starlink write on completion
 * (`RequestLifecycleEffect` has no row for it), never converted or handed to
 * the supplier.
 */
final class TechnicalAccountAdditionCommand implements CommandHandler
{
    public const KEY = 'technical_account_addition';

    public const STEP_EMAIL = 'ask_technical_email';

    public const STEP_NUMBER = 'ask_technical_number';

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
            'ask_identifier' => $this->device($c, $text),
            self::STEP_EMAIL => $this->email($text),
            self::STEP_NUMBER => $this->number($c, $text),
            default => new StepResult(failed: true, message: $this->messages->unknown()),
        };
    }

    private function device(IntakeConversation $c, string $text): StepResult
    {
        $resolved = $this->identifierStep->attempt($c, $text);
        if ($resolved['failed'] !== null) {
            return $resolved['failed'];
        }

        return new StepResult(
            message: $this->identifierStep->prompt($resolved['notice'], $this->messages->askTechnicalEmail()),
            nextStep: self::STEP_EMAIL,
            patch: $resolved['patch'],
        );
    }

    private function email(string $text): StepResult
    {
        $email = TechnicalAccountDetails::email($text);
        if ($email === null) {
            return new StepResult(failed: true, message: $this->messages->invalidTechnicalEmail());
        }

        return new StepResult(
            message: $this->messages->askTechnicalNumber(),
            nextStep: self::STEP_NUMBER,
            patch: [TechnicalAccountDetails::EMAIL_KEY => $email],
        );
    }

    private function number(IntakeConversation $c, string $text): StepResult
    {
        $number = TechnicalAccountDetails::number($text);
        if ($number === null) {
            return new StepResult(failed: true, message: $this->messages->invalidTechnicalNumber());
        }

        $data = $c->collected;

        return new StepResult(finished: true, attributes: [
            'command' => self::KEY,
            'identifier_type' => (string) ($data['identifier_type'] ?? 'account_number'),
            'identifier_value' => (string) ($data['identifier_value'] ?? ''),
            'device_type' => $data['device_type'] ?? null,
            // Not asked: the owner's three questions are the whole flow.
            'priority' => 'normal',
            'payload' => [
                TechnicalAccountDetails::EMAIL_KEY => (string) ($data[TechnicalAccountDetails::EMAIL_KEY] ?? ''),
                TechnicalAccountDetails::NUMBER_KEY => $number,
            ],
        ]);
    }
}
