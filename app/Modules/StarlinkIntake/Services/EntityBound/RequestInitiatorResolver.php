<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

use App\Models\User;

/** Role-neutral entry point over the compatibility resolver. */
final readonly class RequestInitiatorResolver
{
    public function __construct(private SenderIdentityResolver $resolver) {}

    /** @return array{identity:?RequestInitiatorIdentity,reason:?string} */
    public function fromTelegramChat(string $chatId): array
    {
        return $this->resolver->fromTelegramChat($chatId);
    }

    /** @return array{identity:?RequestInitiatorIdentity,reason:?string} */
    public function fromUser(User $actor): array
    {
        return $this->resolver->fromUser($actor);
    }
}
