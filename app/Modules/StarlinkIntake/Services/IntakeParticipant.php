<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;

/**
 * Who the bot is talking to, and which classification they act for.
 *
 * A participant with no classification can do nothing that touches a
 * classification's data — null is never read as "all".
 */
final readonly class IntakeParticipant
{
    public function __construct(
        public string $telegramId,
        public ?string $label,
        public ?int $classificationId,
        public ?Classification $classification,
        public string $type,
        public ?IntakeSender $sender = null,
        public ?IntakePartySupervisor $supervisor = null,
        public ?IntakeOperator $operator = null,
    ) {}

    public static function fromSender(IntakeSender $sender): self
    {
        $sender->loadMissing('classification.operators.user', 'classification.group');

        return new self(
            telegramId: $sender->telegram_id,
            label: $sender->label,
            classificationId: $sender->classification_id,
            classification: $sender->classification,
            type: 'sender',
            sender: $sender,
        );
    }

    public static function fromSupervisor(IntakePartySupervisor $supervisor): self
    {
        $supervisor->loadMissing('classification.operators.user', 'classification.group');

        return new self(
            telegramId: $supervisor->telegram_id,
            label: 'مشرف التصنيف: '.$supervisor->name,
            classificationId: $supervisor->classification_id,
            classification: $supervisor->classification,
            type: 'party_supervisor',
            supervisor: $supervisor,
        );
    }

    public static function fromOperator(IntakeOperator $operator): self
    {
        $operator->loadMissing('user', 'assignedClassifications.operators.user', 'assignedClassifications.group');
        $classifications = $operator->assignedClassifications
            ->filter(fn (Classification $classification): bool => (bool) $classification->is_active)
            ->values();

        return new self(
            telegramId: $operator->telegram_id,
            label: $operator->user?->name,
            classificationId: $classifications->count() === 1 ? (int) $classifications->first()->id : null,
            classification: $classifications->count() === 1 ? $classifications->first() : null,
            type: 'operator',
            operator: $operator,
        );
    }
}
