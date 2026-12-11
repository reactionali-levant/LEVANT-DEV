<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;

/** A validated person who may initiate a request, independent of their role. */
readonly class RequestInitiatorIdentity
{
    public function __construct(
        public User $user,
        public ?IntakeSender $sender,
        public ?Entity $entity,
        public ?Classification $classification,
        public string $initiatorType = 'sender',
        public ?IntakePartySupervisor $supervisor = null,
        public ?IntakeOperator $operator = null,
    ) {}

    public function telegramChatId(): string
    {
        $fromUser = (string) ($this->user->telegram_chat_id ?? '');

        return $fromUser !== '' ? $fromUser : (string) ($this->sender?->telegram_id ?? '');
    }

    public function label(): string
    {
        return (string) ($this->sender?->label ?? $this->user->name ?? '');
    }

    public function isTrustedInitiator(): bool
    {
        return in_array($this->initiatorType, ['classification_supervisor', 'operator'], true);
    }
}
